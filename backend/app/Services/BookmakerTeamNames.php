<?php

namespace App\Services;

use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enregistre en surnom le nom qu'un bookmaker donne à une équipe ("Borak Cacak"
 * pour "KK Borac Mozzart"). L'équipe est retrouvée par son match (même sport, même
 * heure de début, les deux équipes reconnues), jamais par son seul nom : la base
 * contient des dizaines de "Borac". Au moindre doute, rien n'est écrit.
 */
class BookmakerTeamNames
{
    private const MARGE_MINUTES = 30;
    private const MOTS_VIDES = ['kk', 'bc', 'cb', 'fc', 'fk', 'sc', 'ac', 'as', 'cd', 'cf', 'bk', 'sk', 'the', 'club', 'de', 'la', 'le', 'el'];

    /** @param array{0:string[],1:string[]} $noms noms connus (ticket, bookmaker) de chaque équipe */
    public function enregistrer(int $sportId, int $kickoff, array $noms): array
    {
        $debut = Carbon::createFromTimestamp($kickoff, config('app.timezone'));
        $bornes = [$debut->copy()->subMinutes(self::MARGE_MINUTES), $debut->copy()->addMinutes(self::MARGE_MINUTES)];

        $matchs = DB::table('matches as m')
            ->join('teams as a', 'a.sofascore_id', '=', 'm.team_1_sofascore_id')
            ->join('teams as b', 'b.sofascore_id', '=', 'm.team_2_sofascore_id')
            ->where('m.sport_id', $sportId)
            ->whereIn('m.match_start_date', array_unique([$bornes[0]->toDateString(), $bornes[1]->toDateString()]))
            ->whereRaw('TIMESTAMP(m.match_start_date, m.match_start_time) BETWEEN ? AND ?',
                [$bornes[0]->toDateTimeString(), $bornes[1]->toDateTimeString()])
            ->get(['a.id as id_a', 'a.name as nom_a', 'a.nickname as surnom_a', 'b.id as id_b', 'b.name as nom_b', 'b.nickname as surnom_b'])
            ->map(fn ($m) => [
                ['id' => $m->id_a, 'noms' => self::liste($m->nom_a, $m->surnom_a)],
                ['id' => $m->id_b, 'noms' => self::liste($m->nom_b, $m->surnom_b)],
            ])->all();

        $equipes = self::trouverMatch($matchs, $noms);
        if (!$equipes) {
            return [];
        }

        $ajouts = [];
        foreach ([0, 1] as $i) {
            foreach (self::nomsAAjouter($noms[$i], $equipes[$i]['noms'], $equipes[1 - $i]['noms']) as $nom) {
                Team::findOrFail($equipes[$i]['id'])->addNickname($nom);
                $ajouts[] = ['team_id' => $equipes[$i]['id'], 'name' => $equipes[$i]['noms'][0], 'nickname' => $nom];
            }
        }

        return $ajouts;
    }

    /** Les deux équipes, dans l'ordre de $noms, ou null si aucun match ou plusieurs possibles. */
    public static function trouverMatch(array $matchs, array $noms): ?array
    {
        $trouves = [];
        foreach ($matchs as [$a, $b]) {
            foreach ([[$a, $b], [$b, $a]] as $paire) {
                if (self::proche($noms[0], $paire[0]['noms']) >= 1 && self::proche($noms[1], $paire[1]['noms']) >= 1) {
                    $trouves[$paire[0]['id'] . '-' . $paire[1]['id']] = $paire;
                }
            }
        }

        return count($trouves) === 1 ? reset($trouves) : null;
    }

    /** Noms absents de la base qui ressemblent plus à cette équipe qu'à son adversaire. */
    public static function nomsAAjouter(array $noms, array $connus, array $adverses): array
    {
        $ajouts = [];
        foreach (array_unique(array_filter(array_map('trim', $noms))) as $nom) {
            // Le champ nickname est une liste séparée par des virgules.
            if (str_contains($nom, ',') || mb_strlen($nom) < 3 || mb_strlen($nom) > 100) {
                continue;
            }
            $cherche = Str::lower(Str::ascii($nom));
            $dejaConnu = array_filter($connus, fn ($c) => str_contains(Str::lower(Str::ascii($c)), $cherche));
            if (!$dejaConnu && self::proche([$nom], $connus) > self::proche([$nom], $adverses)) {
                $ajouts[] = $nom;
            }
        }

        return $ajouts;
    }

    /** Part des mots du nom le plus court retrouvés dans l'autre (1 = tous), meilleure paire. */
    private static function proche(array $noms, array $connus): float
    {
        $max = 0.0;
        foreach ($noms as $n) {
            foreach ($connus as $c) {
                [$court, $long] = [self::mots($n), self::mots($c)];
                if (count($court) > count($long)) {
                    [$court, $long] = [$long, $court];
                }
                if (!$court) {
                    continue;
                }
                $ok = array_filter($court, function ($m) use ($long) {
                    foreach ($long as $l) {
                        similar_text($m, $l, $pct);
                        if ($m === $l || (strlen($m) > 4 && $pct >= 80)) {
                            return true;
                        }
                    }
                    return false;
                });
                $max = max($max, count($ok) / count($court));
            }
        }

        return $max;
    }

    private static function mots(string $nom): array
    {
        $mots = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($nom)), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($mots, fn ($m) => strlen($m) > 1 && !in_array($m, self::MOTS_VIDES, true))));
    }

    private static function liste(string $nom, ?string $surnoms): array
    {
        return array_values(array_filter(array_merge([$nom], array_map('trim', explode(',', (string) $surnoms)))));
    }
}
