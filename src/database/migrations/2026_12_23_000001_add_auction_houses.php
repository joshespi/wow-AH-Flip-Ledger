<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LOG_TABLES = ['tsm_sales', 'tsm_expired', 'tsm_cancelled', 'tsm_buy_candidates', 'ah_deposits', 'trades'];

    private const PRICES_OLD_INDEX = 'scan_prices_user_id_region_game_item_id_taken_at_index';

    // Named by hand: the generated name is over MariaDB's 64 characters.
    private const PRICES_INDEX = 'scan_prices_item_market_index';

    /**
     * A market is realm + auction house (AuctionHouse codes). Old rows keep '' = unknown.
     *
     * MariaDB DDL is not transactional: each table changes in one ALTER, so its `house` column says
     * whether the whole step ran, and a rerun after a failure picks up where it stopped.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('scan_prices', 'house')) {
            // item_id before the market: a prefix reads one item over all markets, the whole one market.
            $this->addMarket('scan_prices', ['user_id', 'region', 'game', 'realm', 'house', 'taken_at', 'item_id'],
                self::PRICES_OLD_INDEX, self::PRICES_INDEX, ['user_id', 'region', 'game', 'item_id', 'realm', 'house', 'taken_at']);
        }

        if (! Schema::hasColumn('scan_stats', 'house')) {
            $this->addMarket('scan_stats', ['user_id', 'region', 'game', 'realm', 'house', 'item_id']);
        }

        foreach (self::LOG_TABLES as $name) {
            if (! Schema::hasColumn($name, 'house')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('house', 1)->default(''));
            }
        }

        if (! Schema::hasColumn('users', 'home_markets')) {
            Schema::table('users', fn (Blueprint $table) => $table->json('home_markets')->nullable());
        }
    }

    /**
     * Loses data: the old keys hold one market, so only the newest scan of each item (and hour)
     * stays and the other markets' scans are deleted.
     */
    public function down(): void
    {
        if (Schema::hasColumn('users', 'home_markets')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('home_markets'));
        }

        foreach (self::LOG_TABLES as $name) {
            if (Schema::hasColumn($name, 'house')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('house'));
            }
        }

        if (Schema::hasColumn('scan_stats', 'house')) {
            $this->keepNewest('scan_stats', ['user_id', 'region', 'game', 'item_id'], 'taken_at');
            $this->dropMarket('scan_stats', ['user_id', 'region', 'game', 'item_id']);
        }

        if (Schema::hasColumn('scan_prices', 'house')) {
            $this->keepNewest('scan_prices', ['user_id', 'region', 'game', 'item_id', 'taken_at'], 'scanned_at');
            $this->dropMarket('scan_prices', ['user_id', 'region', 'game', 'taken_at', 'item_id'],
                self::PRICES_INDEX, self::PRICES_OLD_INDEX, ['user_id', 'region', 'game', 'item_id', 'taken_at']);
        }
    }

    /**
     * @param  list<string>  $primary
     * @param  list<string>  $index
     */
    private function addMarket(string $name, array $primary, ?string $dropIndex = null, ?string $addIndex = null, array $index = []): void
    {
        if ($this->sqlite()) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('realm', 64)->default('');
                $table->string('house', 1)->default('');
            });
            $this->sqliteKeys($name, $primary, $dropIndex, $addIndex, $index);

            return;
        }

        DB::statement("alter table {$name} add column realm varchar(64) not null default '' after game,"
            ." add column house varchar(1) not null default '' after realm, ".$this->keys($primary, $dropIndex, $addIndex, $index));
    }

    /**
     * @param  list<string>  $primary
     * @param  list<string>  $index
     */
    private function dropMarket(string $name, array $primary, ?string $dropIndex = null, ?string $addIndex = null, array $index = []): void
    {
        if ($this->sqlite()) {
            $this->sqliteKeys($name, $primary, $dropIndex, $addIndex, $index);
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['realm', 'house']));

            return;
        }

        DB::statement("alter table {$name} ".$this->keys($primary, $dropIndex, $addIndex, $index).', drop column realm, drop column house');
    }

    /**
     * The key changes as clauses of one ALTER: scan_stats' primary key is the only index under its
     * user_id foreign key, so it cannot be dropped in a statement of its own.
     *
     * @param  list<string>  $primary
     * @param  list<string>  $index
     */
    private function keys(array $primary, ?string $dropIndex, ?string $addIndex, array $index): string
    {
        $sql = 'drop primary key, add primary key ('.implode(', ', $primary).')';

        return $addIndex === null ? $sql : $sql.", drop index {$dropIndex}, add index {$addIndex} (".implode(', ', $index).')';
    }

    /**
     * @param  list<string>  $primary
     * @param  list<string>  $index
     */
    private function sqliteKeys(string $name, array $primary, ?string $dropIndex, ?string $addIndex, array $index): void
    {
        Schema::table($name, function (Blueprint $table) use ($primary, $dropIndex, $addIndex, $index) {
            $table->dropPrimary();
            $table->primary($primary);

            if ($addIndex !== null) {
                $table->dropIndex($dropIndex);
                $table->index($index, $addIndex);
            }
        });
    }

    /**
     * Deletes every row that has a newer one (by $time, then realm and house) with the same $key.
     *
     * @param  list<string>  $key
     */
    private function keepNewest(string $name, array $key, string $time): void
    {
        $same = implode(' and ', array_map(fn (string $c) => "newer.{$c} = {$name}.{$c}", $key));

        DB::statement("delete from {$name} where exists (select 1 from {$name} as newer where {$same}"
            ." and (newer.{$time}, newer.realm, newer.house) > ({$name}.{$time}, {$name}.realm, {$name}.house))");
    }

    private function sqlite(): bool
    {
        return DB::getDriverName() === 'sqlite';
    }
};
