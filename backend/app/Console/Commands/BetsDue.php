<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LoadsPendingBets;
use App\Services\BetSettler;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Relie les paris en attente à leur match et donne, en JSON, ce qu'il faut demander
 * à Sofascore maintenant (lu par script/check_bet_results.py sur le Mac).
 * Contrôle : coup d'envoi + durée moyenne du match, puis à chaque appel pendant 1 h.
 * --all : tous les matchs qui devraient être finis (rattrapage de 1 h et 13 h).
 */
class BetsDue extends Command
{
    use LoadsPendingBets;

    protected $signature = 'bets:due {--all : Rattrapage, sans la limite d\'une heure} {--take : Prendre en compte la demande du tableau de bord}';
    protected $description = 'Matchs dont il faut contrôler le résultat, en JSON';

    public function handle(): int
    {
        $checks = $lookups = [];
        // Rattrapage demandé par le bouton du tableau de bord (seul le Mac passe --take).
        $all = $this->option('all') || ($this->option('take') && Cache::pull('bets:check_all'));
        foreach ($this->pendingEvents() as $e) {
            if (!$this->legs($e)) continue;
            if (!$this->linkToMatch($e)) {
                // Match absent de notre base : le Mac le cherche chez l'équipe.
                if ($all && $e->s1 && $e->s2 && Carbon::parse($e->bet_date)->lt(now()->subHours(2))) {
                    $lookups[] = ['id' => $e->id, 'team1' => (int) $e->s1, 'team2' => (int) $e->s2];
                }
                continue;
            }
            $from = Carbon::parse($e->match_start)->addMinutes(BetSettler::DURATIONS[$e->sport_id] ?? 150);
            $until = $from->copy()->addMinutes($e->sport_id == BetSettler::TENNIS ? 240 : 60);
            if (now()->gte($from) && ($all || now()->lte($until))) {
                $checks[(int) $e->sofascore_event_id] = true;
            }
        }
        $this->line(json_encode(['checks' => array_keys($checks), 'lookups' => $lookups]));
        return 0;
    }
}
