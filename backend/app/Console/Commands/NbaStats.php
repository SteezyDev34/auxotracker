<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Feuilles de match NBA, récupérées par script/fetch_nba_stats.py :
 *   nba:stats --status   équipes, matchs déjà enregistrés, joués à lire, à venir (JSON)
 *   nba:stats            enregistre les matchs lus sur l'entrée standard (JSON)
 */
class NbaStats extends Command
{
    public const TOURNAMENT = 132;

    protected $signature = 'nba:stats {--status : Afficher ce qui reste à récupérer}';

    protected $description = 'Statistiques des joueurs NBA match par match';

    private const FIELDS = [
        'points' => 'points', 'rebounds' => 'rebounds', 'offensive_rebounds' => 'offensiveRebounds',
        'assists' => 'assists', 'threes_made' => 'threePointsMade',
        'fg_made' => 'fieldGoalsMade', 'fg_attempted' => 'fieldGoalAttempts',
        'ft_made' => 'freeThrowsMade', 'ft_attempted' => 'freeThrowAttempts',
        'steals' => 'steals', 'blocks' => 'blocks', 'turnovers' => 'turnovers',
    ];

    public function handle(): int
    {
        return $this->option('status') ? $this->status() : $this->store();
    }

    private function status(): int
    {
        // matches garde l'heure de Paris.
        $now = now('Europe/Paris');
        $matches = DB::table('matches')->where('tournament_sofascore_id', self::TOURNAMENT)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['postponed', 'canceled', 'moved']));
        $between = fn ($from, $to) => (clone $matches)
            ->whereRaw('TIMESTAMP(match_start_date, match_start_time) BETWEEN ? AND ?', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->pluck('event_id');

        $stored = DB::table('nba_player_games')->distinct()->pluck('event_id');

        $this->line(json_encode([
            'teams' => (clone $matches)->pluck('team_1_sofascore_id')->merge((clone $matches)->pluck('team_2_sofascore_id'))->filter()->unique()->values(),
            'stored' => $stored,
            'to_read' => $between($now->copy()->subDays(10), $now->copy()->subHours(3))->diff($stored)->values(),
            'upcoming' => $between($now, $now->copy()->addHours(30))->values(),
        ]));

        return self::SUCCESS;
    }

    private function store(): int
    {
        $data = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($data)) {
            $this->error('JSON illisible');

            return self::FAILURE;
        }

        $games = $lines = 0;
        foreach ($data['games'] ?? [] as $game) {
            $rows = $this->rows($game);
            if (!$rows) {
                continue;
            }
            DB::table('nba_player_games')->upsert($rows, ['event_id', 'player_sofascore_id'],
                array_diff(array_keys($rows[0]), ['event_id', 'player_sofascore_id', 'created_at']));
            $games++;
            $lines += count($rows);
        }

        foreach ($data['absences'] ?? [] as $eventId => $players) {
            DB::table('nba_absences')->updateOrInsert(['event_id' => $eventId],
                ['players' => json_encode($players, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->info("{$games} match(s), {$lines} lignes joueurs, " . count($data['absences'] ?? []) . ' match(s) à venir');

        return self::SUCCESS;
    }

    /** Lignes des joueurs entrés en jeu. Vide si la feuille de match est incomplète. */
    private function rows(array $game): array
    {
        $teams = ['home' => $game['home'] ?? null, 'away' => $game['away'] ?? null];
        $rows = [];
        foreach (['home' => 'away', 'away' => 'home'] as $side => $other) {
            $count = 0;
            foreach ($game['lineups'][$side]['players'] ?? [] as $entry) {
                $stats = $entry['statistics'] ?? [];
                if (empty($entry['player']['id']) || empty($stats['secondsPlayed'])) {
                    continue;
                }
                $count++;
                $row = [
                    'event_id' => $game['id'],
                    'played_at' => date('Y-m-d H:i:s', $game['start']),
                    'player_sofascore_id' => $entry['player']['id'],
                    'player_name' => $entry['player']['name'],
                    'position' => $entry['position'] ?? $entry['player']['position'] ?? null,
                    'primary_position' => $entry['player']['primaryPosition'] ?? null,
                    'team_sofascore_id' => $teams[$side],
                    'opponent_sofascore_id' => $teams[$other],
                    'is_home' => $side === 'home',
                    'is_starter' => empty($entry['substitute']),
                    'seconds' => (int) $stats['secondsPlayed'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                foreach (self::FIELDS as $column => $field) {
                    $row[$column] = max(0, (int) ($stats[$field] ?? 0));
                }
                $rows[] = $row;
            }
            if ($count < 5) {
                return [];
            }
        }

        return $rows;
    }
}
