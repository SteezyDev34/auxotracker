<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un joueur parti, sans club ou retraité garde sa fiche et sa photo, sans
 * équipe (team_id null). SQL direct : ->change() exigerait doctrine/dbal.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE players MODIFY team_id BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        // Échoue volontairement si des joueurs sont sans équipe : à rattacher avant.
        DB::statement('ALTER TABLE players MODIFY team_id BIGINT UNSIGNED NOT NULL');
    }
};
