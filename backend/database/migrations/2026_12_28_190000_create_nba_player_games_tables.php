<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Une ligne par joueur et par match NBA joué (feuille de match Sofascore).
        Schema::create('nba_player_games', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id');
            $table->dateTime('played_at');
            $table->unsignedBigInteger('player_sofascore_id');
            $table->string('player_name');
            $table->string('position', 4)->nullable();        // G, F ou C
            $table->string('primary_position', 4)->nullable(); // PG, SG, SF, PF, C
            $table->unsignedBigInteger('team_sofascore_id');
            $table->unsignedBigInteger('opponent_sofascore_id');
            $table->boolean('is_home');
            $table->boolean('is_starter');
            $table->unsignedSmallInteger('seconds');
            foreach (['points', 'rebounds', 'offensive_rebounds', 'assists', 'threes_made', 'fg_made', 'fg_attempted',
                'ft_made', 'ft_attempted', 'steals', 'blocks', 'turnovers'] as $stat) {
                $table->unsignedSmallInteger($stat)->default(0);
            }
            $table->timestamps();
            $table->unique(['event_id', 'player_sofascore_id']);
            $table->index(['player_sofascore_id', 'played_at']);
            $table->index(['opponent_sofascore_id', 'played_at']);
            $table->index(['team_sofascore_id', 'played_at']);
        });

        // Joueurs absents ou incertains annoncés avant chaque match à venir.
        Schema::create('nba_absences', function (Blueprint $table) {
            $table->unsignedBigInteger('event_id')->primary();
            $table->json('players');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nba_absences');
        Schema::dropIfExists('nba_player_games');
    }
};
