<?php

namespace App\Services;

/**
 * Décide du résultat d'un pari à partir de son intitulé et des données Sofascore
 * du match terminé. Règles fixes uniquement : dès qu'un cas n'est pas certain, le
 * résultat est null et le pari reste en attente.
 *
 * Données attendues : ['event' => ..., 'lineups' => ..., 'incidents' => ...]
 * (réponses brutes de /event/{id}, /event/{id}/lineups, /event/{id}/incidents).
 */
class BetSettler
{
    public const FOOTBALL = 3, BASKETBALL = 4, RUGBY = 5, HANDBALL = 8, HOCKEY = 9, BASEBALL = 10, VOLLEYBALL = 13, FUTSAL = 17, TENNIS = 2;

    /** Minutes entre le coup d'envoi et le premier contrôle : durée moyenne d'un match. */
    public const DURATIONS = [
        self::FOOTBALL => 115,   // 90 + 15 de mi-temps + 10 de temps additionnel
        self::BASKETBALL => 135,
        self::RUGBY => 110,
        self::HANDBALL => 90,
        self::HOCKEY => 150,
        self::BASEBALL => 180,
        self::VOLLEYBALL => 100,
        self::FUTSAL => 90,
        self::TENNIS => 90,
    ];

    /** Statistiques jouables par sport : mot de l'intitulé => champs Sofascore à additionner. */
    private const STATS = [
        self::BASKETBALL => [
            'tirs a trois points reussis' => ['threePointsMade'],
            'passes decisives' => ['assists'],
            'fautes personnelles' => ['personalFouls'],
            'interceptions' => ['steals'],
            'rebonds' => ['rebounds'],
            'contres' => ['blocks'],
            'points' => ['points'],
        ],
        self::HOCKEY => [
            'passes decisives' => ['assists'],
            'points' => ['goals', 'assists'],
            'buts' => ['goals'],
            'tirs' => ['shots'],
        ],
        self::FOOTBALL => [
            'passes decisives' => ['goalAssist'],
            'buts' => ['goals'],
        ],
    ];

    private const PERIODS = [
        '/\b(?:1ere|premiere) (?:mi[- ]temps|periode)\b/' => 'half1',
        '/\b(?:2eme|2e|deuxieme|seconde) (?:mi[- ]temps|periode)\b/' => 'half2',
        '/\b(?:1er|premier) (?:quart[- ]temps|tiers[- ]temps|tiers|set)\b/' => 'period1',
        '/\b(?:2eme|2e|deuxieme) (?:quart[- ]temps|tiers[- ]temps|tiers|set)\b/' => 'period2',
        '/\b(?:3eme|3e|troisieme) (?:quart[- ]temps|tiers[- ]temps|tiers|set)\b/' => 'period3',
        '/\b(?:4eme|4e|quatrieme) (?:quart[- ]temps|set)\b/' => 'period4',
    ];

