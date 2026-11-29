<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The user's total gold (every character plus the warband bank), one row per UTC day per game,
     * from the addon. `at` is when the addon took it: a later sample of the same day replaces it.
     */
    public function up(): void
    {
        Schema::create('gold_days', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('game', 16);
            $table->date('day');
            $table->unsignedBigInteger('copper');
            $table->dateTime('at');

            $table->primary(['user_id', 'game', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gold_days');
    }
};
