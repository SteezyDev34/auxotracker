<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Date de départ du rattrapage par paliers ; null = tipster non concerné.
        Schema::table('tipsters', function (Blueprint $table) {
            $table->date('recovery_since')->nullable();
        });

        // Une ligne par jour de paris, recalculée depuis bets (cf. LossRecoveryService).
        Schema::create('rattrapages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bankroll_id')->constrained('users_bankrolls')->cascadeOnDelete();
            $table->foreignId('tipster_id')->constrained('tipsters')->cascadeOnDelete();
            $table->date('day');
            $table->decimal('percentage', 4, 2);                 // objectif par pari ce jour-là
            $table->decimal('daily_goal', 10, 2);                // 1 % de la bankroll, gardé hors rattrapage
            $table->decimal('net_profit', 10, 2);                // bilan des paris terminés
            $table->unsignedInteger('pending_bets')->default(0);
            $table->decimal('loss_before', 10, 2);               // perte à rattraper en début de journée
            $table->decimal('recovered', 10, 2);                 // quantité rattrapée ce jour
            $table->decimal('loss_remaining', 10, 2);
            $table->timestamps();
            $table->unique(['bankroll_id', 'tipster_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rattrapages');
        Schema::table('tipsters', function (Blueprint $table) {
            $table->dropColumn('recovery_since');
        });
    }
};
