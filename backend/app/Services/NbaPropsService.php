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

    // Réglages calés sur les 478 premiers matchs de la saison 2026-27.
    private const HALF_LIFE = 10;      // un match d'il y a 10 matchs compte moitié moins
    private const OPPONENT_WEIGHT = 200; // l'effet de l'adversaire est faible : il faut beaucoup de matchs pour y croire

    // Sélection des « meilleurs props ».
    private const MIN_EDGE = 0.05;
    private const MAX_EDGE = 0.15;     // au-delà, Stake sait sans doute quelque chose qu'on ignore
    private const PICK_MIN_GAMES = 15;
    private const PICK_MIN_MINUTES = 18;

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
        $lines = DB::table('nba_prop_lines')->where('event_id', $eventId)->get()
            ->keyBy(fn ($l) => "{$l->player_sofascore_id}-{$l->stat}");
        $absences = collect(json_decode(DB::table('nba_absences')->where('event_id', $eventId)->value('players') ?? '[]', true));

        $out = ['event_id' => $eventId, 'games_analysed' => $games->unique('event_id')->count(),
            'lines_at' => $lines->max('captured_at'), 'teams' => []];
        foreach ($sides as $side => $teamId) {
            $opponent = $sides[$side === 'home' ? 'away' : 'home'];
            $last = $games->firstWhere('team_sofascore_id', $teamId);
            $out['teams'][$side] = [
                'id' => $teamId,
                'name' => $names[$teamId] ?? null,
                'rest_days' => $last ? (int) Carbon::parse($last->played_at)->startOfDay()->diffInDays($kickoff->copy()->startOfDay()) : null,
                'concedes' => $team[$teamId] ?? null,
                'absences' => $absences->where('team', $side)->values(),
                'players' => $this->players($games, $teamId, $opponent, $defense, $names, $absences->pluck('id')->all(), $lines),
            ];
        }

        return $out;
    }

    /** Joueurs réguliers de l'équipe (dernier match joué avec elle), les plus utilisés d'abord. */
    private function players(Collection $games, int $teamId, int $opponent, array $defense, Collection $names, array $absent, Collection $lines): array
    {
        $recent = $games->where('team_sofascore_id', $teamId)->pluck('event_id')->unique()->take(5);
        $ids = $games->where('team_sofascore_id', $teamId)->whereIn('event_id', $recent)->pluck('player_sofascore_id')->unique();
        $byPlayer = $games->whereIn('player_sofascore_id', $ids)->groupBy('player_sofascore_id');

        return $byPlayer->map(function (Collection $rows, $id) use ($teamId, $opponent, $defense, $names, $absent, $lines) {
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
                $stake = $lines->get("{$id}-{$key}");
                // Sans ligne Stake : valeur habituelle du joueur, à titre indicatif.
                $line = $stake ? (float) $stake->line : floor($this->median($values)) + 0.5;
                $weak = $defense[$position][$key]['weakest'] ?? [];
                $similar = $rows->filter(fn ($r) => in_array((int) $r->opponent_sofascore_id, $weak, true))
                    ->map(fn ($r) => $this->value($r, $columns));

                $stats[$key] = [
                    'season' => round($values->avg(), 1),
                    'last10' => round($values->take(10)->avg(), 1),
                    'last5' => round($values->take(5)->avg(), 1),
                    'values' => $values->all(),
                    'line' => $line,
                    'stake' => $stake ? [
                        'over' => $stake->odds_over !== null ? (float) $stake->odds_over : null,
                        'under' => $stake->odds_under !== null ? (float) $stake->odds_under : null,
                        'prob_over' => $stake->prob_over !== null ? (float) $stake->prob_over : null,
                        'pick' => $stake->pick,
                        'at' => $stake->captured_at,
                    ] : null,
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

    /**
     * Chance estimée et sélection pour chaque ligne Stake relevée à $capturedAt.
     * @return array id de la ligne => ['prob_over' => ?float, 'pick' => 'over'|'under'|null]
     */
    public function evaluate(int $eventId, string $capturedAt): array
    {
        $props = $this->forEvent($eventId);
        $lines = DB::table('nba_prop_lines')->where('event_id', $eventId)->where('captured_at', $capturedAt)
            ->get()->groupBy('player_sofascore_id');

        $out = [];
        foreach ($props['teams'] ?? [] as $team) {
            foreach ($team['players'] as $player) {
                $best = null;
                foreach ($lines->get($player['id'], []) as $l) {
                    $s = $player['stats'][$l->stat];
                    $prob = $this->probabilityOver($s['values'], (float) $l->line, $s['opponent']);
                    $out[$l->id] = ['prob_over' => $prob, 'pick' => null];
                    foreach (['over' => $prob, 'under' => 1 - $prob] as $side => $p) {
                        $odds = (float) $l->{"odds_{$side}"};
                        $edge = $odds > 1 ? $p - 1 / $odds : 0;
                        if ($edge > ($best['edge'] ?? 0) && $this->eligible($player, $s, (float) $l->line, $side, $edge)) {
                            $best = ['id' => $l->id, 'edge' => $edge, 'side' => $side];
                        }
                    }
                }
                // Une seule sélection par joueur : ses props gagnent ou perdent souvent ensemble.
                if ($best) {
                    $out[$best['id']]['pick'] = $best['side'];
                }
            }
        }

        return $out;
    }

    private function eligible(array $player, array $s, float $line, string $side, float $edge): bool
    {
        $hits = fn (array $v) => count(array_filter($v, fn ($x) => $side === 'over' ? $x > $line : $x < $line)) / max(1, count($v));
        $opponent = ($s['opponent']['diff'] ?? 0) * ($side === 'over' ? 1 : -1);

        return round($edge, 4) >= self::MIN_EDGE && $edge <= self::MAX_EDGE
            && !$player['absent']
            && $player['games'] >= self::PICK_MIN_GAMES
            && $player['minutes'] >= self::PICK_MIN_MINUTES
            && abs($player['minutes_last5'] - $player['minutes']) < 5
            && $hits(array_slice($s['values'], 0, 10)) >= 0.5
            && $hits($s['values']) >= 0.5
            && $opponent > -3;
    }

    /**
     * Chance de dépasser la ligne : moyenne qui privilégie les matchs récents, légèrement
     * corrigée par l'adversaire, avec une loi binomiale négative (valeurs entières, étalées).
     * $values va du plus récent au plus ancien.
     */
    public function probabilityOver(array $values, float $line, ?array $opponent): float
    {
        $n = count($values);
        $sum = $weights = $squares = 0;
        foreach ($values as $i => $v) {
            $w = 0.5 ** ($i / self::HALF_LIFE);
            $sum += $w * $v;
            $weights += $w;
            $squares += $w * $w;
        }
        $mean = $sum / $weights;
        $plain = array_sum($values) / $n;
        $variance = array_sum(array_map(fn ($v) => ($v - $plain) ** 2, $values)) / max(1, $n - 1);
        $variance *= 1 + $squares / $weights ** 2;
        if ($opponent) {
            $mean *= 1 + $opponent['n'] / ($opponent['n'] + self::OPPONENT_WEIGHT) * $opponent['diff'] / 100;
        }

        $mean = max($mean, 0.05);
        $variance = max($variance, $mean * 1.02);
        $p = $mean / $variance;
        $size = $mean ** 2 / ($variance - $mean);
        $log = $size * log($p);
        $under = 0;
        for ($k = 0; $k <= floor($line); $k++) {
            $under += exp($log);
            $log += log(($size + $k) / ($k + 1)) + log(1 - $p);
        }

        return round(min(1, max(0, 1 - $under)), 4);
    }

    /** Sélections d'une date, et bilan de toutes celles déjà jouées (mise fixe de 1). */
    public function picks(string $date): array
    {
        $sums = collect(self::STATS)->map(fn ($c) => implode(' + ', array_map(fn ($x) => "g.{$x}", $c)));
        $case = 'CASE l.stat ' . $sums->map(fn ($sql, $stat) => "WHEN '{$stat}' THEN {$sql}")->implode(' ') . ' END';
        $rows = DB::table('nba_prop_lines as l')
            ->join('matches as m', 'm.event_id', '=', 'l.event_id')
            ->leftJoin('teams as h', 'h.sofascore_id', '=', 'm.team_1_sofascore_id')
            ->leftJoin('teams as a', 'a.sofascore_id', '=', 'm.team_2_sofascore_id')
            ->leftJoin('nba_player_games as g', fn ($j) => $j->on('g.event_id', '=', 'l.event_id')
                ->on('g.player_sofascore_id', '=', 'l.player_sofascore_id'))
            ->whereNotNull('l.pick')
            ->selectRaw("l.*, m.match_start_date, m.match_start_time, h.name as home, a.name as away, {$case} as actual,
                EXISTS (SELECT 1 FROM nba_player_games x WHERE x.event_id = l.event_id) as played")
            ->get()->unique('id')
            ->map(function ($r) {
                $over = $r->pick === 'over';
                $odds = (float) ($over ? $r->odds_over : $r->odds_under);
                $prob = $over ? (float) $r->prob_over : 1 - (float) $r->prob_over;
                $result = !$r->played ? 'pending' : ($r->actual === null ? 'void' // le joueur n'a pas joué
                    : (((int) $r->actual > (float) $r->line) === $over ? 'win' : 'lost'));

                return [
                    'event_id' => (int) $r->event_id,
                    'date' => $r->match_start_date,
                    'time' => substr($r->match_start_time, 0, 5),
                    'match' => "{$r->home} - {$r->away}",
                    'player' => $r->player_name,
                    'stat' => $r->stat,
                    'side' => $r->pick,
                    'line' => (float) $r->line,
                    'odds' => $odds,
                    'prob' => round($prob, 4),
                    'edge' => round($prob - 1 / $odds, 4),
                    'captured_at' => $r->captured_at,
                    'actual' => $r->actual !== null ? (int) $r->actual : null,
                    'result' => $result,
                ];
            });

        $settled = $rows->whereIn('result', ['win', 'lost']);

        return [
            'picks' => $rows->where('date', $date)->sortByDesc('edge')->values()->all(),
            'record' => [
                'settled' => $settled->count(),
                'won' => $settled->where('result', 'win')->count(),
                'expected' => round($settled->sum('prob'), 1),
                'profit' => round($settled->sum(fn ($p) => $p['result'] === 'win' ? $p['odds'] - 1 : -1), 2),
            ],
        ];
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
