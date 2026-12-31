<?php

namespace App\Console\Commands;

use App\Services\NbaPropsService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lignes et cotes des joueurs NBA relevées sur Stake (martingale, SCRIPTS_WATCH/releve_props_nba.py) :
 *   nba:stake-lines --games   matchs à venir à relever (JSON)
 *   nba:stake-lines           enregistre un relevé lu sur l'entrée standard (JSON)
 */
class NbaStakeLines extends Command
{
    protected $signature = 'nba:stake-lines {--games : Lister les matchs à relever}';

    protected $description = 'Lignes et cotes Stake des props joueurs NBA';

    public function handle(NbaPropsService $service): int
    {
        return $this->option('games') ? $this->games() : $this->store($service);
    }

    private function games(): int
    {
        // matches garde l'heure de Paris.
        $now = now('Europe/Paris');
        $games = DB::table('matches as m')
            ->join('teams as h', 'h.sofascore_id', '=', 'm.team_1_sofascore_id')
            ->join('teams as a', 'a.sofascore_id', '=', 'm.team_2_sofascore_id')
            ->where('m.tournament_sofascore_id', NbaStats::TOURNAMENT)
            ->whereBetween('m.match_start_date', [$now->toDateString(), $now->copy()->addDay()->toDateString()])
            ->where(fn ($q) => $q->whereNull('m.status')->orWhereNotIn('m.status', ['postponed', 'canceled', 'moved']))
            ->get(['m.event_id', 'h.name as home', 'a.name as away', 'm.match_start_date', 'm.match_start_time'])
            ->unique('event_id')
            ->map(fn ($m) => [
                'event_id' => (int) $m->event_id,
                'home' => $m->home,
                'away' => $m->away,
                'start' => Carbon::parse("{$m->match_start_date} {$m->match_start_time}", 'Europe/Paris')->timestamp,
            ])
            ->filter(fn ($m) => $m['start'] > $now->timestamp && $m['start'] < $now->timestamp + 24 * 3600)
            ->sortBy('start')->values();

        $this->line($games->toJson());

        return self::SUCCESS;
    }

    private function store(NbaPropsService $service): int
    {
        $data = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($data)) {
            $this->error('JSON illisible');

            return self::FAILURE;
        }

        foreach ($data as $capture) {
            $this->info(DB::transaction(fn () => $this->storeCapture($capture, $service)));
        }

        return self::SUCCESS;
    }

    public function storeCapture(array $capture, NbaPropsService $service): string
    {
        $match = DB::table('matches')->where('event_id', $capture['event_id'])->first();
        if (!$match) {
            return "{$capture['event_id']} : match inconnu";
        }
        $at = Carbon::createFromTimestamp($capture['at'], 'Europe/Paris');
        if ($at->gte(Carbon::parse("{$match->match_start_date} {$match->match_start_time}", 'Europe/Paris'))) {
            return "{$capture['event_id']} : relevé après le début du match, ignoré";
        }

        $players = $this->players([$match->team_1_sofascore_id, $match->team_2_sofascore_id]);
        $rows = $unknown = [];
        foreach ($capture['players'] as $player) {
            $id = $this->find($player['name'], $players);
            if (!$id) {
                $unknown[] = $player['name'];
                continue;
            }
            foreach ($player['lines'] as $stat => [$line, $over, $under]) {
                if (!isset(NbaPropsService::STATS[$stat])) {
                    continue;
                }
                $rows[] = [
                    'event_id' => $capture['event_id'], 'player_sofascore_id' => $id, 'player_name' => $players[$id],
                    'stat' => $stat, 'line' => $line, 'odds_over' => $over, 'odds_under' => $under,
                    'captured_at' => $at->toDateTimeString(), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        if ($rows) {
            DB::table('nba_prop_lines')->upsert($rows, ['event_id', 'player_sofascore_id', 'stat'],
                ['player_name', 'line', 'odds_over', 'odds_under', 'captured_at', 'updated_at']);
        }

        // Une ligne disparue de Stake ne doit plus être proposée.
        DB::table('nba_prop_lines')->where('event_id', $capture['event_id'])->update(['prob_over' => null, 'pick' => null]);
        $picks = 0;
        foreach ($service->evaluate((int) $capture['event_id'], $at->toDateTimeString()) as $id => $values) {
            DB::table('nba_prop_lines')->where('id', $id)->update($values);
            $picks += $values['pick'] ? 1 : 0;
        }

        return "{$capture['event_id']} : " . count($rows) . " lignes, {$picks} sélection(s)"
            . ($unknown ? ', joueurs inconnus : ' . implode(', ', $unknown) : '');
    }

    /** sofascore_id => nom des joueurs vus cette saison dans ces équipes. */
    private function players(array $teams): array
    {
        return DB::table('nba_player_games')->whereIn('team_sofascore_id', $teams)
            ->where('played_at', '>', now()->subMonths(9))
            ->orderBy('played_at')->pluck('player_name', 'player_sofascore_id')->all();
    }

    private function find(string $name, array $players): ?int
    {
        $words = $this->words($name);
        $exact = array_keys(array_filter($players, fn ($n) => $this->words($n) === $words));
        if (count($exact) === 1) {
            return $exact[0];
        }
        // Prénom abrégé ou écrit autrement : même nom et même initiale, sans ambiguïté.
        $close = array_keys(array_filter($players, function ($n) use ($words) {
            $w = $this->words($n);

            return $w && $words && end($w) === end($words) && $w[0][0] === $words[0][0];
        }));

        return !$exact && count($close) === 1 ? $close[0] : null;
    }

    private function words(string $name): array
    {
        $clean = preg_replace('/[^a-z ]/', '', str_replace('-', ' ', strtolower(Str::ascii($name))));

        return array_values(array_diff(preg_split('/ +/', trim($clean)), ['jr', 'sr', 'ii', 'iii', 'iv', '']));
    }
}
