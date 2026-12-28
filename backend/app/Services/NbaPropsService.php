<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Analyse des props joueurs d'un match NBA à partir de nba_player_games :
 * forme, faiblesses de l'adversaire au poste du joueur, matchs contre des
 * défenses du même niveau, fatigue et absences. Uniquement avec les matchs
 * joués avant celui-ci, pour pouvoir comparer plus tard au résultat réel.
 */
class NbaPropsService
{
    /** Props proposées par les bookmakers => colonnes à additionner. */
    public const STATS = [
        'points' => ['points'],
        'rebounds' => ['rebounds'],
        'assists' => ['assists'],
        'threes' => ['threes_made'],
        'pra' => ['points', 'rebounds', 'assists'],
        'pr' => ['points', 'rebounds'],
        'pa' => ['points', 'assists'],
        'ra' => ['rebounds', 'assists'],
    ];

    private const MIN_GAMES = 5;
    private const MIN_MINUTES = 15;
    private const WEAK_DEFENSES = 10;

    public function forEvent(int $eventId): ?array
    {
        $match = DB::table('matches')->where('event_id', $eventId)->first();
        if (!$match) {
            return null;
        }

        $kickoff = Carbon::parse("{$match->match_start_date} {$match->match_start_time}");
        // La saison NBA commence en octobre.
        $since = Carbon::create($kickoff->month >= 9 ? $kickoff->year : $kickoff->year - 1, 10, 1);
        $games = DB::table('nba_player_games')
            ->whereBetween('played_at', [$since, $kickoff->copy()->subHour()])
            ->where('event_id', '!=', $eventId)
            ->orderByDesc('played_at')->get();

        $sides = ['home' => (int) $match->team_1_sofascore_id, 'away' => (int) $match->team_2_sofascore_id];
        $defense = $this->defense($games);
        $team = $this->teamStats($games);
        $names = DB::table('teams')->whereIn('sofascore_id', $games->pluck('team_sofascore_id')->merge($sides)->unique())
            ->pluck('name', 'sofascore_id');
        $absences = collect(json_decode(DB::table('nba_absences')->where('event_id', $eventId)->value('players') ?? '[]', true));

        $out = ['event_id' => $eventId, 'games_analysed' => $games->unique('event_id')->count(), 'teams' => []];
        foreach ($sides as $side => $teamId) {
            $opponent = $sides[$side === 'home' ? 'away' : 'home'];
            $last = $games->firstWhere('team_sofascore_id', $teamId);
            $out['teams'][$side] = [
                'id' => $teamId,
                'name' => $names[$teamId] ?? null,
                'rest_days' => $last ? (int) Carbon::parse($last->played_at)->startOfDay()->diffInDays($kickoff->copy()->startOfDay()) : null,
                'concedes' => $team[$teamId] ?? null,
                'absences' => $absences->where('team', $side)->values(),
                'players' => $this->players($games, $teamId, $opponent, $defense, $names, $absences->pluck('id')->all()),
            ];
        }

        return $out;
    }

    /** Joueurs réguliers de l'équipe (dernier match joué avec elle), les plus utilisés d'abord. */
    private function players(Collection $games, int $teamId, int $opponent, array $defense, Collection $names, array $absent): array
    {
        $recent = $games->where('team_sofascore_id', $teamId)->pluck('event_id')->unique()->take(5);
        $ids = $games->where('team_sofascore_id', $teamId)->whereIn('event_id', $recent)->pluck('player_sofascore_id')->unique();
        $byPlayer = $games->whereIn('player_sofascore_id', $ids)->groupBy('player_sofascore_id');

        return $byPlayer->map(function (Collection $rows, $id) use ($teamId, $opponent, $defense, $names, $absent) {
            $rows = $rows->values();
            $minutes = $rows->take(10)->avg('seconds') / 60;
            if ((int) $rows[0]->team_sofascore_id !== $teamId || $rows->count() < self::MIN_GAMES || $minutes < self::MIN_MINUTES) {
                return null;
            }
            $position = $rows[0]->primary_position ?: $rows[0]->position;
            $points = $rows->sum('points');

            $stats = [];
            foreach (self::STATS as $key => $columns) {
                $values = $rows->map(fn ($r) => $this->value($r, $columns));
                $line = floor($this->median($values)) + 0.5; // ligne indicative, faute de celle du bookmaker
                $weak = $defense[$position][$key]['weakest'] ?? [];
                $similar = $rows->filter(fn ($r) => in_array((int) $r->opponent_sofascore_id, $weak, true))
                    ->map(fn ($r) => $this->value($r, $columns));

                $stats[$key] = [
                    'season' => round($values->avg(), 1),
                    'last10' => round($values->take(10)->avg(), 1),
                    'last5' => round($values->take(5)->avg(), 1),
                    'values' => $values->all(),
                    'line' => $line,
                    'opponent' => $defense[$position][$key]['teams'][$opponent] ?? null,
                    'opponent_is_weak' => in_array($opponent, $weak, true),
                    'vs_weak' => $similar->values()->all(),
                ];
            }

            return [
                'id' => (int) $id,
                'name' => $rows[0]->player_name,
                'position' => $position,
                'absent' => in_array((int) $id, $absent, true),
                'games' => $rows->count(),
                'minutes' => round($minutes, 1),
                'minutes_last5' => round($rows->take(5)->avg('seconds') / 60, 1),
                'starter' => $rows->take(5)->sum('is_starter') >= 3,
                'ft_share' => $points ? (int) round(100 * $rows->sum('ft_made') / $points) : 0,
                'history' => $rows->take(10)->map(fn ($r) => [
                    'date' => substr($r->played_at, 0, 10),
                    'opponent' => $names[$r->opponent_sofascore_id] ?? null,
                    'minutes' => (int) round($r->seconds / 60),
                ])->all(),
                'stats' => $stats,
            ];
        })->filter()->sortByDesc('minutes')->values()->all();
    }

