<?php

namespace App\Services;

use App\Models\Bet;
use App\Models\Tipster;
use App\Models\UserBankroll;
use Illuminate\Support\Facades\DB;

/**
 * Rattrapage des pertes par paliers, pour les tipsters qui ont recovery_since.
 *
 * Après un jour négatif, sa perte s'ajoute à la perte à rattraper et l'objectif par pari
 * monte de 0,5 % (3 % au plus). Un jour positif garde d'abord 1 % de la bankroll, le reste
 * du bénéfice rattrape. Tout rattrapé : retour à 1 %.
 *
 * Un pari compte pour le jour où il est placé ; en attente, il est ignoré jusqu'à son
 * résultat. Tout est recalculé depuis bets, la table rattrapages n'est que le suivi.
 */
class LossRecoveryService
{
    public const BASE = 1.0;
    public const STEP = 0.5;
    public const MAX = 3.0;

    /**
     * Met le suivi à jour et renvoie l'état pour les paris d'aujourd'hui :
     * ['percentage' => objectif par pari, 'loss' => perte restant à rattraper].
     */
    public static function sync(Tipster $tipster, int $bankrollId): array
    {
        $start = (float) UserBankroll::whereKey($bankrollId)->value('bankroll_start_amount');
        $since = substr((string) $tipster->recovery_since, 0, 10);
        $today = now()->toDateString();

        $total = [];  // bilan de toute la bankroll par jour
        $days = [];   // paris du tipster par jour
        foreach (Bet::where('bankroll_id', $bankrollId)->get(['tipster_id', 'bet_date', 'created_at', 'stake', 'global_odds', 'result']) as $bet) {
            $day = ($bet->bet_date ?? $bet->created_at)->toDateString();
            $net = (float) $bet->calculateProfitLoss();
            $total[$day] = ($total[$day] ?? 0) + $net;
            if ((int) $bet->tipster_id === (int) $tipster->id && $day >= $since) {
                $days[$day] ??= ['net' => 0.0, 'pending' => 0];
                $days[$day]['net'] += $net;
                $days[$day]['pending'] += $bet->result === 'pending' ? 1 : 0;
            }
        }
        ksort($days);

        $percentage = self::BASE;
        $loss = 0.0;
        $state = null;
        $rows = [];
        foreach ($days as $day => $d) {
            // L'objectif d'aujourd'hui dépend des jours passés, pas des paris du jour.
            if ($day >= $today) $state ??= ['percentage' => $percentage, 'loss' => $loss];

            $before = array_filter($total, fn ($k) => $k < $day, ARRAY_FILTER_USE_KEY);
            $goal = round(max(0, $start + array_sum($before)) * self::BASE / 100, 2);
            $net = round($d['net'], 2);
            $lossBefore = $loss;
            $recovered = round(min($loss, max(0, $net - $goal)), 2);
            $loss = round($net < 0 ? $loss - $net : $loss - $recovered, 2);

            $rows[] = [
                'bankroll_id' => $bankrollId, 'tipster_id' => $tipster->id, 'day' => $day,
                'percentage' => $percentage, 'daily_goal' => $goal, 'net_profit' => $net,
                'pending_bets' => $d['pending'], 'loss_before' => $lossBefore,
                'recovered' => $recovered, 'loss_remaining' => $loss,
                'created_at' => now(), 'updated_at' => now(),
            ];

            if ($loss <= 0) $percentage = self::BASE;
            elseif ($net < 0) $percentage = min(self::MAX, $percentage + self::STEP);
        }
        $state ??= ['percentage' => $percentage, 'loss' => $loss];

        DB::transaction(function () use ($rows, $bankrollId, $tipster) {
            DB::table('rattrapages')->where('bankroll_id', $bankrollId)->where('tipster_id', $tipster->id)
                ->whereNotIn('day', array_column($rows, 'day'))->delete();
            if ($rows) {
                DB::table('rattrapages')->upsert($rows, ['bankroll_id', 'tipster_id', 'day'],
                    ['percentage', 'daily_goal', 'net_profit', 'pending_bets', 'loss_before', 'recovered', 'loss_remaining', 'updated_at']);
            }
        });

        return $state;
    }

    /** Suivi de tous les tipsters concernés, après l'enregistrement de résultats. */
    public static function syncAll(): void
    {
        foreach (Tipster::whereNotNull('recovery_since')->get() as $tipster) {
            foreach (Bet::where('tipster_id', $tipster->id)->distinct()->pluck('bankroll_id') as $bankrollId) {
                self::sync($tipster, (int) $bankrollId);
            }
        }
    }
}
