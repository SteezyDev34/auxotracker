<?php

namespace App\Services;

use App\Models\Bet;
use App\Models\Tipster;
use App\Models\UserBankroll;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class StakeRecommendationService
{
    /**
     * Calcule la mise recommandée en se basant sur le capital, un tipster et l'historique
     *
     * @param User $user
     * @param array $params
     * @return array
     */
    public static function recommend(User $user, array $params = []): array
    {
        // Optionnel: ciblage d'une bankroll spécifique
        $bankrollId = $params['bankroll_id'] ?? null;

        $userBankrollsQuery = UserBankroll::where('user_id', $user->id);
        if ($bankrollId) {
            $userBankrollsQuery->where('id', $bankrollId);
        }
        $userBankrolls = $userBankrollsQuery->get();

        $bankrollIds = $userBankrolls->pluck('id')->toArray();

        // Capital initial = somme des bankroll_start_amount
        $initialCapital = (float) $userBankrolls->sum('bankroll_start_amount');

        // Calculer le P/L total depuis les paris (même logique que capitalEvolution)
        $bets = Bet::whereIn('bankroll_id', $bankrollIds)->get(['stake', 'global_odds', 'result', 'tipster_id', 'id']);
        $totalProfitLoss = 0.0;
        foreach ($bets as $bet) {
            if ($bet->result === 'win') {
                $totalProfitLoss += ((float)$bet->stake * (float)$bet->global_odds) - (float)$bet->stake;
            } elseif ($bet->result === 'lost') {
                $totalProfitLoss -= (float)$bet->stake;
            } elseif ($bet->result === 'void') {
                $totalProfitLoss += 0.0;
            }
        }

        $bankroll = $initialCapital + $totalProfitLoss;

        // Pourcentage cible (en %)
        $target_percentage = isset($params['target_percentage']) ? floatval($params['target_percentage']) : 1.0;
        $target_gain = round($bankroll * ($target_percentage / 100.0), 2);

        $recover_losses = isset($params['recover_losses']) && ($params['recover_losses'] === 1 || $params['recover_losses'] === '1' || $params['recover_losses'] === true || $params['recover_losses'] === 'true');

        $gain_manque = 0.0;
        $last_lost_bet = null;
        $recovery = null;

        // Si on souhaite récupérer les pertes et qu'un tipster est fourni
        if ($recover_losses && !empty($params['tipster'])) {
            $tipsterModel = Tipster::resolveForUser($user->id, $params['tipster']);

            $tipsterId = $tipsterModel ? $tipsterModel->id : null;
            if ($tipsterModel && $tipsterModel->recovery_since && count($bankrollIds) === 1) {
                // Rattrapage par paliers : seul l'objectif monte, la perte n'est pas ajoutée à la mise.
                $recovery = LossRecoveryService::sync($tipsterModel, (int) $bankrollIds[0]);
                $target_percentage += $recovery['percentage'] - LossRecoveryService::BASE;
                $target_gain = round($bankroll * ($target_percentage / 100.0), 2);
            } elseif ($tipsterId) {
                // Une perte n'est reprise qu'une fois : elle est ignorée dès qu'un pari du
                // tipster a été enregistré après son résultat. Si ce pari perd à son tour,
                // sa propre mise contient déjà la perte précédente.
                $lastPlacedAt = Bet::whereIn('bankroll_id', $bankrollIds)
                    ->where('tipster_id', $tipsterId)
                    ->max('created_at');

                $lastLostBet = Bet::whereIn('bankroll_id', $bankrollIds)
                    ->where('tipster_id', $tipsterId)
                    ->where('result', 'lost')
                    ->when($lastPlacedAt, fn ($query) => $query->where('updated_at', '>=', $lastPlacedAt))
                    ->orderBy('bet_date', 'desc')
                    ->orderBy('id', 'desc')
                    ->first();

                if ($lastLostBet) {
                    $last_lost_bet = $lastLostBet;
                    // Comme dans la version d'origine : stake * odds (payout)
                    $gain_manque = (float)$lastLostBet->stake * ((float)$lastLostBet->global_odds ?: 2.0);
                }
            }
        }

        // Cote fournie en param (sinon défaut 2.0)
        $odds = isset($params['odds']) ? floatval($params['odds']) : 2.0;
        if ($odds <= 1.0) {
            $odds = 2.0;
        }

        // Calcul du gain voulu et de la mise recommandée
        $gain_voulu = $target_gain + $gain_manque;
        $stake = ($odds - 1.0) > 0.0 ? round($gain_voulu / ($odds - 1.0), 2) : round($gain_voulu, 2);

        $message = $last_lost_bet ? "pour gagner {$target_percentage}% + pertes récentes" : "pour gagner {$target_percentage}%";

        if ($recovery && $recovery['loss'] > 0) {
            $message .= ' (' . number_format($recovery['loss'], 2, ',', '') . ' € à rattraper)';
        }

        return [
            'recommended_stake' => $stake,
            'bankroll' => round($bankroll, 2),
            'target_gain' => round($target_gain, 2),
            'lost_sum' => round($gain_manque, 2),
            'gain_voulu' => round($gain_voulu, 2),
            'odds' => $odds,
            'last_lost_bet_id' => $last_lost_bet ? $last_lost_bet->id : null,
            'target_percentage' => $target_percentage,
            'loss_to_recover' => $recovery ? $recovery['loss'] : null,
            'message' => $message
        ];
    }
}