    public static function normalize(?string $text): string
    {
        $text = \Illuminate\Support\Str::ascii(mb_strtolower((string) $text));
        $text = str_replace(['–', '’'], ['-', "'"], $text);
        $text = preg_replace('/(\d),(\d)/', '$1.$2', $text);
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Intitulé → liste de paris simples, ou null si un seul morceau est illisible.
     * $team1 / $team2 : noms des équipes dans l'ordre du ticket.
     */
    public static function parse(?string $market, int $sportId, string $team1, string $team2): ?array
    {
        $text = self::normalize($market);
        // "Équipe A - Équipe B | sélection" (équipes non reconnues à l'enregistrement)
        if (($pos = strrpos($text, ' | ')) !== false) $text = substr($text, $pos + 3);
        if ($text === '' || str_starts_with($text, 'bot ')) return null;

        // " + " sépare les sélections d'un combiné, mais aussi les statistiques
        // additionnées d'un même joueur ("points + rebonds").
        $words = array_keys(self::STATS[$sportId] ?? []);
        $parts = [];
        foreach (explode(' + ', $text) as $piece) {
            if ($parts && in_array(trim($piece), $words, true)) $parts[count($parts) - 1] .= ' ' . trim($piece);
            else $parts[] = trim($piece);
        }

        $legs = [];
        foreach ($parts as $part) {
            $leg = self::parseLeg($part, $sportId, self::normalize($team1), self::normalize($team2));
            if (!$leg) return null;
            $legs[] = $leg;
        }
        return $legs;
    }

    private static function parseLeg(string $t, int $sportId, string $team1, string $team2): ?array
    {
        $period = null;
        foreach (self::PERIODS as $regex => $name) {
            if (preg_match($regex, $t)) {
                $period = $name;
                $t = trim(preg_replace($regex, '', $t), ' -()');
                break;
            }
        }
        $base = ['period' => $period];
        $side = fn (string $n) => $n !== '' ? ($n === $team1 ? 1 : ($n === $team2 ? 2 : null)) : null;
        $num = '(\d+(?:\.\d+)?)';

        // 1X2, double chance
        if (preg_match('/^(?:v|w)?([12])$/', $t, $m)) return $base + ['type' => 'winner', 'side' => (int) $m[1]];
        if (in_array($t, ['x', 'n', 'nul', 'match nul'], true)) return $base + ['type' => 'double', 'win' => ['x']];
        if (in_array($t, ['1x', 'x1', '1n'], true)) return $base + ['type' => 'double', 'win' => ['1', 'x']];
        if (in_array($t, ['x2', '2x', 'n2'], true)) return $base + ['type' => 'double', 'win' => ['x', '2']];
        if (in_array($t, ['12', '1 2', '1/2'], true)) return $base + ['type' => 'double', 'win' => ['1', '2']];
        $clean = trim(preg_replace('/^(?:victoire(?: de)?|vainqueur(?: du match)?\s*[-:]?)\s*|\s*(?:gagne|vainqueur|victoire)$/', '', $t));
        if ($s = $side($clean)) return $base + ['type' => 'winner', 'side' => $s];

        // Les deux équipes marquent
        if (preg_match('/^les deux equipes (?:marquent|vont marquer)(?: - (oui|non))?$/', $t, $m)) {
            return $base + ['type' => 'btts', 'yes' => ($m[1] ?? 'oui') === 'oui'];
        }

        // Handicap : "1 handicap (+1.5) sets", "handicap 2 (-3.5)", "équipe handicap (-1)"
        if (preg_match('/^(?:(.+?) handicap|handicap ([12])) \(([+-]?\d+(?:\.\d+)?)\)( sets| jeux)?$/', $t, $m)) {
            $s = $m[2] !== '' ? (int) $m[2] : (in_array($m[1], ['1', '2'], true) ? (int) $m[1] : $side($m[1]));
            if (!$s) return null;
            $unit = trim($m[4] ?? '');
            if ($sportId === self::TENNIS && $unit === '') return null; // sets ou jeux ?
            return $base + ['type' => 'handicap', 'side' => $s, 'line' => (float) $m[3], 'unit' => $unit];
        }

        // Totaux d'équipe : "total individuel 1 plus de 2.5"
        if (preg_match("/^total individuel ([12])(?: -)? (plus|moins) de $num(?: buts| points| jeux)?$/", $t, $m)) {
            return $base + ['type' => 'total', 'side' => (int) $m[1], 'over' => $m[2] === 'plus', 'line' => (float) $m[3], 'unit' => $sportId === self::TENNIS ? 'jeux' : ''];
        }
        // Total du match
        if (preg_match("/^(?:total(?: -)? )?(plus|moins) de $num( buts| points| jeux| sets)?$/", $t, $m)) {
            $unit = trim($m[3] ?? '');
            if ($sportId === self::TENNIS && $unit === '') return null;
            return $base + ['type' => 'total', 'side' => 0, 'over' => $m[1] === 'plus', 'line' => (float) $m[2], 'unit' => $unit];
        }

        // Buteur
        if (preg_match("/^(.+) - buteur(?: a tout moment)?$/", $t, $m)) {
            if ($period || !in_array($sportId, [self::FOOTBALL, self::HOCKEY], true)) return null;
            return $base + ['type' => 'player', 'player' => $m[1], 'fields' => ['goals'], 'over' => true, 'line' => 0.5, 'scorer' => true];
        }

        // "Nom - plus de 7.5 rebonds" : équipe ou joueur
        if (preg_match("/^(.+) - (plus|moins) de $num(?: (.+))?$/", $t, $m)) {
            $what = $m[4] ?? '';
            if ($s = $side($m[1])) {
                if (!in_array($what, ['', 'buts', 'points'], true)) return null;
                return $base + ['type' => 'total', 'side' => $s, 'over' => $m[2] === 'plus', 'line' => (float) $m[3], 'unit' => ''];
            }
            if ($period || $what === '') return null; // statistique inconnue
            $fields = [];
            $rest = $what;
            foreach (self::STATS[$sportId] ?? [] as $word => $f) {
                if (preg_match('/\b' . preg_quote($word, '/') . '\b/', $rest)) {
                    $rest = trim(preg_replace('/\b' . preg_quote($word, '/') . '\b/', '', $rest, 1));
                    $fields = array_merge($fields, $f);
                }
            }
            if (!$fields || trim($rest, ' +') !== '') return null;
            return $base + ['type' => 'player', 'player' => $m[1], 'fields' => $fields, 'over' => $m[2] === 'plus', 'line' => (float) $m[3]];
        }
        return null;
    }

    /**
     * @param bool $swapped l'équipe 1 du ticket joue à l'extérieur chez Sofascore
     * @return array{0: ?string, 1: string} [win|lost|void|null, explication]
     */
    public static function settle(array $legs, int $sportId, array $data, bool $swapped): array
    {
        $status = $data['event']['status']['type'] ?? '';
        if ($status === 'canceled') return ['void', 'match annulé'];
        if ($status !== 'finished') return [null, "match non terminé ($status)"];

        $results = $notes = [];
        foreach ($legs as $leg) {
            [$r, $n] = self::settleLeg($leg, $sportId, $data, $swapped);
            $results[] = $r;
            $notes[] = $n;
        }
        $note = implode(' ; ', $notes);
        if (in_array('lost', $results, true)) return ['lost', $note];
        if (in_array(null, $results, true)) return [null, $note];
        if (count(array_unique($results)) === 1) return [$results[0], $note];
        // Gagné + remboursé : la cote du combiné change, à régler à la main.
        return [null, "$note (combiné en partie remboursé : cote à recalculer)"];
    }

    private static function settleLeg(array $leg, int $sportId, array $data, bool $swapped): array
    {
        if ($leg['type'] === 'player') return self::settlePlayer($leg, $data);

        $event = $data['event'];
        $score = self::score($event, $sportId, $leg['period'], $leg['unit'] ?? '');
        if (!$score) return [null, 'score de la période indisponible'];
        [$one, $two] = $swapped ? array_reverse($score) : $score;
        $txt = "$one-$two";
        $code = $event['status']['code'] ?? null;
        $overtime = isset($event['homeScore']['overtime']) || isset($event['homeScore']['penalties']) || in_array($code, [110, 120], true);
        // Hors foot, on ne sait pas si le 1X2 du ticket compte les prolongations.
        $unsure = $overtime && !$leg['period'] && !in_array($sportId, [self::FOOTBALL, self::TENNIS], true);

        switch ($leg['type']) {
            case 'winner':
                if ($unsure && $sportId !== self::BASKETBALL) return [null, "$txt après prolongation"];
                if ($one === $two) return [$leg['period'] && $sportId !== self::FOOTBALL ? null : 'lost', $txt];
                return [($one > $two ? 1 : 2) === $leg['side'] ? 'win' : 'lost', $txt];
            case 'double':
                if ($unsure) return [null, "$txt après prolongation"];
                return [in_array($one === $two ? 'x' : ($one > $two ? '1' : '2'), $leg['win'], true) ? 'win' : 'lost', $txt];
            case 'btts':
                return [($one > 0 && $two > 0) === $leg['yes'] ? 'win' : 'lost', $txt];
            case 'handicap':
                if ($unsure && $sportId !== self::BASKETBALL) return [null, "$txt après prolongation"];
                if (!self::simpleLine($leg['line'])) return [null, 'handicap asiatique en quart'];
                $diff = ($leg['side'] === 1 ? $one - $two : $two - $one) + $leg['line'];
                return [abs($diff) < 0.001 ? 'void' : ($diff > 0 ? 'win' : 'lost'), $txt];
            case 'total':
                if ($unsure && $sportId !== self::BASKETBALL) return [null, "$txt après prolongation"];
                $value = [$one + $two, $one, $two][$leg['side']];
                return [self::compare($value, $leg), "total $value"];
        }
        return [null, 'type inconnu'];
    }

    private static function settlePlayer(array $leg, array $data): array
    {
        $players = array_merge($data['lineups']['home']['players'] ?? [], $data['lineups']['away']['players'] ?? []);
        if (!$players) return [null, 'stats des joueurs indisponibles'];
        $found = array_values(array_filter($players, fn ($p) => self::samePlayer($leg['player'], $p['player']['name'] ?? '')));
        if (count($found) !== 1) return [null, $found ? 'plusieurs joueurs possibles' : 'joueur introuvable dans la feuille de match'];

        $stats = $found[0]['statistics'] ?? [];
        $name = $found[0]['player']['name'];
        $played = $stats['secondsPlayed'] ?? $stats['minutesPlayed'] ?? null;
        if (!$stats || $played === 0) return [null, "$name n'a pas joué : remboursement à confirmer"];

        if (!empty($leg['scorer']) && isset($data['incidents']['incidents'])) {
            $goals = 0;
            foreach ($data['incidents']['incidents'] as $i) {
                if (($i['incidentType'] ?? '') === 'goal' && ($i['incidentClass'] ?? '') !== 'ownGoal'
                    && ($i['player']['id'] ?? 0) === $found[0]['player']['id']) $goals++;
            }
            return [$goals > 0 ? 'win' : 'lost', "$name : $goals but(s)"];
        }

        $value = 0;
        foreach ($leg['fields'] as $f) {
            // Un champ absent peut vouloir dire 0 ou « non suivi » : dans le doute, rien.
            if (!isset($stats[$f])) return [null, "$name : statistique $f absente"];
            $value += $stats[$f];
        }
        return [self::compare($value, $leg), "$name : $value"];
    }

    private static function compare(float $value, array $leg): ?string
    {
        if (!self::simpleLine($leg['line'])) return null;
        if (abs($value - $leg['line']) < 0.001) return 'void';
        return ($value > $leg['line']) === $leg['over'] ? 'win' : 'lost';
    }

    private static function simpleLine(float $line): bool
    {
        return abs($line * 2 - round($line * 2)) < 0.001;
    }

    /** Score [domicile, extérieur], ou null si Sofascore ne le donne pas. */
    private static function score(array $event, int $sportId, ?string $period, string $unit): ?array
    {
        $sum = function (array $keys) use ($event) {
            $out = [];
            foreach (['homeScore', 'awayScore'] as $side) {
                $v = 0;
                foreach ($keys as $k) {
                    if (!isset($event[$side][$k])) return null;
                    $v += $event[$side][$k];
                }
                $out[] = $v;
            }
            return $out;
        };
        if ($period) {
            $keys = [$period];
            if ($period === 'half1') $keys = $sportId === self::BASKETBALL ? ['period1', 'period2'] : ['period1'];
            if ($period === 'half2') $keys = $sportId === self::BASKETBALL ? ['period3', 'period4'] : ['period2'];
            return $sum($keys);
        }
        if ($sportId === self::TENNIS && $unit === 'jeux') {
            $keys = array_values(array_filter(['period1', 'period2', 'period3', 'period4', 'period5'], fn ($k) => isset($event['homeScore'][$k])));
            return $keys ? $sum($keys) : null;
        }
        // Foot : 90 minutes, sans prolongation ni tirs au but.
        if (in_array($sportId, [self::FOOTBALL, self::FUTSAL], true)) return $sum(['normaltime']) ?? $sum(['period1', 'period2']);
        return $sum(['current']);
    }

    private static function samePlayer(string $wanted, string $name): bool
    {
        $words = function (string $n) {
            $n = preg_replace("/[^a-z0-9 ]/", '', str_replace('-', ' ', self::normalize($n)));
            return array_values(array_diff(explode(' ', $n), ['jr', 'sr', 'ii', 'iii', 'iv', '']));
        };
        $a = $words($wanted);
        $b = $words($name);
        if (!$a || !$b) return false;
        return !array_diff($a, $b) || !array_diff($b, $a);
    }
}
