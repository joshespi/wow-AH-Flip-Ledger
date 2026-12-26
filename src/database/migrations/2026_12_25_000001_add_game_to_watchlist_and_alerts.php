<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The columns each table is unique by, without the game. */
    private const KEYS = ['watchlist_items' => ['user_id', 'item_id'], 'alert_states' => ['user_id', 'item_id', 'kind']];

    /** Every row so far is Retail's. MariaDB DDL is not transactional, so each step can be rerun after a failure. */
    public function up(): void
    {
        foreach (self::KEYS as $name => $key) {
            $new = ['user_id', 'game', ...array_slice($key, 1)];

            if (! Schema::hasColumn($name, 'game')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('game', 8)->default('retail'));
            }

            // The new key first: MariaDB needs an index under the user_id foreign key throughout.
            if (! Schema::hasIndex($name, $new, 'unique')) {
                Schema::table($name, fn (Blueprint $table) => $table->unique($new));
            }

            if (Schema::hasIndex($name, $key, 'unique')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropUnique($key));
            }
        }
    }

    /** Loses data: the old keys hold one game, so the other games' rows are deleted. */
    public function down(): void
    {
        foreach (self::KEYS as $name => $key) {
            DB::table($name)->where('game', '!=', 'retail')->delete();
            Schema::table($name, fn (Blueprint $table) => $table->unique($key));
            Schema::table($name, fn (Blueprint $table) => $table->dropUnique(['user_id', 'game', ...array_slice($key, 1)]));
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('game'));
        }
    }
};
