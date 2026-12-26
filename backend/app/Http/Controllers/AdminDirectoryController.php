<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Annuaire admin des équipes et des joueurs (lecture seule).
 * Accès protégé par le groupe de routes `role:admin,superadmin`.
 */
class AdminDirectoryController extends Controller
{
    private const TEAM_SORTS = [
        'sport' => ['sports.name', 'leagues.name', 'teams.name'],
        'league' => ['leagues.name', 'teams.name'],
        'team' => ['teams.name'],
    ];

    private const PLAYER_SORTS = [
        'sport' => ['sports.name', 'leagues.name', 'teams.name', 'players.name'],
        'league' => ['leagues.name', 'teams.name', 'players.name'],
        'team' => ['teams.name', 'players.name'],
        'player' => ['players.name'],
    ];

    public function teams(Request $request): JsonResponse
    {
        $filters = $this->filters($request, self::TEAM_SORTS);

        $query = Team::query()
            ->leftJoin('leagues', 'leagues.id', '=', 'teams.league_id')
            ->select(['teams.id', 'teams.name', 'teams.nickname', 'teams.img'])
            ->selectSub(
                Player::selectRaw('COUNT(*)')->whereColumn('players.team_id', 'teams.id'),
                'players_count'
            );

        $this->joinContext($query, $filters);

        foreach ($this->searchWords($filters) as $like) {
            $query->where(fn ($q) => $q->where('teams.name', 'LIKE', $like)
                ->orWhere('teams.nickname', 'LIKE', $like));
        }

        return $this->respond($query, $filters, self::TEAM_SORTS, 'teams.id');
    }

    public function players(Request $request): JsonResponse
    {
        $filters = $this->filters($request, self::PLAYER_SORTS);

        $query = Player::query()
            ->leftJoin('teams', 'teams.id', '=', 'players.team_id') // null = parti ou retraité
            ->leftJoin('leagues', 'leagues.id', '=', 'teams.league_id')
            ->select([
                'players.id', 'players.name', 'players.short_name', 'players.position', 'players.img',
                'teams.id as team_id', 'teams.name as team_name', 'teams.img as team_img',
            ]);

        $this->joinContext($query, $filters);

        if (!empty($filters['team_id'])) {
            $query->where('teams.id', $filters['team_id']);
        }

        // Chaque mot doit être trouvé dans le joueur ou son équipe ("messi miami")
        foreach ($this->searchWords($filters) as $like) {
            $query->where(fn ($q) => $q->where('players.name', 'LIKE', $like)
                ->orWhere('players.nickname', 'LIKE', $like)
                ->orWhere('players.short_name', 'LIKE', $like)
                ->orWhere('teams.name', 'LIKE', $like));
        }

        return $this->respond($query, $filters, self::PLAYER_SORTS, 'players.id');
    }

    private function filters(Request $request, array $sorts): array
    {
        return $request->validate([
            'sport_id' => 'nullable|integer',
            'league_id' => 'nullable|integer',
            'team_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'sort' => 'nullable|in:' . implode(',', array_keys($sorts)),
            'direction' => 'nullable|in:asc,desc',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);
    }

    private function searchWords(array $filters): array
    {
        $words = preg_split('/\s+/u', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);

        return array_map(
            fn ($w) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%',
            $words
        );
    }

    /** Ajoute sport, ligue et pays aux colonnes, et applique les filtres sport/ligue. */
    private function joinContext(Builder $query, array $filters): void
    {
        $query->leftJoin('sports', 'sports.id', '=', 'leagues.sport_id')
            ->leftJoin('countries', 'countries.id', '=', 'leagues.country_id')
            ->addSelect([
                'leagues.id as league_id', 'leagues.name as league_name', 'leagues.img as league_img',
                'sports.id as sport_id', 'sports.name as sport_name', 'countries.name as country_name',
            ]);

        if (!empty($filters['sport_id'])) {
            $query->where('leagues.sport_id', $filters['sport_id']);
        }

        if (!empty($filters['league_id'])) {
            // Une équipe peut jouer dans plusieurs compétitions (table pivot)
            $leagueId = $filters['league_id'];
            $query->where(fn ($q) => $q->where('teams.league_id', $leagueId)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('league_team')
                    ->whereColumn('league_team.team_id', 'teams.id')
                    ->where('league_team.league_id', $leagueId)));
        }
    }

    private function respond(Builder $query, array $filters, array $sorts, string $tieBreaker): JsonResponse
    {
        $direction = $filters['direction'] ?? 'asc';

        foreach ($sorts[$filters['sort'] ?? 'sport'] as $index => $column) {
            // Les équipes sans ligue restent en fin de liste
            if (!str_starts_with($column, 'teams.') && !str_starts_with($column, 'players.')) {
                $query->orderByRaw("$column IS NULL");
            }
            $query->orderBy($column, $index === 0 ? $direction : 'asc');
        }

        $page = $query->orderBy($tieBreaker)->paginate((int) ($filters['per_page'] ?? 50));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
