<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statut Sofascore du match (notstarted, finished, postponed, canceled...),
 * plus "moved" : match retiré du programme de ce jour, nouvelle date pas encore lue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->string('status', 20)->nullable()->after('match_start_time');
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
