<?php

namespace App\Services;

use App\Models\Player;
use Illuminate\Support\Collection;

/**
 * Joueurs concernés par un pari (props simples ou combinés), pour afficher leur photo.
 * Cherchés à chaque lecture : une photo importée plus tard apparaît toute seule.
 */
class BetPlayers
{
    /** Noms de joueurs dans "A - Plus de 5.5 points + B - Buteur". */
    public static function names(?string $market): array
    {
        preg_match_all('/(?:^| \+ | \| )([^|+\n]+?) - (?=(?:plus|moins) de \d|buteur|oui\b)/iu', (string) $market, $m);
        return array_values(array_unique(array_map('trim', $m[1])));
    }

    /** Ajoute `players` [{name, img}] à chaque événement hors tennis. */
    public static function attach(Collection $events): void
    {
        $wanted = [];
        foreach ($events as $event) {
            if ((int) $event->sport_id === BetSettler::TENNIS) continue;
            $teams = [BetSettler::normalize($event->team1->name ?? $event->team1_name), BetSettler::normalize($event->team2->name ?? $event->team2_name)];
            $names = array_filter(self::names($event->market), fn ($n) => !in_array(BetSettler::normalize($n), $teams, true)
                && !preg_match('/^(total|les deux)\b/iu', $n));
            if ($names) $wanted[] = [$event, $names];
        }
        if (!$wanted) return;

        $all = array_values(array_unique(array_merge(...array_column($wanted, 1))));
        $players = Player::whereIn('name', $all)->get(['id', 'name', 'img', 'team_id'])
            ->groupBy(fn ($p) => BetSettler::normalize($p->name));
        foreach ($wanted as [$event, $names]) {
            $event->setAttribute('players', array_values(array_map(function ($name) use ($event, $players) {
                // Homonymes : celui de l'une des deux équipes d'abord, puis celui qui a une photo.
                $player = ($players[BetSettler::normalize($name)] ?? collect())
                    ->sortByDesc(fn ($p) => (in_array($p->team_id, array_filter([$event->team1_id, $event->team2_id])) ? 2 : 0) + ($p->img ? 1 : 0))
                    ->first();
                return ['name' => $name, 'img' => $player?->img];
            }, $names)));
        }
    }
}
