<?php

namespace App\Services;

use App\Console\Commands\NbaStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lecture immédiate des cotes Stake d'un match NBA : le site dépose une demande, le Mac la voit
 * dans un petit fichier public (martingale, releve_props_nba.py --ecoute) et renvoie les cotes.
 */
class NbaOddsRequests
{
    /** Au-delà, le Mac n'a pas répondu. */
    private const TIMEOUT = 90;

    /** Matchs NBA des prochaines 24 h, pas encore commencés. */
    public function upcoming(): Collection
    {
        // matches garde l'heure de Paris.
        $now = now('Europe/Paris');

        return DB::table('matches as m')
            ->join('teams as h', 'h.sofascore_id', '=', 'm.team_1_sofascore_id')
            ->join('teams as a', 'a.sofascore_id', '=', 'm.team_2_sofascore_id')
            ->where('m.tournament_sofascore_id', NbaStats::TOURNAMENT)
            ->whereBetween('m.match_start_date', [$now->toDateString(), $now->copy()->addDay()->toDateString()])
            ->where(fn ($q) => $q->whereNull('m.status')->orWhereNotIn('m.status', ['postponed', 'canceled', 'moved']))
            ->get(['m.event_id', 'h.name as home', 'a.name as away', 'm.match_start_date', 'm.match_start_time'])
            ->unique('event_id')
            ->map(fn ($m) => [
                'event_id' => (int) $m->event_id,
                'home' => $m->home,
                'away' => $m->away,
                'start' => Carbon::parse("{$m->match_start_date} {$m->match_start_time}", 'Europe/Paris')->timestamp,
            ])
            ->filter(fn ($m) => $m['start'] > $now->timestamp && $m['start'] < $now->timestamp + 24 * 3600)
            ->sortBy('start')->values();
    }

    /** Demande une lecture, sauf si les cotes ont moins de $maxAge secondes. */
    public function request(int $eventId, int $maxAge): array
    {
        $game = $this->upcoming()->firstWhere('event_id', $eventId);
        if (!$game) {
            return ['status' => 'closed', 'message' => 'Les cotes se lisent dans les 24 h avant le match, pas après son début.'];
        }
        if ($this->status($eventId)['status'] === 'pending') {
            return ['status' => 'pending'];
        }
        $last = DB::table('nba_prop_lines')->where('event_id', $eventId)->max('captured_at');
        if ($last && Carbon::parse($last, 'Europe/Paris')->gt(now()->subSeconds($maxAge))) {
            return ['status' => 'done'];
        }

        Cache::lock('nba-odds-requests', 10)->block(5, function () use ($game) {
            $path = public_path('nba-odds-requests.json');
            $list = is_file($path) ? json_decode(file_get_contents($path), true) ?: [] : [];
            $list = array_filter($list, fn ($r) => $r['event_id'] !== $game['event_id'] && $r['requested'] > time() - self::TIMEOUT);
            file_put_contents("{$path}.tmp", json_encode([...$list, $game + ['requested' => time()]]));
            rename("{$path}.tmp", $path);
        });
        $this->put($eventId, ['status' => 'pending', 'at' => time()]);

        return ['status' => 'pending'];
    }

    public function status(int $eventId): array
    {
        $state = Cache::get("nba-odds-{$eventId}") ?? ['status' => 'none'];
        if ($state['status'] === 'pending' && $state['at'] < time() - self::TIMEOUT) {
            return ['status' => 'failed', 'message' => 'Le Mac n\'a pas répondu. Vérifie qu\'il est allumé, avec Chrome ouvert.'];
        }

        return $state;
    }

    public function done(int $eventId): void
    {
        $this->put($eventId, ['status' => 'done']);
    }

    public function fail(int $eventId, string $message): void
    {
        $this->put($eventId, ['status' => 'failed', 'message' => $message]);
    }

    private function put(int $eventId, array $state): void
    {
        Cache::put("nba-odds-{$eventId}", $state, 600);
    }
}
