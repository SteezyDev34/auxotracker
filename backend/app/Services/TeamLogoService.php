<?php

namespace App\Services;

use App\Models\Team;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class TeamLogoService
{
    /**
     * Sous ce seuil, le fichier est le PNG transparent 1x1 (68 octets) que
     * api.sofascore.com renvoie parfois à la place de la vraie photo. Il était
     * conservé comme un vrai logo et jamais retenté. La vraie image reste
     * disponible sur le CDN img.sofascore.com.
     */
    public const MIN_REAL_IMAGE_BYTES = 200;

    public static function isRealImageFile(string $absolutePath): bool
    {
        return is_file($absolutePath) && filesize($absolutePath) >= self::MIN_REAL_IMAGE_BYTES;
    }

    public static function isRealImageContent(?string $content): bool
    {
        return $content !== null && strlen($content) >= self::MIN_REAL_IMAGE_BYTES;
    }

    /**
     * Télécharge l'image d'une équipe/joueur depuis le CDN img.sofascore.com.
     * Retourne les octets, ou null si l'image est absente ou un placeholder.
     */
    public function fetchFromCdn(int $sofascoreId): ?string
    {
        try {
            $response = Http::timeout(20)
                ->withHeaders($this->getDefaultHeaders())
                ->get("https://img.sofascore.com/api/v1/team/{$sofascoreId}/image");
            if ($response->successful() && self::isRealImageContent($response->body())) {
                return $response->body();
            }
        } catch (\Throwable $e) {
            Log::warning('Échec téléchargement logo CDN', ['sofascore_id' => $sofascoreId, 'error' => $e->getMessage()]);
        }
        return null;
    }

    /**
     * Répertoires de cache à inspecter pour les logos d'équipe (par sofascore_id).
     * Format attendu : {dir}/team_logos/{sofascoreId}.png (écrit par
     * fetch_team_logos() dans fetch_sofascore_cache.py — fetch navigateur,
     * l'endpoint image étant bloqué en HTTP direct depuis ce serveur).
     */
    private function getCacheCandidateDirs(): array
    {
        $base = storage_path('app/sofascore_cache');
        $dirs = [];
        $sports = ['football_schedule', 'basketball_schedule', 'baseball_schedule',
                   'futsal_schedule', 'handball_schedule', 'ice_hockey_schedule',
                   'rugby_schedule', 'volleyball_schedule'];
        foreach ($sports as $sport) {
            $sportDir = $base . '/' . $sport;
            if (!is_dir($sportDir)) {
                continue;
            }
            $dates = array_filter(scandir($sportDir), fn($d) => is_dir("$sportDir/$d") && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d));
            if ($dates) {
                rsort($dates);
                $dirs[] = "$sportDir/" . reset($dates);
            }
        }
        return $dirs;
    }

    private function findCachedTeamLogo(int $sofascoreId): ?string
    {
        foreach ($this->getCacheCandidateDirs() as $dir) {
            $path = $dir . '/team_logos/' . $sofascoreId . '.png';
            if (self::isRealImageFile($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * Vérifie et télécharge le logo d'une équipe si nécessaire
     *
     * @param Team $team
     * @return string|null Le chemin du logo ou null si échec
     */
    public function ensureTeamLogo(Team $team, bool $force = false): ?string
    {
        $logoPath = "team_logos/{$team->id}.png";

        if (self::isRealImageFile(Storage::disk('public')->path($logoPath)) && !$force) {
            // Mettre à jour le champ img si nécessaire
            if ($team->img !== $logoPath) {
                $team->update(['img' => $logoPath]);
            }
            return $logoPath;
        }

        // Chercher d'abord dans le cache local (fetch navigateur en amont) — évite
        // tout appel HTTP, requis sur prod o2switch (403 confirmé sur cet endpoint)
        if ($team->sofascore_id && $cached = $this->findCachedTeamLogo((int) $team->sofascore_id)) {
            Storage::disk('public')->makeDirectory('team_logos');
            Storage::disk('public')->put($logoPath, file_get_contents($cached));
            $team->update(['img' => $logoPath]);
            Log::info('Logo équipe copié depuis le cache', ['team_id' => $team->id, 'source' => $cached]);
            return $logoPath;
        }

        // Télécharger le logo depuis Sofascore si sofascore_id existe
        if ($team->sofascore_id) {
            return $this->downloadTeamLogo($team, $force);
        }

        return null;
    }

    /**
     * Télécharge le logo d'une équipe depuis l'API Sofascore
     *
     * @param Team $team
     * @return string|null Le chemin du logo ou null si échec
     */
    private function downloadTeamLogo(Team $team, bool $force = false): ?string
    {
        // Essayer plusieurs stratégies de téléchargement
        $strategies = [
            $this->getDefaultHeaders(),
            $this->getAlternativeHeaders(),
            $this->getMinimalHeaders()
        ];

        // Negative cache for team logo: avoid retrying for a period if previously 404/403
        $negDir = storage_path('app/sofascore_cache/logo_negative');
        $teamKey = $team->sofascore_id ?: $team->id;
        $negFile = $negDir . "/team_{$teamKey}.json";
        if (file_exists($negFile)) {
            $meta = json_decode(file_get_contents($negFile), true);
            $age = time() - ($meta['_cached_at'] ?? 0);
            if (($meta['_negative_cache'] ?? false) && $age < 86400 && !$force) {
                Log::info('Skip téléchargement logo équipe — negative cache présent', ['team' => $team->id, 'sofascore_id' => $team->sofascore_id, 'age' => $age]);
                return null;
            }
            @unlink($negFile);
        }

        foreach ($strategies as $index => $headers) {
            try {
                $logoUrl = "https://api.sofascore.com/api/v1/team/{$team->sofascore_id}/image";

                Log::info("Tentative de téléchargement du logo pour l'équipe {$team->name}", [
                    'strategy' => ($index + 1),
                    'sofascore_id' => $team->sofascore_id,
                    'url' => $logoUrl
                ]);

                $response = Http::timeout(30)
                    ->withHeaders($headers)
                    ->get($logoUrl);

                $body = $response->successful() ? $response->body() : null;
                if ($body !== null && !self::isRealImageContent($body)) {
                    // Placeholder 1x1 : retenter sur le CDN, sinon stratégie suivante
                    $body = $this->fetchFromCdn((int) $team->sofascore_id);
                    if ($body === null) {
                        continue;
                    }
                }

                if ($body !== null) {
                    $logoPath = "team_logos/{$team->id}.png";

                    // Créer le dossier s'il n'existe pas
                    Storage::disk('public')->makeDirectory('team_logos');

                    // Sauvegarder l'image
                    Storage::disk('public')->put($logoPath, $body);

                    // Mettre à jour le champ img de l'équipe
                    $team->update(['img' => $logoPath]);

                    Log::info("Logo téléchargé avec succès pour l'équipe {$team->name}", [
                        'path' => $logoPath,
                        'strategy' => ($index + 1),
                        'file_size' => strlen($body)
                    ]);

                    return $logoPath;
                }

                // Gestion spécifique des erreurs 403 et 404
                if (in_array($response->status(), [403, 404])) {
                    Log::info("Logo non disponible pour l'équipe {$team->name} (HTTP {$response->status()}) - Stratégie " . ($index + 1), [
                        'sofascore_id' => $team->sofascore_id,
                        'status' => $response->status(),
                        'headers_used' => array_keys($headers)
                    ]);

                    // créer un marqueur de cache négatif pour éviter de retenter trop vite
                    try {
                        if (!is_dir($negDir)) {
                            @mkdir($negDir, 0755, true);
                        }
                        $meta = [
                            '_negative_cache' => true,
                            '_cached_at' => time(),
                            'sofascore_id' => $team->sofascore_id,
                            'status' => $response->status()
                        ];
                        @file_put_contents($negFile, json_encode($meta));
                    } catch (\Throwable $e) {
                        Log::warning('Impossible d\'écrire le negative cache logo équipe', ['file' => $negFile, 'error' => $e->getMessage()]);
                    }

                    // Attendre avant la prochaine tentative pour éviter les blocages
                    if ($index < count($strategies) - 1) {
                        sleep(3); // Délai plus long pour éviter les erreurs 403
                    }
                    continue;
                }

                Log::warning("Échec du téléchargement du logo pour l'équipe {$team->name} - Stratégie " . ($index + 1), [
                    'sofascore_id' => $team->sofascore_id,
                    'status' => $response->status(),
                    'response_body' => substr($response->body(), 0, 200)
                ]);
            } catch (\Exception $e) {
                Log::error("Erreur lors du téléchargement du logo pour l'équipe {$team->name} - Stratégie " . ($index + 1), [
                    'error' => $e->getMessage(),
                    'sofascore_id' => $team->sofascore_id,
                    'exception_type' => get_class($e)
                ]);
            }
        }

        // Toutes les stratégies ont échoué
        Log::error("Toutes les stratégies de téléchargement ont échoué pour l'équipe {$team->name}", [
            'sofascore_id' => $team->sofascore_id,
            'strategies_tried' => count($strategies)
        ]);

        return null;
    }

    /**
     * Obtient les en-têtes par défaut pour les requêtes HTTP
     * Simule un navigateur Chrome sur macOS pour contourner la détection de bot
     */
    private function getDefaultHeaders(): array
    {
        return [
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'Accept-Language' => 'en-US,en;q=0.9,fr;q=0.8',
            'Accept-Encoding' => 'gzip, deflate, br',
            'DNT' => '1',
            'Connection' => 'keep-alive',
            'Upgrade-Insecure-Requests' => '1',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => 'none',
            'Sec-Fetch-User' => '?1',
            'Cache-Control' => 'max-age=0',
            'Referer' => 'https://www.sofascore.com/'
        ];
    }

    /**
     * Retourne des en-têtes alternatifs pour contourner les blocages
     *
     * @return array
     */
    private function getAlternativeHeaders(): array
    {
        return [
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'Accept' => '*/*',
            'Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.8',
            'Cache-Control' => 'no-cache',
            'Pragma' => 'no-cache'
        ];
    }

    /**
     * Retourne des en-têtes minimaux
     *
     * @return array
     */
    private function getMinimalHeaders(): array
    {
        return [
            'User-Agent' => 'curl/7.68.0',
            'Accept' => '*/*'
        ];
    }

    /**
     * Process all missing logos for all teams
     *
     * @return array Processing statistics
     *
     * To run this method, use the following command in Artisan Tinker:
     * app(App\Services\TeamLogoService::class)->processAllMissingLogos();
     */
    public function processAllMissingLogos(): array
    {
        $teams = Team::whereNotNull('sofascore_id')
            ->where(function ($query) {
                $query->whereNull('img')
                    ->orWhere('img', '');
            })
            ->get();

        $stats = [
            'total' => $teams->count(),
            'success' => 0,
            'failed' => 0,
            'skipped' => 0
        ];

        foreach ($teams as $team) {
            $result = $this->ensureTeamLogo($team);

            if ($result) {
                $stats['success']++;
            } else {
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * Vérifie si un logo existe déjà sur le disque public et met à jour le champ `img`.
     * Ne tente aucun téléchargement.
     *
     * @param Team $team
     * @return string|null Chemin du logo si présent, sinon null
     */
    public function setImgFromStorage(Team $team): ?string
    {
        $logoPath = "team_logos/{$team->id}.png";

        try {
            if (Storage::disk('public')->exists($logoPath)) {
                Log::info('Logo trouvé sur le disque pour l\'équipe', ['team_id' => $team->id, 'path' => $logoPath]);

                if ($team->img !== $logoPath) {
                    $team->update(['img' => $logoPath]);
                    Log::info('Champ img mis à jour depuis le stockage', ['team_id' => $team->id, 'img' => $logoPath]);
                } else {
                    Log::debug('Champ img déjà correct', ['team_id' => $team->id, 'img' => $team->img]);
                }

                return $logoPath;
            }

            // Aucun fichier trouvé : s'assurer que le champ img est null
            Log::info('Aucun logo trouvé sur le disque pour l\'équipe', ['team_id' => $team->id, 'expected_path' => $logoPath]);

            if ($team->img !== null) {
                $team->update(['img' => null]);
                Log::info('Champ img réinitialisé à null', ['team_id' => $team->id]);
            }

            return null;
        } catch (\Exception $e) {
            Log::error('Erreur lors de la vérification du logo sur disque', ['team_id' => $team->id, 'error' => $e->getMessage()]);
            return null;
        }
    }
}
