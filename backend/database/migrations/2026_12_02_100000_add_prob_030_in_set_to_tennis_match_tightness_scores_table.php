<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Les colonnes prob_lost_030_1_in_set/prob_lost_030_2_in_set,
 * prob_3p_*_in_set, prob_reach_4015_in_set et prob_reach_1540_in_set
 * ont été créées manuellement sur prod et local lors d'une session
 * précédente — elles existent déjà. Cette migration est un no-op qui
 * permet simplement de marquer le schéma comme à jour dans le registre
 * Laravel.
 */
class AddProb030InSetToTennisMatchTightnessScoresTable extends Migration
{
    public function up(): void {}
    public function down(): void {}
}
