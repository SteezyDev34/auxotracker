<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Services\TeamLogoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Remplace les logos/photos d'équipes et de joueurs qui ne sont que le PNG
 * transparent 1x1 (68 octets) renvoyé parfois par api.sofascore.com, en
 * re-téléchargeant la vraie image depuis le CDN img.sofascore.com.
 */
class RepairPlaceholderTeamLogos extends Command
{
    protected $signature = 'teams:repair-placeholder-logos
                            {--dry-run : Liste les placeholders sans rien télécharger}
                            {--limit=0 : Nombre maximum de logos à traiter (0 = tous)}
                            {--sleep=300 : Pause entre deux téléchargements, en millisecondes}';

    protected $description = 'Re-télécharge depuis img.sofascore.com les logos team_logos qui ne sont que des PNG 1x1 vides';

    public function handle(TeamLogoService $service): int
    {
        $disk = Storage::disk('public');
        $placeholders = [];
        foreach ($disk->files('team_logos') as $file) {
            if (!TeamLogoService::isRealImageFile($disk->path($file))) {
                $placeholders[] = (int) pathinfo($file, PATHINFO_FILENAME);
            }
        }

        $limit = (int) $this->option('limit');
        if ($limit > 0) {
            $placeholders = array_slice($placeholders, 0, $limit);
        }

        $this->info(count($placeholders) . ' logo(s) placeholder trouvé(s).');
        if ($this->option('dry-run') || !$placeholders) {
            return self::SUCCESS;
        }

        $teams = Team::whereIn('id', $placeholders)->whereNotNull('sofascore_id')->get(['id', 'name', 'sofascore_id']);
        $stats = ['repaired' => 0, 'unavailable' => 0, 'no_team' => count($placeholders) - $teams->count()];
        $sleepUs = max(0, (int) $this->option('sleep')) * 1000;

        $bar = $this->output->createProgressBar($teams->count());
        foreach ($teams as $team) {
            $content = $service->fetchFromCdn((int) $team->sofascore_id);
            if ($content !== null) {
                $disk->put("team_logos/{$team->id}.png", $content);
                $stats['repaired']++;
            } else {
                $stats['unavailable']++;
            }
            $bar->advance();
            usleep($sleepUs);
        }
        $bar->finish();
        $this->newLine();

        $this->table(['Réparés', 'Toujours sans image', 'Sans équipe/sofascore_id'], [[
            $stats['repaired'], $stats['unavailable'], $stats['no_team'],
        ]]);

        return self::SUCCESS;
    }
}
