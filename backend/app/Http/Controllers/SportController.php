<?php

namespace App\Http\Controllers;

use App\Models\Sport;
use App\Models\League;
use App\Models\Team;
use App\Models\TennisPlayerStatsNotFound;
use App\Services\BookmakerTeamNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SportController extends Controller
{
    /**
     * Récupérer tous les sports
     */
    public function index(): JsonResponse
    {
        try {
            $sports = Sport::all();

            return response()->json([
                'success' => true,
                'data' => $sports
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des sports',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Récupérer les ligues d'un sport spécifique
     */
    public function getLeagues(Request $request, $sportId): JsonResponse
    {
        try {
            $leagues = League::where('sport_id', $sportId)
                ->with('country:id,name') // Charger la relation country
                ->orderByDesc('priority')
                ->orderBy('name')
                ->get(['id', 'name', 'img', 'country_id', 'priority']); // Inclure priority

            return response()->json([
                'success' => true,
                'data' => $leagues
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des ligues',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Récupérer les équipes d'une ligue spécifique
     */
    public function getTeams(Request $request, $leagueId): JsonResponse
    {
        try {
            // Utiliser la table pivot `league_team` via la relation `leagues`
            $teams = Team::whereHas('leagues', function ($q) use ($leagueId) {
                $q->where('leagues.id', $leagueId);
            })->orderBy('name')
              ->get(['id', 'name', 'nickname', 'img']);

            return response()->json([
                'success' => true,
                'data' => $teams
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des équipes',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Récupérer les équipes d'un sport spécifique (toutes ligues confondues)
     */
    public function getTeamsBySport(Request $request, $sportId): JsonResponse
    {
        try {
            // Build subquery to compute max priority per team for the given sport
            $sub = DB::table('league_team')
                ->join('leagues', 'leagues.id', '=', 'league_team.league_id')
                ->where('leagues.sport_id', $sportId)
                ->select('league_team.team_id', DB::raw('MAX(leagues.priority) as max_priority'))
                ->groupBy('league_team.team_id');

            $teams = Team::leftJoinSub($sub, 'lp', function ($join) {
                $join->on('teams.id', '=', 'lp.team_id');
            })
                ->with(['leagues:id,name'])
                ->orderByDesc('lp.max_priority')
                ->orderBy('teams.name')
                ->get(['teams.id', 'teams.name', 'teams.nickname', 'teams.img']);

            return response()->json([
                'success' => true,
                'data' => $teams
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des équipes par sport',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Rechercher les ligues d'un sport avec pagination
     */
    public function searchLeaguesBySport(Request $request, $sportId): JsonResponse
    {
        try {
            $search = $request->get('search', '');
            $page = (int) $request->get('page', 1);
            $limit = min((int) $request->get('limit', 30), 50); // Limiter à 50 max, défaut 30
            $countryId = $request->get('country_id'); // Filtre optionnel par pays

            $query = League::where('sport_id', $sportId)
                ->with('country:id,name') // Charger la relation country
                ->orderBy('name');

            // Appliquer le filtre de recherche si fourni
            if (!empty($search)) {
                $query->where('name', 'LIKE', '%' . $search . '%');
            }

            // Appliquer le filtre par pays si fourni
            if (!empty($countryId)) {
                $query->where('country_id', $countryId);
            }

            // Calculer l'offset
            $offset = ($page - 1) * $limit;

            // Récupérer le total pour la pagination
            $total = $query->count();

            // Récupérer les résultats avec pagination
            $leagues = $query->skip($offset)
                ->take($limit)
                ->get(['id', 'name', 'img', 'country_id']); // Inclure country_id

            // Déterminer s'il y a plus de résultats
            $hasMore = ($offset + $limit) < $total;

            return response()->json([
                'success' => true,
                'data' => $leagues,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $limit,
                    'total' => $total,
                    'has_more' => $hasMore
                ],
                'hasMore' => $hasMore // Pour compatibilité avec le frontend
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la recherche des ligues',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Rechercher les équipes d'un sport avec pagination et filtrage par ligue et pays
     */
    public function searchTeamsBySport(Request $request, $sportId): JsonResponse
    {
        try {
            $search = $request->get('search', '');
            $page = (int) $request->get('page', 1);
            $limit = min((int) $request->get('limit', 200), 200); // Limiter à 50 max, défaut 30
            $leagueId = $request->get('league_id'); // Filtre optionnel par ligue
            $countryId = $request->get('country_id'); // Filtre optionnel par pays
            $priorityOnly = $request->get('priority_only', false); // Filtrer uniquement les équipes prioritaires

            // Détecter si le sport est le tennis (par slug)
            $sportModel = Sport::find($sportId);
            $isTennis = $sportModel && strtolower($sportModel->slug) === 'tennis';

            // Build base subquery to compute max priority per team within the sport
            $baseSub = DB::table('league_team')
                ->join('leagues', 'leagues.id', '=', 'league_team.league_id')
                ->where('leagues.sport_id', $sportId)
                ->select('league_team.team_id', DB::raw('MAX(leagues.priority) as max_priority'))
                ->groupBy('league_team.team_id');

            // Start building main query
            $query = Team::leftJoinSub($baseSub, 'lp', function ($join) {
                $join->on('teams.id', '=', 'lp.team_id');
            })
            // Filtrer uniquement les équipes qui ont au moins une ligue dans ce sport
            ->whereNotNull('lp.team_id')
            ->with(['leagues:id,name']);

            // Si priority_only = true, ne retourner que les équipes avec priority > 0
            if ($priorityOnly) {
                $query->where('lp.max_priority', '>', 0);
            }

            // Apply country filter: require a league in that country (works for tennis and other sports)
            if (!empty($countryId)) {
                $query->whereExists(function ($q) use ($countryId) {
                    $q->select(DB::raw(1))
                        ->from('league_team')
                        ->join('leagues', 'leagues.id', '=', 'league_team.league_id')
                        ->whereRaw('league_team.team_id = teams.id')
                        ->where('leagues.country_id', $countryId);
                });
            }

            // Apply search filter and advanced ordering
            if (!empty($search)) {
                // Recherche LIKE dans name, nickname et short_name
                $query->where(function ($q) use ($search) {
                    $q->where('teams.name', 'LIKE', '%' . $search . '%')
                        ->orWhere('teams.nickname', 'LIKE', '%' . $search . '%')
                        ->orWhere('teams.short_name', 'LIKE', '%' . $search . '%');
                });

                $searchLower = mb_strtolower($search);
                $searchStartsWith = $searchLower . '%';

                // Ordre de tri : 
                // 1) Priorité de ligue (DESC)
                // 2) Correspondance exacte dans name, nickname OU short_name (score 3)
                // 3) Commence par le terme recherché (LIKE 'terme%') (score 2)
                // 4) Contient le terme (LIKE '%terme%') (score 1 - par défaut)
                // 5) Ordre alphabétique
                $query->orderByDesc('lp.max_priority')
                      ->orderByRaw(
                          "CASE 
                            WHEN LOWER(teams.name) = ? OR LOWER(teams.nickname) = ? OR LOWER(teams.short_name) = ? THEN 3
                            WHEN LOWER(teams.name) LIKE ? OR LOWER(teams.nickname) LIKE ? OR LOWER(teams.short_name) LIKE ? THEN 2
                            ELSE 1
                          END DESC",
                          [$searchLower, $searchLower, $searchLower, $searchStartsWith, $searchStartsWith, $searchStartsWith]
                      )
                      ->orderBy('teams.name');
            } else {
                // No search term: league priority first, then alphabetical
                $query->orderByDesc('lp.max_priority')
                      ->orderBy('teams.name');
            }

            // Appliquer le filtre par ligue si fourni (garde compatibilité avec l'ancienne API)
            // Filtrer via la table pivot `league_team` pour tenir compte des équipes appartenant à plusieurs ligues
            if (!empty($leagueId)) {
                $query->whereExists(function ($q) use ($leagueId) {
                    $q->select(DB::raw(1))
                        ->from('league_team')
                        ->whereRaw('league_team.team_id = teams.id')
                        ->where('league_team.league_id', $leagueId);
                });
            }

            // Calculer l'offset
            $offset = ($page - 1) * $limit;

            // Récupérer le total pour la pagination
            $total = $query->count();

            // Récupérer les résultats avec pagination
            $teams = $query->skip($offset)
                ->take($limit)
                ->get(['id', 'name', 'nickname', 'short_name', 'img', 'league_id', 'sofascore_id']);

            // Déterminer s'il y a plus de résultats
            $hasMore = ($offset + $limit) < $total;

            return response()->json([
                'success' => true,
                'data' => $teams,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $limit,
                    'total' => $total,
                    'has_more' => $hasMore
                ],
                'hasMore' => $hasMore // Pour compatibilité avec le frontend
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la recherche des équipes',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Récupérer les pays qui ont des ligues pour un sport spécifique
     */
    public function getCountriesBySport(Request $request, $sportId): JsonResponse
    {
        try {
            $search = $request->get('search', '');

            $query = \App\Models\Country::whereHas('leagues', function ($q) use ($sportId) {
                $q->where('sport_id', $sportId);
            })
                ->select('id', 'name', 'code', 'slug')
                ->orderBy('name');

            // Appliquer le filtre de recherche si fourni
            if (!empty($search)) {
                $query->where('name', 'LIKE', '%' . $search . '%');
            }

            $countries = $query->get();

            return response()->json([
                'success' => true,
                'data' => $countries
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des pays pour ce sport',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Liste des sofascore_id d'équipes déjà pourvues d'un logo en base, pour
     * un sport donné — utilisé par fetch_sofascore_cache.py afin de ne pas
     * retélécharger un logo déjà présent en prod quand le cache local a été
     * archivé/vidé entre deux runs. Ne concerne QUE les logos d'équipe :
     * effectifs joueurs et statistiques changent en cours d'année/chaque jour
     * et doivent toujours être refetchés.
     */
    public function getTeamsWithLogoBySport(Request $request, $sportId): JsonResponse
    {
        try {
            // Accepte un id numérique (table sports) ou un slug (ex: "football") —
            // le script de fetch Python ne connaît que les slugs.
            $resolvedSportId = ctype_digit((string) $sportId)
                ? (int) $sportId
                : \App\Models\Sport::where('slug', $sportId)->orWhere('name', $sportId)->value('id');

            $ids = Team::whereHas('league', function ($q) use ($resolvedSportId) {
                    $q->where('sport_id', $resolvedSportId);
                })
                ->orWhereHas('leagues', function ($q) use ($resolvedSportId) {
                    $q->where('sport_id', $resolvedSportId);
                })
                ->whereNotNull('sofascore_id')
                ->whereNotNull('img')
                ->pluck('sofascore_id');

            return response()->json([
                'success' => true,
                'data' => $ids,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des équipes avec logo',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sofascore_id des joueurs de tennis dont les détails "statiques" (date de
     * naissance, taille, main directrice...) sont déjà en base — utilisé par
     * fetch_sofascore_cache.py pour ne pas retélécharger ces infos si elles ne
     * peuvent de toute façon plus changer. Ne concerne QUE les détails :
     * les statistiques (year-statistics), elles, changent chaque jour et
     * doivent toujours être refetchées.
     */
    public function getTennisPlayersWithDetails(): JsonResponse
    {
        try {
            $ids = Team::whereNotNull('sofascore_id')
                ->whereNotNull('date_of_birth')
                ->pluck('sofascore_id');

            return response()->json([
                'success' => true,
                'data' => $ids,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des joueurs tennis avec détails',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sofascore_id des joueurs de tennis dont les stats de la saison en cours
     * ont été fetchées il y a moins de $days jours — permet au script de fetch
     * (fetch_sofascore_cache.py) de ne pas refaire le fetch year-statistics à
     * chaque cycle alors que le cache local est archivé/vidé après chaque sync.
     * Les stats saison ne changent significativement qu'après plusieurs matchs
     * joués, pas besoin de les refetcher tous les jours.
     */
    public function getTennisPlayersWithFreshSeasonStats(Request $request): JsonResponse
    {
        try {
            $days = (int) $request->get('days', 7);
            $year = (int) $request->get('year', now()->year);

            $ids = Team::whereNotNull('teams.sofascore_id')
                ->join('tennis_player_season_stats', 'tennis_player_season_stats.team_id', '=', 'teams.id')
                ->where('tennis_player_season_stats.season_year', $year)
                ->where('tennis_player_season_stats.fetched_at', '>=', now()->subDays($days))
                ->distinct()
                ->pluck('teams.sofascore_id');

            return response()->json([
                'success' => true,
                'data' => $ids,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des joueurs tennis avec stats fraîches',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sofascore_id des joueurs de tennis dont l'absence de stats année en
     * cours a été confirmée (404 Sofascore) il y a moins de $days jours —
     * permet au script de fetch (fetch_sofascore_cache.py), même lancé sur
     * une autre machine, de ne pas re-tenter ce fetch inutilement.
     */
    public function getTennisPlayersWithStatsNotFound(Request $request): JsonResponse
    {
        try {
            $days = (int) $request->get('days', 183);
            $year = (int) $request->get('year', now()->year);

            $ids = Team::whereNotNull('teams.sofascore_id')
                ->join('tennis_player_stats_not_found', 'tennis_player_stats_not_found.team_id', '=', 'teams.id')
                ->where('tennis_player_stats_not_found.season_year', $year)
                ->where('tennis_player_stats_not_found.confirmed_at', '>=', now()->subDays($days))
                ->distinct()
                ->pluck('teams.sofascore_id');

            return response()->json([
                'success' => true,
                'data' => $ids,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des joueurs tennis sans stats confirmées',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Enregistre qu'un 404 Sofascore sur year-statistics a été confirmé pour
     * ce joueur/année — appelé directement par fetch_sofascore_cache.py pour
     * que toutes les machines en bénéficient immédiatement (pas besoin
     * d'attendre le cycle sync+import).
     */
    public function reportTennisPlayerStatsNotFound(Request $request, int $sofascoreId): JsonResponse
    {
        try {
            $year = (int) $request->get('year', now()->year);

            $player = Team::where('sofascore_id', $sofascoreId)->first();
            if (!$player) {
                return response()->json([
                    'success' => false,
                    'message' => 'Joueur introuvable en base pour ce sofascore_id',
                ], 404);
            }

            TennisPlayerStatsNotFound::updateOrCreate(
                ['team_id' => $player->id, 'season_year' => $year],
                ['confirmed_at' => now()]
            );

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => "Erreur lors de l'enregistrement du 404 stats joueur",
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Enregistre un surnom (alias) pour une équipe déjà identifiée -- appelé par
     * un bot après qu'une résolution de nom (IA ou manuelle) ait confirmé qu'un
     * terme différent (ex: "Venise", traduction française) désigne la même
     * équipe qu'un nom déjà connu en base (ex: "Venezia"). But : enrichir
     * `teams.nickname` une fois pour toutes, pour que `teams/search` trouve la
     * correspondance directement la prochaine fois sans repasser par l'IA.
     * `team_name` est recherché par nom exact OU par nickname existant (pas par
     * ID, le bot appelant ne le connaît pas forcément) ; `Team::addNickname`
     * gère déjà la déduplication insensible à la casse.
     */
    public function reportTeamNickname(Request $request, $sportId): JsonResponse
    {
        $validated = $request->validate([
            'team_name' => 'required|string|max:191',
            'nickname' => 'required|string|max:191',
        ]);

        try {
            $teamName = trim($validated['team_name']);
            $nickname = trim($validated['nickname']);
            $teamNameLower = mb_strtolower($teamName);

            $team = Team::whereExists(function ($q) use ($sportId) {
                    $q->select(DB::raw(1))
                        ->from('league_team')
                        ->join('leagues', 'leagues.id', '=', 'league_team.league_id')
                        ->whereRaw('league_team.team_id = teams.id')
                        ->where('leagues.sport_id', $sportId);
                })
                ->where(function ($q) use ($teamNameLower) {
                    $q->whereRaw('LOWER(teams.name) = ?', [$teamNameLower])
                      ->orWhereRaw('LOWER(teams.nickname) LIKE ?', ['%' . $teamNameLower . '%']);
                })
                ->first();

            if (!$team) {
                return response()->json([
                    'success' => false,
                    'message' => 'Équipe introuvable pour ce sport avec ce nom',
                ], 404);
            }

            $team->addNickname($nickname);

            return response()->json([
                'success' => true,
                'data' => [
                    'team_id' => $team->id,
                    'name' => $team->name,
                    'nickname' => $team->nickname,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => "Erreur lors de l'enregistrement du surnom d'équipe",
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Noms donnés par un bookmaker aux deux équipes d'un match qu'il affiche :
     * enregistrés en surnoms si le match est reconnu sans ambiguïté en base.
     */
    public function reportBookmakerNames(Request $request, int $sportId, BookmakerTeamNames $service): JsonResponse
    {
        $v = $request->validate([
            'kickoff' => 'required|integer|min:1',
            'team_1' => 'required|array|min:1|max:4',
            'team_2' => 'required|array|min:1|max:4',
            'team_1.*' => 'required|string|max:191',
            'team_2.*' => 'required|string|max:191',
        ]);

        return response()->json([
            'success' => true,
            'added' => $service->enregistrer($sportId, $v['kickoff'], [$v['team_1'], $v['team_2']]),
        ]);
    }
}
