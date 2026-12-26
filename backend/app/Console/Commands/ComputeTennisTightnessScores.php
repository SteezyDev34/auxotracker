<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\MatchModel;
use App\Models\Team;
use App\Models\TennisPlayerSeasonStat;
use App\Models\TennisH2hMatch;
use App\Models\TennisMatchOdds;
use App\Models\TennisMatchTightnessScore;
use App\Models\TennisPlayerGameTensionStat;
use App\Models\TennisPlayerGameTensionStatByTier;
use App\Models\Sport;
use Illuminate\Support\Facades\Log;

/**
 * Calcule un score de "match serré" (0-100) pour les matchs de tennis à venir,
 * basé sur : proximité de niveau (ranking/UTR/cotes), qualité de service
 * similaire, conversion des balles de break, activité de breaks/débreaks,
 * historique H2H, fréquence de tie-breaks récents.
 *
 * Ne fait aucun appel réseau : lecture seule des données déjà importées par
 * tennis:import-from-cache (rankings, tennis_player_season_stats, H2H, cotes).
 */
class ComputeTennisTightnessScores extends Command
{
    protected $signature = 'tennis:compute-tightness-scores
                            {--days=1 : Nombre de jours à venir à traiter (à partir d\'aujourd\'hui) — ignoré si --from-date est fourni}
                            {--from-date= : Date de début (YYYY-MM-DD) — permet de recalculer rétroactivement des matchs passés}
                            {--to-date= : Date de fin (YYYY-MM-DD, défaut: from-date) — utilisé seulement avec --from-date}
                            {--force : Recalculer même si un score existe déjà}';

    protected $description = "Calcule un score 'match serré' (0-100) pour les matchs de tennis à venir (ou passés avec --from-date, pour comparer avant/après un changement de modèle)";

    public function handle()
    {
        $days = (int) $this->option('days');
        $force = (bool) $this->option('force');
        $fromDate = $this->option('from-date');

        if ($fromDate) {
            $startDate = $fromDate;
            $endDate = $this->option('to-date') ?: $fromDate;
        } else {
            $startDate = now()->toDateString();
            $endDate = now()->addDays(max(0, $days - 1))->toDateString();
        }

        $tennisSportId = Sport::where('slug', 'tennis')->orWhere('name', 'Tennis')->value('id');
        if (!$tennisSportId) {
            $this->error("❌ Sport 'Tennis' introuvable en base");
            return 1;
        }

        $matches = MatchModel::where('sport_id', $tennisSportId)
            ->whereBetween('match_start_date', [$startDate, $endDate])
            ->get();

        $this->info("🎾 {$matches->count()} match(s) tennis entre {$startDate} et {$endDate}");

        $computed = 0;
        $skipped = 0;

        foreach ($matches as $match) {
            if (!$force && TennisMatchTightnessScore::where('event_id', $match->event_id)->exists()) {
                $skipped++;
                continue;
            }

            $result = $this->computeForMatch($match);
            if ($result === null) {
                continue;
            }

            TennisMatchTightnessScore::updateOrCreate(
                ['event_id' => $match->event_id],
                [
                    'score' => $result['score'],
                    'breakdown' => $result['breakdown'],
                    'prob_15a_set1' => $result['prob_15a_set1'],
                    'prob_30a_set1' => $result['prob_30a_set1'],
                    'prob_40a_set1' => $result['prob_40a_set1'],
                    'edge_15a' => $result['edge_15a'],
                    'edge_30a' => $result['edge_30a'],
                    'edge_40a' => $result['edge_40a'],
                    'sample_size' => $result['sample_size'],
                    'prob_30love_set1' => $result['prob_30love_set1'],
                    'prob_15a_in_set' => $result['prob_15a_in_set'],
                    'prob_30a_in_set' => $result['prob_30a_in_set'],
                    'prob_40a_in_set' => $result['prob_40a_in_set'],
                    'prob_30love_in_set' => $result['prob_30love_in_set'],
                    'prob_game_40_0_in_set' => $result['prob_game_40_0_in_set'],
                    'prob_game_40_15_in_set' => $result['prob_game_40_15_in_set'],
                    'prob_game_40_30_in_set' => $result['prob_game_40_30_in_set'],
                    'prob_team1_leads_15_0_in_set' => $result['prob_team1_leads_15_0_in_set'],
                    'prob_team2_leads_15_0_in_set' => $result['prob_team2_leads_15_0_in_set'],
                    'prob_lost_serve1_in_set' => $result['prob_lost_serve1_in_set'],
                    'prob_lost_serve2_in_set' => $result['prob_lost_serve2_in_set'],
                    'prob_game_40_0' => $result['prob_game_40_0'],
                    'prob_game_40_15' => $result['prob_game_40_15'],
                    'prob_game_40_30' => $result['prob_game_40_30'],
                    'prob_server_loss_to_love' => $result['prob_server_loss_to_love'],
                    'prob_team1_leads_15_0' => $result['prob_team1_leads_15_0'],
                    'prob_team2_leads_15_0' => $result['prob_team2_leads_15_0'],
                    'edge_30love' => $result['edge_30love'],
                    'edge_g40_0' => $result['edge_g40_0'],
                    'edge_g40_15' => $result['edge_g40_15'],
                    'edge_g40_30' => $result['edge_g40_30'],
                    'edge_leads1' => $result['edge_leads1'],
                    'edge_leads2' => $result['edge_leads2'],
                    'prob_lost_serve1' => $result['prob_lost_serve1'],
                    'prob_lost_serve2' => $result['prob_lost_serve2'],
                    'edge_lost_serve1' => $result['edge_lost_serve1'],
                    'edge_lost_serve2' => $result['edge_lost_serve2'],
                    'prob_hold' => $result['prob_hold'],
                    'prob_break' => $result['prob_break'],
                    'edge_hold' => $result['edge_hold'],
                    'edge_break' => $result['edge_break'],
                    'prob_hold_in_set' => $result['prob_hold_in_set'],
                    'prob_break_in_set' => $result['prob_break_in_set'],
                    'prob_030' => $result['prob_030'],
                    'prob_lost_030_1' => $result['prob_lost_030_1'],
                    'prob_lost_030_2' => $result['prob_lost_030_2'],
                    'prob_lost_030_1_in_set' => $result['prob_lost_030_1_in_set'],
                    'prob_lost_030_2_in_set' => $result['prob_lost_030_2_in_set'],
                    'prob_3p_400_in_set' => $result['prob_3p_400_in_set'],
                    'prob_3p_3015_in_set' => $result['prob_3p_3015_in_set'],
                    'prob_3p_1530_in_set' => $result['prob_3p_1530_in_set'],
                    'prob_3p_040_in_set' => $result['prob_3p_040_in_set'],
                    'prob_reach_4015_in_set' => $result['prob_reach_4015_in_set'],
                    'prob_reach_1540_in_set' => $result['prob_reach_1540_in_set'],
                    'prob_server_loss1' => $result['prob_server_loss1'],
                    'prob_server_loss2' => $result['prob_server_loss2'],
                    'computed_at' => now(),
                ]
            );
            $computed++;
        }

        $this->line("✅ Scores calculés: {$computed} | déjà présents (skip): {$skipped}");
        return 0;
    }

    private function computeForMatch(MatchModel $match): ?array
    {
        $teamA = Team::where('sofascore_id', $match->team_1_sofascore_id)->first();
        $teamB = Team::where('sofascore_id', $match->team_2_sofascore_id)->first();

        if (!$teamA || !$teamB) {
            return null;
        }

        $statA = $this->bestSeasonStat($teamA->id);
        $statB = $this->bestSeasonStat($teamB->id);

        $breakdown = [];
        $total = 0;

        // 1. Cotes proches (20 pts) — fallback sur proximité de ranking si pas de cotes
        [$pts, $detail] = $this->scoreOddsOrRanking($match->event_id, $teamA, $teamB);
        $breakdown['cotes_ou_ranking'] = $detail;
        $total += $pts;

        // 2. Rang UTR proche (15 pts) — classement alternatif, PAS la note UTR
        [$pts, $detail] = $this->scoreUtrProximity($teamA, $teamB);
        $breakdown['utr_proche'] = $detail;
        $total += $pts;

        // 3. % service similaire (15 pts)
        [$pts, $detail] = $this->scoreServiceSimilarity($statA, $statB);
        $breakdown['service_similaire'] = $detail;
        $total += $pts;

        // 4. Beaucoup de breaks/débreaks (15 pts)
        [$pts, $detail] = $this->scoreBreakActivity($statA, $statB);
        $breakdown['breaks_debreaks'] = $detail;
        $total += $pts;

        // 5. Mauvaise conversion des balles de break (10 pts)
        [$pts, $detail] = $this->scorePoorBreakConversion($statA, $statB);
        $breakdown['conversion_bp_faible'] = $detail;
        $total += $pts;

        // 6. Historique H2H serré (10 pts)
        [$pts, $detail] = $this->scoreH2hHistory($match->event_id);
        $breakdown['h2h_serre'] = $detail;
        $total += $pts;

        // 7. Tie-breaks récents fréquents (10 pts)
        [$pts, $detail] = $this->scoreTiebreakFrequency($statA, $statB);
        $breakdown['tiebreaks_frequents'] = $detail;
        $total += $pts;

        // 8. Forme récente similaire — % jeux gagnés proche (5 pts)
        [$pts, $detail] = $this->scoreWinRateSimilarity($statA, $statB);
        $breakdown['forme_similaire'] = $detail;
        $total += $pts;

        $set1Probs = $this->computeSet1ScoreProbabilities($statA, $statB, $teamA, $teamB);
        if ($set1Probs['source'] ?? null) {
            $breakdown['proba_set1_source'] = $set1Probs['source'];
        }

        return [
            'score' => (int) round(min(100, max(0, $total))),
            'breakdown' => $breakdown,
            'prob_15a_set1' => $set1Probs['prob_15a'],
            'prob_30a_set1' => $set1Probs['prob_30a'],
            'prob_40a_set1' => $set1Probs['prob_40a'],
            'edge_15a' => $this->computeEdge($set1Probs['prob_15a'], self::MARKET_ODDS['15a']),
            'edge_30a' => $this->computeEdge($set1Probs['prob_30a'], self::MARKET_ODDS['30a']),
            'edge_40a' => $this->computeEdge($set1Probs['prob_40a'], self::MARKET_ODDS['40a']),
            'sample_size' => $set1Probs['sample_size'] ?? null,
            'prob_30love_set1' => $set1Probs['prob_30love'] ?? null,
            'prob_15a_in_set' => $set1Probs['prob_15a_in_set'] ?? null,
            'prob_30a_in_set' => $set1Probs['prob_30a_in_set'] ?? null,
            'prob_40a_in_set' => $set1Probs['prob_40a_in_set'] ?? null,
            'prob_30love_in_set' => $set1Probs['prob_30love_in_set'] ?? null,
            'prob_game_40_0_in_set' => $set1Probs['prob_game_40_0_in_set'] ?? null,
            'prob_game_40_15_in_set' => $set1Probs['prob_game_40_15_in_set'] ?? null,
            'prob_game_40_30_in_set' => $set1Probs['prob_game_40_30_in_set'] ?? null,
            'prob_team1_leads_15_0_in_set' => $set1Probs['prob_team1_leads_15_0_in_set'] ?? null,
            'prob_team2_leads_15_0_in_set' => $set1Probs['prob_team2_leads_15_0_in_set'] ?? null,
            'prob_lost_serve1_in_set' => $set1Probs['prob_lost_serve1_in_set'] ?? null,
            'prob_lost_serve2_in_set' => $set1Probs['prob_lost_serve2_in_set'] ?? null,
            'prob_game_40_0' => $set1Probs['prob_g40_0'] ?? null,
            'prob_game_40_15' => $set1Probs['prob_g40_15'] ?? null,
            'prob_game_40_30' => $set1Probs['prob_g40_30'] ?? null,
            'prob_server_loss_to_love' => $set1Probs['prob_server_loss_to_love'] ?? null,
            'prob_team1_leads_15_0' => $set1Probs['prob_team1_leads_15_0'] ?? null,
            'prob_team2_leads_15_0' => $set1Probs['prob_team2_leads_15_0'] ?? null,
            'edge_30love' => $this->computeEdge($set1Probs['prob_30love'] ?? null, self::MARKET_ODDS['30love']),
            'edge_g40_0' => $this->computeEdge($set1Probs['prob_g40_0'] ?? null, self::MARKET_ODDS['g40_0']),
            'edge_g40_15' => $this->computeEdge($set1Probs['prob_g40_15'] ?? null, self::MARKET_ODDS['g40_15']),
            'edge_g40_30' => $this->computeEdge($set1Probs['prob_g40_30'] ?? null, self::MARKET_ODDS['g40_30']),
            'edge_leads1' => $this->computeEdge($set1Probs['prob_team1_leads_15_0'] ?? null, self::MARKET_ODDS['leads']),
            'edge_leads2' => $this->computeEdge($set1Probs['prob_team2_leads_15_0'] ?? null, self::MARKET_ODDS['leads']),
            'prob_lost_serve1' => $set1Probs['prob_team1_lost_serve'] ?? null,
            'prob_lost_serve2' => $set1Probs['prob_team2_lost_serve'] ?? null,
            'edge_lost_serve1' => $this->computeEdge($set1Probs['prob_team1_lost_serve'] ?? null, self::MARKET_ODDS['lost_serve']),
            'edge_lost_serve2' => $this->computeEdge($set1Probs['prob_team2_lost_serve'] ?? null, self::MARKET_ODDS['lost_serve']),
            'prob_hold' => $set1Probs['prob_hold'] ?? null,
            'prob_break' => $set1Probs['prob_break'] ?? null,
            'edge_hold' => $this->computeEdge($set1Probs['prob_hold'] ?? null, self::MARKET_ODDS['hold']),
            'edge_break' => $this->computeEdge($set1Probs['prob_break'] ?? null, self::MARKET_ODDS['break']),
            'prob_hold_in_set' => $set1Probs['prob_hold_in_set'] ?? null,
            'prob_break_in_set' => $set1Probs['prob_break_in_set'] ?? null,
            // Pas de cote de référence confirmée pour ces marchés -> pas d'edge.
            'prob_030' => $set1Probs['prob_030'] ?? null,
            'prob_lost_030_1' => $set1Probs['prob_lost_030_1'] ?? null,
            'prob_lost_030_2' => $set1Probs['prob_lost_030_2'] ?? null,
            'prob_lost_030_1_in_set' => $set1Probs['prob_lost_030_1_in_set'] ?? null,
            'prob_lost_030_2_in_set' => $set1Probs['prob_lost_030_2_in_set'] ?? null,
            'prob_3p_400_in_set' => $set1Probs['prob_3p_400_in_set'] ?? null,
            'prob_3p_3015_in_set' => $set1Probs['prob_3p_3015_in_set'] ?? null,
            'prob_3p_1530_in_set' => $set1Probs['prob_3p_1530_in_set'] ?? null,
            'prob_3p_040_in_set' => $set1Probs['prob_3p_040_in_set'] ?? null,
            'prob_reach_4015_in_set' => $set1Probs['prob_reach_4015_in_set'] ?? null,
            'prob_reach_1540_in_set' => $set1Probs['prob_reach_1540_in_set'] ?? null,
            'prob_server_loss1' => $set1Probs['prob_team1_server_loss'] ?? null,
            'prob_server_loss2' => $set1Probs['prob_team2_server_loss'] ?? null,
        ];
    }

    /**
     * Cotes de référence pour les paris "au jeu" 15A/30A/40A (source : cotes
     * habituellement observées par l'utilisateur, pas de fetch dynamique).
     */
    private const MARKET_ODDS = [
        '15a' => 1.85, '30a' => 2.40, '40a' => 3.00,
        '30love' => 2.00, 'g40_0' => 3.00, 'g40_15' => 3.00, 'g40_30' => 3.00,
        'leads' => 1.40, 'lost_serve' => 2.00,
        // Valeurs standards de marché (pas encore les cotes réellement
        // observées par l'utilisateur sur son bookmaker, contrairement aux
        // autres cotes ci-dessus) — à affiner. edge_hold/edge_break seront
        // faux tant que ces valeurs ne sont pas confirmées (demandé le
        // 2026-10-15, en attendant).
        'hold' => 1.40, 'break' => 2.80,
    ];

    /**
     * Edge (points de %) entre notre proba calculée et le seuil de rentabilité
     * (1/cote) du marché. Positif = pari +EV théorique, négatif = -EV.
     */
    private function computeEdge(?float $probPercent, float $odds): ?float
    {
        if ($probPercent === null) {
            return null;
        }
        $breakeven = 100 / $odds;
        return round($probPercent - $breakeven, 2);
    }

    /**
     * Probabilité (%) qu'un jeu DONNÉ du 1er set atteigne 15-15 / 30-30 / 40-40
     * — moyenne des taux des deux joueurs. Priorité à la fréquence EMPIRIQUE
     * (tennis_player_game_tension_stats, calculée depuis le vrai historique
     * point-by-point — voir ImportTennisPlayersFromCache::processPointByPointTension)
     * si l'échantillon est suffisant pour les deux joueurs ; sinon repli sur un
     * modèle théorique (binomial) basé sur leur % de points gagnés au service.
     *
     * Note : on rapporte ici le taux PAR JEU, pas "au moins une fois dans tout
     * le set" — cette dernière formulation sature quasi toujours vers 100% dès
     * qu'on la combine sur les ~10-20 jeux d'un set (même un taux par jeu de
     * 20-30% donne >99% de chances que ça arrive au moins une fois sur autant
     * d'essais), ce qui ne discrimine plus aucun match.
     */
    private function computeSet1ScoreProbabilities(
        ?TennisPlayerSeasonStat $statA,
        ?TennisPlayerSeasonStat $statB,
        Team $teamA,
        Team $teamB
    ): array {
        $tensionA = TennisPlayerGameTensionStat::where('team_id', $teamA->id)->first();
        $tensionB = TennisPlayerGameTensionStat::where('team_id', $teamB->id)->first();

        if ($tensionA && $tensionA->isReliable() && $tensionB && $tensionB->isReliable()) {
            // Blend bayésien (shrinkage) : taux global du joueur pondéré avec
            // son taux spécifique face au TIER de classement de CET adversaire
            // précis — évite de traiter un match contre un top 10 comme un
            // match contre un joueur 400e alors que le joueur a un taux global
            // agrégeant tous ses adversaires confondus.
            $tierOfB = TennisPlayerGameTensionStatByTier::tierForRanking($teamB->ranking);
            $tierOfA = TennisPlayerGameTensionStatByTier::tierForRanking($teamA->ranking);
            $tierStatA = TennisPlayerGameTensionStatByTier::where('team_id', $teamA->id)
                ->where('opponent_tier', $tierOfB)->first();
            $tierStatB = TennisPlayerGameTensionStatByTier::where('team_id', $teamB->id)
                ->where('opponent_tier', $tierOfA)->first();

            $result = $this->set1ProbabilitiesFromEmpirical($tensionA, $tensionB, $tierStatA, $tierStatB);
            // Maillon faible : la fiabilité du couple est celle du joueur le
            // moins échantillonné, pas la moyenne.
            $result['sample_size'] = min($tensionA->sample_games_set1, $tensionB->sample_games_set1);
            // Asymétrique par nature (qui mène 15-0, pas une moyenne fusionnée)
            // — pas de repli théorique propre, seulement empirique.
            $rateA = $this->blendWithTier($tensionA->rateLedFirstPoint(), $tierStatA, 'sample_games_set1', fn ($t) => $t->count_led_15_0 / max(1, $t->sample_games_set1));
            $rateB = $this->blendWithTier($tensionB->rateLedFirstPoint(), $tierStatB, 'sample_games_set1', fn ($t) => $t->count_led_15_0 / max(1, $t->sample_games_set1));
            $result['prob_team1_leads_15_0'] = $rateA !== null ? round($rateA * 100, 2) : null;
            $result['prob_team2_leads_15_0'] = $rateB !== null ? round($rateB * 100, 2) : null;
            // Idem, spécifique au service de CHAQUE joueur (pas de repli théorique).
            $rateLostA = $this->blendWithTier($tensionA->rateLostFirstPointOnServe(), $tierStatA, 'sample_service_games_set1', fn ($t) => $t->sample_service_games_set1 ? $t->count_lost_first_point_on_serve / $t->sample_service_games_set1 : null);
            $rateLostB = $this->blendWithTier($tensionB->rateLostFirstPointOnServe(), $tierStatB, 'sample_service_games_set1', fn ($t) => $t->sample_service_games_set1 ? $t->count_lost_first_point_on_serve / $t->sample_service_games_set1 : null);
            $result['prob_team1_lost_serve'] = $rateLostA !== null ? round($rateLostA * 100, 2) : null;
            $result['prob_team2_lost_serve'] = $rateLostB !== null ? round($rateLostB * 100, 2) : null;

            // Indicateur simplifié : fréquence historique réelle que l'événement
            // arrive AU MOINS UNE FOIS dans le set (pas par jeu isolé) — dénominateur
            // = nombre de matchs, pas de jeux. C'est ce que l'UI doit comparer à un
            // seuil (ex: 85%) pour le vert, pas les probas "par jeu" ci-dessus.
            $inSetMap = [
                'prob_15a_in_set' => 'rateMatchReach15a',
                'prob_30a_in_set' => 'rateMatchReach30a',
                'prob_40a_in_set' => 'rateMatchReach40a',
                'prob_30love_in_set' => 'rateMatchReach30Love',
                'prob_game_40_0_in_set' => 'rateMatchReachG40_0',
                'prob_game_40_15_in_set' => 'rateMatchReachG40_15',
                'prob_game_40_30_in_set' => 'rateMatchReachG40_30',
            ];
            foreach ($inSetMap as $resultKey => $method) {
                $rA = $this->blendWithTier($tensionA->$method(), $tierStatA, 'sample_matches', fn ($t) => $t->$method());
                $rB = $this->blendWithTier($tensionB->$method(), $tierStatB, 'sample_matches', fn ($t) => $t->$method());
                $result[$resultKey] = ($rA === null || $rB === null) ? null : round((($rA + $rB) / 2) * 100, 2);
            }

            // Marchés asymétriques "au moins une fois dans le set" (par joueur).
            $rLeads1 = $this->blendWithTier($tensionA->rateMatchLed15_0(), $tierStatA, 'sample_matches', fn ($t) => $t->rateMatchLed15_0());
            $rLeads2 = $this->blendWithTier($tensionB->rateMatchLed15_0(), $tierStatB, 'sample_matches', fn ($t) => $t->rateMatchLed15_0());
            $result['prob_team1_leads_15_0_in_set'] = $rLeads1 !== null ? round($rLeads1 * 100, 2) : null;
            $result['prob_team2_leads_15_0_in_set'] = $rLeads2 !== null ? round($rLeads2 * 100, 2) : null;

            $rLost1 = $this->blendWithTier($tensionA->rateMatchLostFirstPointOnServe(), $tierStatA, 'sample_matches', fn ($t) => $t->rateMatchLostFirstPointOnServe());
            $rLost2 = $this->blendWithTier($tensionB->rateMatchLostFirstPointOnServe(), $tierStatB, 'sample_matches', fn ($t) => $t->rateMatchLostFirstPointOnServe());
            $result['prob_lost_serve1_in_set'] = $rLost1 !== null ? round($rLost1 * 100, 2) : null;
            $result['prob_lost_serve2_in_set'] = $rLost2 !== null ? round($rLost2 * 100, 2) : null;

            // hold/break/030 et marchés 3P/reach n'ont pas (encore)
            // d'historique point-by-point agrégé — toujours théoriques, même
            // quand le reste du match utilise l'empirique.
            $theoretical = $this->set1ProbabilitiesFromTheoreticalModel($statA, $statB);
            $result['prob_hold']          = $theoretical['prob_hold'];
            $result['prob_break']         = $theoretical['prob_break'];
            $result['prob_hold_in_set']   = $theoretical['prob_hold_in_set'];
            $result['prob_break_in_set']  = $theoretical['prob_break_in_set'];
            $result['prob_030']           = $theoretical['prob_030'];
            $result['prob_lost_030_1']    = $theoretical['prob_lost_030_1'];
            $result['prob_lost_030_2']    = $theoretical['prob_lost_030_2'];
            $result['prob_lost_030_1_in_set'] = $theoretical['prob_lost_030_1_in_set'];
            $result['prob_lost_030_2_in_set'] = $theoretical['prob_lost_030_2_in_set'];
            $result['prob_3p_400_in_set']  = $theoretical['prob_3p_400_in_set'];
            $result['prob_3p_3015_in_set'] = $theoretical['prob_3p_3015_in_set'];
            $result['prob_3p_1530_in_set'] = $theoretical['prob_3p_1530_in_set'];
            $result['prob_3p_040_in_set']  = $theoretical['prob_3p_040_in_set'];
            $result['prob_reach_4015_in_set'] = $theoretical['prob_reach_4015_in_set'];
            $result['prob_reach_1540_in_set'] = $theoretical['prob_reach_1540_in_set'];

            return $result;
        }

        $result = $this->set1ProbabilitiesFromTheoreticalModel($statA, $statB);
        $result['sample_size'] = ($statA && $statB)
            ? min($statA->matches_count ?? 0, $statB->matches_count ?? 0)
            : null;
        // Pas d'historique point-by-point fiable pour ce couple : pas de repli
        // théorique propre pour "au moins une fois dans le set" (nécessiterait
        // de simuler un set entier, pas juste un jeu isolé).
        $result['prob_15a_in_set'] = null;
        $result['prob_30a_in_set'] = null;
        $result['prob_40a_in_set'] = null;
        $result['prob_30love_in_set'] = null;
        $result['prob_game_40_0_in_set'] = null;
        $result['prob_game_40_15_in_set'] = null;
        $result['prob_game_40_30_in_set'] = null;
        $result['prob_team1_leads_15_0_in_set'] = null;
        $result['prob_team2_leads_15_0_in_set'] = null;
        $result['prob_lost_serve1_in_set'] = null;
        $result['prob_lost_serve2_in_set'] = null;
        return $result;
    }

    /**
     * Poids (en nombre équivalent de jeux) donné à la moyenne globale du
     * joueur face au taux spécifique observé contre CE tier d'adversaire —
     * plus petit = on fait confiance plus vite à l'échantillon par tier.
     * K=5 : un tier avec seulement 5 jeux observés pèse déjà autant que la
     * moyenne globale du joueur dans le résultat final.
     */
    private const TIER_BLEND_K = 5;

    /**
     * Blend bayésien (shrinkage) entre le taux global d'un joueur et son taux
     * spécifique face au tier de CET adversaire : plus l'échantillon par tier
     * est grand, plus il pèse dans le résultat final.
     *
     *   taux_ajusté = (global × K + tier × n_tier) / (K + n_tier)
     */
    private function blendWithTier(?float $globalRate, ?TennisPlayerGameTensionStatByTier $tierStat, string $sampleField, callable $tierRateFn): ?float
    {
        if ($globalRate === null) {
            return null;
        }
        if (!$tierStat) {
            return $globalRate;
        }
        $tierRate = $tierRateFn($tierStat);
        $n = $tierStat->{$sampleField};
        if ($tierRate === null || !$n) {
            return $globalRate;
        }
        $k = self::TIER_BLEND_K;
        return (($globalRate * $k) + ($tierRate * $n)) / ($k + $n);
    }

    /**
     * Fréquence réelle observée dans l'historique point-by-point des 2 joueurs :
     * moyenne simple de leurs taux par jeu respectifs (pas de compoundage),
     * chaque taux étant d'abord blendé (shrinkage) avec la stat spécifique du
     * joueur face au tier de classement de son adversaire du jour.
     */
    private function set1ProbabilitiesFromEmpirical(
        TennisPlayerGameTensionStat $a,
        TennisPlayerGameTensionStat $b,
        ?TennisPlayerGameTensionStatByTier $tierA = null,
        ?TennisPlayerGameTensionStatByTier $tierB = null
    ): array {
        $blend = fn (?float $rate, ?TennisPlayerGameTensionStatByTier $tierStat, callable $tierRateFn) =>
            $this->blendWithTier($rate, $tierStat, 'sample_games_set1', $tierRateFn);

        $avg = fn (?float $rateA, ?float $rateB) => ($rateA === null || $rateB === null)
            ? null
            : round((($rateA + $rateB) / 2) * 100, 2);

        $a15 = $blend($a->rate15a(), $tierA, fn ($t) => $t->rate15a());
        $b15 = $blend($b->rate15a(), $tierB, fn ($t) => $t->rate15a());
        $a30 = $blend($a->rate30a(), $tierA, fn ($t) => $t->rate30a());
        $b30 = $blend($b->rate30a(), $tierB, fn ($t) => $t->rate30a());
        $a40 = $blend($a->rate40a(), $tierA, fn ($t) => $t->rate40a());
        $b40 = $blend($b->rate40a(), $tierB, fn ($t) => $t->rate40a());
        $a30l = $blend($a->rate30Love(), $tierA, fn ($t) => $t->rate30Love());
        $b30l = $blend($b->rate30Love(), $tierB, fn ($t) => $t->rate30Love());
        $ag0 = $blend($a->rateGame40_0(), $tierA, fn ($t) => $t->rateGame40_0());
        $bg0 = $blend($b->rateGame40_0(), $tierB, fn ($t) => $t->rateGame40_0());
        $ag15 = $blend($a->rateGame40_15(), $tierA, fn ($t) => $t->rateGame40_15());
        $bg15 = $blend($b->rateGame40_15(), $tierB, fn ($t) => $t->rateGame40_15());
        $ag30 = $blend($a->rateGame40_30(), $tierA, fn ($t) => $t->rateGame40_30());
        $bg30 = $blend($b->rateGame40_30(), $tierB, fn ($t) => $t->rateGame40_30());
        $aServerLoss = $this->blendWithTier($a->rateServerLossToLove(), $tierA, 'sample_service_games_set1', fn ($t) => $t->rateServerLossToLove());
        $bServerLoss = $this->blendWithTier($b->rateServerLossToLove(), $tierB, 'sample_service_games_set1', fn ($t) => $t->rateServerLossToLove());

        return [
            'prob_15a' => $avg($a15, $b15),
            'prob_30a' => $avg($a30, $b30),
            'prob_40a' => $avg($a40, $b40),
            'prob_30love' => $avg($a30l, $b30l),
            'prob_g40_0' => $avg($ag0, $bg0),
            'prob_g40_15' => $avg($ag15, $bg15),
            'prob_g40_30' => $avg($ag30, $bg30),
            'prob_server_loss_to_love' => $avg($aServerLoss, $bServerLoss),
            // Pendants PAR JOUEUR de prob_server_loss_to_love ci-dessus (qui
            // moyenne les 2) — nécessaire pour savoir, pour UN joueur précis,
            // son risque de perdre son propre service 0-40.
            'prob_team1_server_loss' => $aServerLoss !== null ? round($aServerLoss * 100, 2) : null,
            'prob_team2_server_loss' => $bServerLoss !== null ? round($bServerLoss * 100, 2) : null,
            'source' => 'empirique',
        ];
    }

    /**
     * Modèle théorique (binomial) — utilisé quand l'historique point-by-point
     * est insuffisant. Pour un jeu de service avec p = probabilité que le
     * serveur gagne un point (sans interruption possible avant 4 points), la
     * probabilité que CE jeu atteigne :
     *   - 15-15 (1-1 après 2 points) : 2p(1-p)
     *   - 30-30 (2-2 après 4 points) : C(4,2) p²(1-p)² = 6 p²(1-p)²
     *   - 40-40 (3-3 après 6 points) : C(6,3) p³(1-p)³ = 20 p³(1-p)³
     * On rapporte la moyenne de ce taux pour les jeux servis par chacun des
     * deux joueurs (pas de compoundage sur plusieurs jeux).
     */
    private function set1ProbabilitiesFromTheoreticalModel(?TennisPlayerSeasonStat $statA, ?TennisPlayerSeasonStat $statB): array
    {
        $pA = $statA ? $statA->servicePointsWonPct() : null;
        $pB = $statB ? $statB->servicePointsWonPct() : null;

        if ($pA === null || $pB === null) {
            return [
                'prob_15a' => null, 'prob_30a' => null, 'prob_40a' => null,
                'prob_30love' => null, 'prob_g40_0' => null, 'prob_g40_15' => null, 'prob_g40_30' => null,
                'prob_server_loss_to_love' => null, 'prob_030' => null,
                'prob_lost_030_1' => null, 'prob_lost_030_2' => null,
                'prob_lost_030_1_in_set' => null, 'prob_lost_030_2_in_set' => null,
                'prob_3p_400_in_set' => null, 'prob_3p_3015_in_set' => null,
                'prob_3p_1530_in_set' => null, 'prob_3p_040_in_set' => null,
                'prob_reach_4015_in_set' => null, 'prob_reach_1540_in_set' => null,
                'prob_team1_server_loss' => null, 'prob_team2_server_loss' => null,
                'prob_hold' => null, 'prob_break' => null,
                'prob_hold_in_set' => null, 'prob_break_in_set' => null,
                'source' => null,
            ];
        }

        $pA /= 100;
        $pB /= 100;

        $perGame15 = fn ($p) => 2 * $p * (1 - $p);
        $perGame30 = fn ($p) => 6 * ($p ** 2) * ((1 - $p) ** 2);
        $perGame40 = fn ($p) => 20 * ($p ** 3) * ((1 - $p) ** 3);
        // 30-0 ou 0-30 (score NON partagé après 2 points) : complémentaire de 15-15.
        $perGame30Love = fn ($p) => ($p ** 2) + ((1 - $p) ** 2);
        // Jeu gagné 4-0 / 4-1 / 4-2 (l'un ou l'autre camp), sans deuce — nombre
        // de séquences à k pertes parmi les 3+k premiers points, point gagnant
        // en dernier : C(3+k,k) * p^4 * (1-p)^k, sommé sur les deux sens.
        $perGame40_0 = fn ($p) => ($p ** 4) + ((1 - $p) ** 4);
        $perGame40_15 = fn ($p) => 4 * ($p ** 4) * (1 - $p) + 4 * ((1 - $p) ** 4) * $p;
        $perGame40_30 = fn ($p) => 10 * ($p ** 4) * ((1 - $p) ** 2) + 10 * ((1 - $p) ** 4) * ($p ** 2);

        $avg = fn (callable $perGameProb) => round((($perGameProb($pA) + $perGameProb($pB)) / 2) * 100, 2);
        // Spécifique au serveur : proba qu'IL perde son propre jeu 0-40 (le
        // relanceur gagne les 4 points), pas de compoundage des deux sens.
        $avgServerLoss = round(((((1 - $pA) ** 4)) + (((1 - $pB) ** 4))) / 2 * 100, 2);
        // Pendants PAR JOUEUR (pas de moyenne) — mêmes formules, un seul côté.
        $serverLossA = round(((1 - $pA) ** 4) * 100, 2);
        $serverLossB = round(((1 - $pB) ** 4) * 100, 2);
        // Idem, mais à 2 points (0-30) plutôt que 4 (0-40) : proba que le
        // serveur se retrouve mené 0-30 sur son propre jeu.
        $avgServerDown030 = round(((((1 - $pA) ** 2)) + (((1 - $pB) ** 2))) / 2 * 100, 2);
        // Formules pour les marchés 3-point et AT — probas PAR JEU de service,
        // compoundées sur $windowServiceGames jeux plus bas (après $perGameHold).
        //
        // Après exactement 3 points joués (score noté du côté serveur) :
        //   3P400 = 40-0 : serveur gagne les 3 premiers points = p³
        //   3P3015 = 30-15 : serveur gagne 2/3 = C(3,2)*p²*(1-p) = 3p²(1-p)
        //   3P1530 = 15-30 : serveur gagne 1/3 = C(3,1)*p*(1-p)² = 3p(1-p)²
        //   3P040 = 0-40  : serveur gagne 0/3 = (1-p)³
        // Somme = 1 ✓ — ces 4 marchés sont mutuellement exclusifs et couvrent
        // tous les états possibles après 3 points.
        //
        // État atteint à un moment quelconque du jeu :
        //   AT4015 = 40-15 (serveur 3-1) : C(4,1)*p³*(1-p) = 4p³(1-p)
        //   AT1540 = 15-40 (serveur 1-3) : C(4,1)*p*(1-p)³ = 4p(1-p)³
        // La probabilité d'atteindre l'état (3,1) = P(exactement 3 gains
        // serveur sur les 4 premiers points) = C(4,1)*p³*(1-p), car il est
        // impossible que la partie se termine avant ces 4 points (minimum
        // 4 points pour finir, et avec 3 gains/1 perte la partie n'est pas
        // terminée à ce stade).
        $per3p400  = fn ($p) => $p ** 3;
        $per3p3015 = fn ($p) => 3 * ($p ** 2) * (1 - $p);
        $per3p1530 = fn ($p) => 3 * $p * ((1 - $p) ** 2);
        $per3p040  = fn ($p) => (1 - $p) ** 3;
        $perAt4015 = fn ($p) => 4 * ($p ** 3) * (1 - $p);
        $perAt1540 = fn ($p) => 4 * $p * ((1 - $p) ** 3);

        // Proba standard (modèle binomial, avec gestion du deuce) qu'un jeu de
        // service soit remporté par le serveur : somme des façons de gagner
        // 4-0/4-1/4-2 sans deuce, + proba d'atteindre deuce (40-40, déjà
        // $perGame40 ci-dessus) multipliée par la proba de gagner depuis deuce
        // (résultat classique de la série géométrique "gagner par 2 points
        // d'écart") = p²/(p²+(1-p)²). Formule standard de statistiques tennis
        // (ex. Klaassen & Magnus), PAS d'historique point-by-point agrégé
        // disponible pour ce marché pour l'instant (contrairement à 15A/30A/
        // 40A), donc théorique uniquement, comme prob_server_loss_to_love.
        $perGameHold = function (float $p): float {
            $winFromDeuce = ($p ** 2) / (($p ** 2) + ((1 - $p) ** 2));
            return ($p ** 4) + 4 * ($p ** 4) * (1 - $p) + 10 * ($p ** 4) * ((1 - $p) ** 2)
                + 20 * ($p ** 3) * ((1 - $p) ** 3) * $winFromDeuce;
        };
        $avgHold = round((($perGameHold($pA) + $perGameHold($pB)) / 2) * 100, 2);
        // Break = complémentaire exact de hold (pas de simulation séparée :
        // moyenne de (1-hold) = 1 - moyenne(hold), linéaire).
        $avgBreak = round(100 - $avgHold, 2);

        // "Au moins un hold/break dans les 10 premiers jeux du set" (même
        // fenêtre que prob_*_in_set) : compound sur le nombre de jeux de
        // service de CE joueur dans la fenêtre, approximé à la moitié des
        // jeux (chaque joueur sert environ un jeu sur deux). ATTENTION :
        // "au moins un hold" et "au moins un break" ne sont PAS complémentaires
        // une fois compoundés sur plusieurs jeux (seul le résultat d'un jeu
        // ISOLÉ l'est) — chacun doit compounder sa propre proba par jeu,
        // sinon un joueur qui tient quasi toujours son service (hold_in_set
        // ≈100%) afficherait à tort un break_in_set ≈0% au lieu de la vraie
        // proba (petite mais non nulle) qu'il se fasse casser au moins une
        // fois sur plusieurs jeux (bug constaté le 2026-10-15 avant prod).
        $windowServiceGames = (int) ceil(self::MARTINGALE_WINDOW_GAMES / 2);
        $holdInSet = fn (float $p) => 1 - ((1 - $perGameHold($p)) ** $windowServiceGames);
        $breakInSet = fn (float $p) => 1 - ($perGameHold($p) ** $windowServiceGames);
        $avgHoldInSet = round((($holdInSet($pA) + $holdInSet($pB)) / 2) * 100, 2);
        $avgBreakInSet = round((($breakInSet($pA) + $breakInSet($pB)) / 2) * 100, 2);

        // Probas in_set pour 030 et les marchés 3P/AT — même logique de
        // compound que hold/break : chaque joueur compounde sur sa fenêtre
        // de $windowServiceGames jeux de service, puis on moyenne.
        $inSet = fn (callable $perGame, float $p) => 1 - ((1 - $perGame($p)) ** $windowServiceGames);
        $avgInSet = fn (callable $perGame) => round(($inSet($perGame, $pA) + $inSet($perGame, $pB)) / 2 * 100, 2);

        // 030 per-player : valeurs individuelles (pas de moyenne) pour garder
        // la symétrie avec 015/150 côté API (030_1/030_2 exposés séparément).
        $per030 = fn ($p) => (1 - $p) ** 2;
        $lost030A    = round($per030($pA) * 100, 2);
        $lost030B    = round($per030($pB) * 100, 2);
        $lost030AInSet = round($inSet($per030, $pA) * 100, 2);
        $lost030BInSet = round($inSet($per030, $pB) * 100, 2);

        $avg3p400InSet    = $avgInSet($per3p400);
        $avg3p3015InSet   = $avgInSet($per3p3015);
        $avg3p1530InSet   = $avgInSet($per3p1530);
        $avg3p040InSet    = $avgInSet($per3p040);
        $avgReach4015InSet = $avgInSet($perAt4015);
        $avgReach1540InSet = $avgInSet($perAt1540);

        return [
            'prob_15a' => $avg($perGame15),
            'prob_30a' => $avg($perGame30),
            'prob_40a' => $avg($perGame40),
            'prob_30love' => $avg($perGame30Love),
            'prob_g40_0' => $avg($perGame40_0),
            'prob_g40_15' => $avg($perGame40_15),
            'prob_g40_30' => $avg($perGame40_30),
            'prob_server_loss_to_love' => $avgServerLoss,
            'prob_team1_server_loss' => $serverLossA,
            'prob_team2_server_loss' => $serverLossB,
            'prob_030' => $avgServerDown030,
            'prob_lost_030_1' => $lost030A,
            'prob_lost_030_2' => $lost030B,
            'prob_lost_030_1_in_set' => $lost030AInSet,
            'prob_lost_030_2_in_set' => $lost030BInSet,
            'prob_3p_400_in_set' => $avg3p400InSet,
            'prob_3p_3015_in_set' => $avg3p3015InSet,
            'prob_3p_1530_in_set' => $avg3p1530InSet,
            'prob_3p_040_in_set' => $avg3p040InSet,
            'prob_reach_4015_in_set' => $avgReach4015InSet,
            'prob_reach_1540_in_set' => $avgReach1540InSet,
            'prob_hold' => $avgHold,
            'prob_break' => $avgBreak,
            'prob_hold_in_set' => $avgHoldInSet,
            'prob_break_in_set' => $avgBreakInSet,
            'source' => 'théorique',
        ];
    }

    /**
     * Fenêtre "au moins une fois dans les N premiers jeux du set" — même
     * valeur que BacktestTennisScores::MARTINGALE_WINDOW_GAMES (dupliquée,
     * comme MARKET_ODDS, pas de dépendance croisée entre ces deux commandes).
     */
    private const MARTINGALE_WINDOW_GAMES = 10;

    /**
     * Stats de la surface la plus fournie (le plus de matchs) pour l'année en cours.
     * À défaut de correspondance exacte de surface avec le tournoi du jour, c'est
     * une approximation raisonnable de la forme générale du joueur.
     */
    /**
     * Ligne (surface + année) avec le plus de matchs échantillonnés, toutes
     * années confondues (année en cours + année précédente désormais fetchées)
     * — pas seulement l'année en cours, pour maximiser la fiabilité du taux.
     */
    private function bestSeasonStat(int $teamId): ?TennisPlayerSeasonStat
    {
        return TennisPlayerSeasonStat::where('team_id', $teamId)
            ->orderByDesc('matches_count')
            ->first();
    }

    private function scoreOddsOrRanking(?int $eventId, Team $a, Team $b): array
    {
        $odds = TennisMatchOdds::where('event_id', $eventId)
            ->where('market_name', 'Full time')
            ->orderBy('choice_name')
            ->get();

        if ($odds->count() >= 2) {
            $values = $odds->pluck('decimal_value')->filter()->values();
            if ($values->count() >= 2) {
                $diff = abs($values[0] - $values[1]);
                // diff 0 -> 20 pts, diff >= 3 -> 0 pt
                $pts = max(0, 20 - ($diff / 3) * 20);
                return [round($pts, 1), "cotes {$values[0]} / {$values[1]} (écart {$diff})"];
            }
        }

        if ($a->ranking && $b->ranking) {
            $diff = abs($a->ranking - $b->ranking);
            // diff 0 -> 20 pts, diff >= 100 -> 0 pt
            $pts = max(0, 20 - ($diff / 100) * 20);
            return [round($pts, 1), "ranking {$a->ranking} vs {$b->ranking} (écart {$diff}, pas de cotes disponibles)"];
        }

        return [0, 'aucune donnée (cotes et ranking absents)'];
    }

    /**
     * NB : "utr_rating" stocke le RANG du joueur dans le classement UTR
     * Sofascore (rankingClass "utr", ex: 10e, 19e...), pas la note UTR
     * elle-même (qui serait une valeur ~1-16). C'est donc un proxy de
     * proximité de niveau parmi d'autres classements, pas un vrai indice Elo.
     */
    private function scoreUtrProximity(Team $a, Team $b): array
    {
        if (!$a->utr_rating || !$b->utr_rating) {
            return [0, 'Rang UTR indisponible pour au moins un joueur'];
        }
        $diff = abs($a->utr_rating - $b->utr_rating);
        // diff 0 -> 15 pts, diff >= 200 -> 0 pt
        $pts = max(0, 15 - ($diff / 200) * 15);
        return [round($pts, 1), "Rang UTR {$a->utr_rating} vs {$b->utr_rating} (écart {$diff})"];
    }

    private function scoreServiceSimilarity(?TennisPlayerSeasonStat $a, ?TennisPlayerSeasonStat $b): array
    {
        if (!$a || !$b) {
            return [0, 'stats de saison indisponibles'];
        }
        $pctA = $a->servicePointsWonPct();
        $pctB = $b->servicePointsWonPct();
        if ($pctA === null || $pctB === null) {
            return [0, 'points de service insuffisants'];
        }
        $diff = abs($pctA - $pctB);
        // diff 0 -> 15 pts, diff >= 15 -> 0 pt
        $pts = max(0, 15 - ($diff / 15) * 15);
        return [round($pts, 1), "% points service gagnés {$pctA}% vs {$pctB}% (écart {$diff}pt)"];
    }

    private function scoreBreakActivity(?TennisPlayerSeasonStat $a, ?TennisPlayerSeasonStat $b): array
    {
        if (!$a || !$b || !$a->matches_count || !$b->matches_count) {
            return [0, 'stats de saison indisponibles'];
        }
        // Activité de break = (BP créées + BP subies) par match, moyenne des 2 joueurs
        $activityA = (($a->break_points_total ?? 0) + ($a->opponent_break_points_total ?? 0)) / max(1, $a->matches_count);
        $activityB = (($b->break_points_total ?? 0) + ($b->opponent_break_points_total ?? 0)) / max(1, $b->matches_count);
        $avgActivity = ($activityA + $activityB) / 2;
        // 0 BP/match -> 0 pt, >= 12 BP/match -> 15 pts (échelle empirique)
        $pts = min(15, ($avgActivity / 12) * 15);
        return [round($pts, 1), "activité BP moyenne: " . round($avgActivity, 1) . "/match"];
    }

    private function scorePoorBreakConversion(?TennisPlayerSeasonStat $a, ?TennisPlayerSeasonStat $b): array
    {
        if (!$a || !$b) {
            return [0, 'stats de saison indisponibles'];
        }
        $convA = $a->breakPointConversionPct();
        $convB = $b->breakPointConversionPct();
        if ($convA === null || $convB === null) {
            return [0, 'balles de break insuffisantes'];
        }
        // Conversion basse (beaucoup d'occasions ratées) = jeux qui traînent.
        // 50%+ de conversion -> 0 pt, 25% ou moins -> 10 pts
        $avgConv = ($convA + $convB) / 2;
        $pts = max(0, min(10, (50 - $avgConv) / 25 * 10));
        return [round($pts, 1), "conversion BP moyenne: " . round($avgConv, 1) . "%"];
    }

    private function scoreH2hHistory(?int $eventId): array
    {
        $h2h = TennisH2hMatch::where('current_event_id', $eventId)->get();
        if ($h2h->isEmpty()) {
            return [0, 'aucune confrontation passée connue'];
        }

        $tightCount = 0;
        foreach ($h2h as $m) {
            $home = $m->home_score['point'] ?? null; // non utilisé, juste garde-fou
            $periods = collect(range(1, 5))->map(fn ($i) => [
                $m->home_score["period{$i}"] ?? null,
                $m->away_score["period{$i}"] ?? null,
            ])->filter(fn ($p) => $p[0] !== null && $p[1] !== null);

            $hasTightSet = $periods->contains(function ($p) {
                [$h, $a] = $p;
                return abs($h - $a) <= 2 && max($h, $a) >= 6;
            });
            if ($hasTightSet) {
                $tightCount++;
            }
        }

        $ratio = $tightCount / max(1, $h2h->count());
        $pts = round($ratio * 10, 1);
        return [$pts, "{$tightCount}/{$h2h->count()} confrontation(s) passée(s) serrée(s)"];
    }

    private function scoreTiebreakFrequency(?TennisPlayerSeasonStat $a, ?TennisPlayerSeasonStat $b): array
    {
        if (!$a || !$b) {
            return [0, 'stats de saison indisponibles'];
        }
        $rateA = $a->tiebreakRatePerMatch();
        $rateB = $b->tiebreakRatePerMatch();
        if ($rateA === null || $rateB === null) {
            return [0, 'aucun match recensé'];
        }
        $avgRate = ($rateA + $rateB) / 2;
        // 0 tie-break/match -> 0 pt, >= 0.5 tie-break/match -> 10 pts
        $pts = min(10, ($avgRate / 0.5) * 10);
        return [round($pts, 1), "taux tie-break moyen: " . round($avgRate, 2) . "/match"];
    }

    private function scoreWinRateSimilarity(?TennisPlayerSeasonStat $a, ?TennisPlayerSeasonStat $b): array
    {
        if (!$a || !$b || !$a->matches_count || !$b->matches_count) {
            return [0, 'stats de saison indisponibles'];
        }
        $winRateA = 100 * $a->wins / $a->matches_count;
        $winRateB = 100 * $b->wins / $b->matches_count;
        $diff = abs($winRateA - $winRateB);
        // diff 0 -> 5 pts, diff >= 40 -> 0 pt
        $pts = max(0, 5 - ($diff / 40) * 5);
        return [round($pts, 1), "% victoires " . round($winRateA) . "% vs " . round($winRateB) . "% (écart " . round($diff) . "pt)"];
    }
}