    /**
     * Ce que chaque équipe concède à chaque poste : production des joueurs adverses
     * de ce poste comparée à leur propre moyenne de saison (diff en %). Un simple
     * total par poste dépendrait surtout de la composition des équipes affrontées.
     * Rang 1 = celle contre qui ils font le mieux.
     */
    private function defense(Collection $games): array
    {
        $rows = $games->where('seconds', '>=', 600);
        $regulars = $rows->groupBy('player_sofascore_id')->filter(fn ($r) => $r->count() >= self::MIN_GAMES);

        $sums = [];
        foreach ($regulars as $playerRows) {
            $position = $playerRows->first()->primary_position ?: $playerRows->first()->position;
            foreach (self::STATS as $key => $columns) {
                $usual = $playerRows->avg(fn ($r) => $this->value($r, $columns));
                foreach ($playerRows as $r) {
                    $cell = &$sums[$position][$key][$r->opponent_sofascore_id];
                    $cell ??= ['actual' => 0, 'usual' => 0, 'n' => 0];
                    $cell['actual'] += $this->value($r, $columns);
                    $cell['usual'] += $usual;
                    $cell['n']++;
                    unset($cell);
                }
            }
        }

        $out = [];
        foreach ($sums as $position => $stats) {
            foreach ($stats as $key => $teams) {
                $diff = collect($teams)
                    ->filter(fn ($t) => $t['usual'] > 0 && $t['n'] >= self::MIN_GAMES)
                    ->map(fn ($t) => ['diff' => round(100 * $t['actual'] / $t['usual'] - 100, 1), 'n' => $t['n']])
                    ->sortByDesc('diff');
                $rank = 0;
                $out[$position][$key] = [
                    'teams' => $diff->map(function ($t) use (&$rank, $diff) {
                        return $t + ['rank' => ++$rank, 'of' => $diff->count()];
                    })->all(),
                    'weakest' => $diff->keys()->take(self::WEAK_DEFENSES)->map(fn ($t) => (int) $t)->all(),
                ];
            }
        }

        return $out;
    }

    /** Rebonds et lancers francs concédés, tirs manqués, par match et avec le rang (1 = le plus). */
    private function teamStats(Collection $games): array
    {
        $against = $games->groupBy('opponent_sofascore_id');
        $own = $games->groupBy('team_sofascore_id');
        $perGame = fn (Collection $r, callable $f) => round($r->sum($f) / max(1, $r->unique('event_id')->count()), 1);
        $tables = [
            'rebounds' => $against->map(fn ($r) => $perGame($r, fn ($x) => $x->rebounds)),
            'free_throws' => $against->map(fn ($r) => $perGame($r, fn ($x) => $x->ft_attempted)),
            'missed_shots' => $own->map(fn ($r) => $perGame($r, fn ($x) => $x->fg_attempted - $x->fg_made)),
        ];

        $out = [];
        foreach ($tables as $key => $table) {
            $rank = 0;
            foreach ($table->sortDesc() as $teamId => $avg) {
                $out[$teamId][$key] = ['avg' => $avg, 'rank' => ++$rank, 'of' => $table->count()];
            }
        }

        return $out;
    }

    private function value(object $row, array $columns): int
    {
        return array_sum(array_map(fn ($c) => (int) $row->{$c}, $columns));
    }

    private function median(Collection $values): float
    {
        return (float) ($values->median() ?? 0);
    }
}
