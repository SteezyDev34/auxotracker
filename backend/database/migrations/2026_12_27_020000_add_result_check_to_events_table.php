<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contrôle automatique des résultats : match_start pour savoir quand contrôler,
     * result_note pour l'explication ("Ryan Kalkbrenner : 9") ou la raison du blocage.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dateTime('match_start')->nullable()->after('sofascore_event_id');
            $table->string('result_note', 500)->nullable()->after('match_start');
            $table->dateTime('result_checked_at')->nullable()->after('result_note');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['match_start', 'result_note', 'result_checked_at']);
        });
    }
};
