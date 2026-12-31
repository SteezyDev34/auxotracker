<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dernière ligne Stake relevée avant chaque match, avec la chance estimée
        // et la sélection figées à ce moment : c'est ce qui sera jugé au résultat.
        Schema::create('nba_prop_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('player_sofascore_id');
            $table->string('player_name');
            $table->string('stat', 12);
            $table->decimal('line', 5, 1);
            $table->decimal('odds_over', 6, 2)->nullable();
            $table->decimal('odds_under', 6, 2)->nullable();
            $table->decimal('prob_over', 5, 4)->nullable();
            $table->string('pick', 5)->nullable();
            $table->dateTime('captured_at');
            $table->timestamps();

            $table->unique(['event_id', 'player_sofascore_id', 'stat']);
            $table->index('pick');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nba_prop_lines');
    }
};
