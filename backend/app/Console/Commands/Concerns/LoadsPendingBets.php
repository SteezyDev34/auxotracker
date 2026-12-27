<?php

namespace App\Console\Commands\Concerns;

use App\Services\BetSettler;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

trait LoadsPendingBets
{
    /** Sélections des paris en attente des 30 derniers jours, avec les équipes. */
    protected function pendingEvents(): Collection
    {
        return DB::table('bets as b')
            ->join('bet_event as x', 'x.bet_id', '=', 'b.id')
            ->join('events as e', 'e.id', '=', 'x.event_id')
            ->leftJoin('teams as t1', 't1.id', '=', 'e.team1_id')
            ->leftJoin('teams as t2', 't2.id', '=', 'e.team2_id')
            ->where('b.result', 'pending')
            ->where('b.bet_date', '>=', now()->subDays(30))
            ->orderBy('b.id')
            ->get([
                'b.id as bet_id', 'b.bet_date', 'e.id', 'e.market', 'e.sofascore_event_id', 'e.match_start', 'e.result_note',
                DB::raw('COALESCE(e.sport_id, b.sport_id) as sport_id'),
                't1.sofascore_id as s1', 't2.sofascore_id as s2',
                DB::raw('COALESCE(t1.name, e.team1_name) as team1'), DB::raw('COALESCE(t2.name, e.team2_name) as team2'),
            ]);
    }

    protected function legs(object $e): ?array
    {
        return BetSettler::parse($e->market, (int) $e->sport_id, (string) $e->team1, (string) $e->team2);
    }

    /** Relie la sélection au match des deux équipes le plus proche de la date du pari. */
    protected function linkToMatch(object $e): bool
    {
        if ($e->sofascore_event_id && $e->match_start) return true;
        if (!$e->s1 || !$e->s2) return false;
        $betDate = Carbon::parse($e->bet_date);
        $matches = DB::table('matches')
            ->whereIn('team_1_sofascore_id', [$e->s1, $e->s2])
            ->whereIn('team_2_sofascore_id', [$e->s1, $e->s2])
            ->whereNotNull('event_id')
            ->whereBetween('match_start_date', [$betDate->copy()->subDay()->toDateString(), $betDate->copy()->addDays(7)->toDateString()])
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['moved', 'postponed']))
            ->get()
            ->map(fn ($m) => [(int) $m->event_id, Carbon::parse(substr($m->match_start_date, 0, 10) . ' ' . $m->match_start_time)]);
        return $this->saveNearest($e, $matches->all());
    }

    /** @param array<array{0:int,1:Carbon}> $candidates */
    protected function saveNearest(object $e, array $candidates): bool
    {
        $betDate = Carbon::parse($e->bet_date);
        // Pari en direct possible : match commencé jusqu'à 4 h avant le pari.
        $candidates = array_filter($candidates, fn ($c) => $c[1]->gte($betDate->copy()->subHours(4)) && $c[1]->lte($betDate->copy()->addDays(7)));
        if (!$candidates) return false;
        usort($candidates, fn ($a, $b) => $a[1] <=> $b[1]);
        [$e->sofascore_event_id, $start] = $candidates[0];
        $e->match_start = $start->toDateTimeString();
        DB::table('events')->where('id', $e->id)->update(['sofascore_event_id' => $e->sofascore_event_id, 'match_start' => $e->match_start]);
        return true;
    }
}
