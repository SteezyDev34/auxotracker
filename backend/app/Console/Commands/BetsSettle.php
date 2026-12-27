<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LoadsPendingBets;
use App\Services\BetSettler;
use App\Services\LossRecoveryService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Règle les paris en attente avec les données Sofascore reçues en JSON sur l'entrée
 * standard : {"matches": {"<events.id>": [event, ...]}, "results": {"<event_id>":
 * {"event":…, "lineups":…, "incidents":…}}}. --dry-run n'écrit aucun résultat.
 */
class BetsSettle extends Command
{
    use LoadsPendingBets;

    protected $signature = 'bets:settle {--dry-run : Afficher sans modifier les paris}';
    protected $description = 'Passe les paris en gagné, perdu ou remboursé';

    public function handle(): int
    {
        $input = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($input)) {
            $this->error('JSON illisible');
            return 1;
        }

        $byBet = [];
        foreach ($this->pendingEvents() as $e) {
            if (isset($input['matches'][$e->id]) && !$e->sofascore_event_id) {
                $this->saveNearest($e, array_map(
                    fn ($m) => [(int) $m['id'], Carbon::createFromTimestamp($m['startTimestamp'], config('app.timezone'))],
                    $input['matches'][$e->id]
                ));
            }
            $byBet[$e->bet_id][] = $e;
        }

        $count = ['win' => 0, 'lost' => 0, 'void' => 0, 'attente' => 0];
        foreach ($byBet as $betId => $events) {
            $results = [];
            $seen = false;
            foreach ($events as $e) {
                $data = $input['results'][$e->sofascore_event_id ?? 0] ?? null;
                if (!$data || empty($data['event'])) {
                    $results[] = null;
                    continue;
                }
                $seen = true;
                $legs = $this->legs($e);
                $home = (int) ($data['event']['homeTeam']['id'] ?? 0);
                $away = (int) ($data['event']['awayTeam']['id'] ?? 0);
                if (!$legs) {
                    [$result, $note] = [null, 'type de pari non reconnu'];
                } elseif (!in_array([(int) $e->s1, (int) $e->s2], [[$home, $away], [$away, $home]], true)) {
                    [$result, $note] = [null, 'équipes différentes de celles du pari'];
                } else {
                    [$result, $note] = BetSettler::settle($legs, (int) $e->sport_id, $data, (int) $e->s1 === $away);
                }
                $results[] = $result;
                $this->line(sprintf('#%d %s → %s (%s)', $betId, str_replace("\n", ' ', $e->market), $result ?? 'en attente', $note));
                if (!$this->option('dry-run')) {
                    DB::table('events')->where('id', $e->id)->update(['result_note' => mb_substr($note, 0, 500), 'result_checked_at' => now()]);
                }
            }
            if (!$seen) continue;

            $final = null;
            if (in_array('lost', $results, true)) $final = 'lost';
            elseif (!in_array(null, $results, true) && count(array_unique($results)) === 1) $final = $results[0];
            $count[$final ?? 'attente']++;
            if ($final && !$this->option('dry-run')) {
                // where result=pending : ne jamais écraser un résultat saisi entre-temps.
                DB::table('bets')->where('id', $betId)->where('result', 'pending')->update(['result' => $final, 'updated_at' => now()]);
            }
        }
        if (!$this->option('dry-run')) {
            rescue(fn () => LossRecoveryService::syncAll());
        }
        $this->info(sprintf('%d gagné(s), %d perdu(s), %d remboursé(s), %d en attente', $count['win'], $count['lost'], $count['void'], $count['attente']));
        return 0;
    }
}
