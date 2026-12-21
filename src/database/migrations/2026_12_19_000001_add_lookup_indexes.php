<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tables AddonFeedService::through() takes max(time) of, per user and game. */
    private const THROUGH_TABLES = ['tsm_sales' => 'sold_at', 'tsm_expired' => 'at', 'tsm_cancelled' => 'at', 'tsm_buy_candidates' => 'at', 'ah_deposits' => 'at'];

    /**
     * Lookup indexes: a reconciled buy's vendor sale by tsm_ref (trades list, vendorOf), catalog
     * names case-insensitively (ItemName::idsByName, a virtual lowercase column both SQLite and
     * MariaDB index), and the newest log row per game (through(); max() reads one index entry).
     */
    public function up(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->index(['user_id', 'tsm_ref']);
        });

        Schema::table('items', function (Blueprint $table) {
            $table->string('name_lower', 120)->nullable()->virtualAs('lower(name)');
            $table->index('name_lower');
        });

        foreach (self::THROUGH_TABLES as $name => $time) {
            Schema::table($name, function (Blueprint $table) use ($time) {
                $table->index(['user_id', 'game', $time]);
            });
        }
    }

    public function down(): void
    {
        foreach (self::THROUGH_TABLES as $name => $time) {
            Schema::table($name, function (Blueprint $table) use ($time) {
                $table->dropIndex(['user_id', 'game', $time]);
            });
        }

        Schema::table('items', function (Blueprint $table) {
            $table->dropIndex(['name_lower']);
            $table->dropColumn('name_lower');
        });

        Schema::table('trades', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'tsm_ref']);
        });
    }
};
