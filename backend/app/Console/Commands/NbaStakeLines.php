<?php

namespace App\Console\Commands;

use App\Services\NbaOddsRequests;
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
    protected $signature = 'nba:stake-lines {--games : Lister les matchs à relever} {--failed= : Match dont la lecture a échoué (raison sur l\'entrée standard)}';

    protected $description = 'Lignes et cotes Stake des props joueurs NBA';

    public function handle(NbaPropsService $service, NbaOddsRequests $requests): int
    {
        if ($this->option('games')) {
            $this->line($requests->upcoming()->toJson());

            return self::SUCCESS;
        }
        if ($event = $this->option('failed')) {
            $requests->fail((int) $event, trim(stream_get_contents(STDIN)));

            return self::SUCCESS;
        }

        return $this->store($service, $requests);
    }

    private function store(NbaPropsService $service, NbaOddsRequests $requests): int
    {
        $data = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($data)) {
            $this->error('JSON illisible');

            return self::FAILURE;
        }

        foreach ($data as $capture) {
            $this->info(DB::transaction(fn () => $this->storeCapture($capture, $service)));
            $requests->done((int) $capture['event_id']);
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
