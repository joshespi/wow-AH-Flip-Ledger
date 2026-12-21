<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\IngestService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Fixtures;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use Fixtures, RefreshDatabase, SeedsUserRows;

    private const USER_TABLES = [
        'ah_deposits', 'alert_states', 'gold_days', 'inventory', 'recipes', 'scan_prices', 'scan_stats',
        'scoreboard_entries', 'sessions', 'trades', 'tsm_buy_candidates', 'tsm_cancelled', 'tsm_expired', 'tsm_sales',
        'tsm_spans', 'uploads', 'user_activity_days', 'user_item_names', 'watchlist_items',
    ];

    public function test_every_table_with_a_user_id_is_covered(): void
    {
        $tables = array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $table) => Schema::hasColumn($table, 'user_id'),
        ));

        $this->assertEqualsCanonicalizing(self::USER_TABLES, $tables);
    }

    public function test_deleting_an_account_removes_its_data_but_not_other_users(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        foreach ([$alice, $bob] as $user) {
            app(IngestService::class)->ingest($user, $this->fixture('tsm/TradeSkillMaster.lua'), null, game: Game::RETAIL);
            $this->seedOtherTables($user);
        }

        foreach (self::USER_TABLES as $table) {
            $this->assertGreaterThan(0, DB::table($table)->where('user_id', $alice->id)->count(), $table);
        }

        $bobRows = $this->rowCounts($bob);
        $this->assertGreaterThan(0, min($bobRows));

        DB::table('admin_audit_logs')->insert([
            'admin_id' => $bob->id, 'admin_email' => $bob->email, 'action' => 'impersonate',
            'target_user_id' => $alice->id, 'target_email' => $alice->email,
        ]);

        $this->actingAs($alice)->delete('/profile', ['password' => 'password'])->assertRedirect('/');

        $this->assertNull(User::find($alice->id));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $alice->email]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $bob->email]);

        foreach (self::USER_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $alice->id)->count(), $table);
        }

        $this->assertSame($bobRows, $this->rowCounts($bob));

        // The audit trail outlives the account by design.
        $this->assertDatabaseHas('admin_audit_logs', ['target_user_id' => $alice->id, 'target_email' => $alice->email]);
    }

    /** @return list<int> */
    private function rowCounts(User $user): array
    {
        return array_map(fn ($t) => DB::table($t)->where('user_id', $user->id)->count(), self::USER_TABLES);
    }

    /** A row in each per-user table, so no assertion rests on what the TSM fixture happens to hold. */
    private function seedOtherTables(User $user): void
    {
        $item = 1;
        $at = Utc::sql();
        $day = substr($at, 0, 10);
        $own = ['user_id' => $user->id];
        $game = $own + ['game' => Game::FOREVER];
        $price = $game + ['region' => 'us', 'item_id' => $item, 'taken_at' => $at, 'floor' => 1, 'quantity' => 1];

        $this->seedSale($user, $item, 1, 1, $at);
        $this->seedExpired($user, $item, time());
        $this->seedBuy($user, $item, 1, 1, $at);
        $this->seedCandidate($user, $item, 1, 1, $at);
        $this->seedInventory($user, [999_999 => 1]);
        $this->seedUpload($user);

        DB::table('sessions')->insert($own + ['id' => 'session-'.$user->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'token', 'created_at' => $at]);

        DB::table('tsm_cancelled')->insert($own + ['realm' => 'R', 'item_id' => $item, 'qty' => 1, 'at' => $at, 'dedupe_key' => sha1('cancel')]);
        DB::table('tsm_spans')->insertOrIgnore($own + ['game' => Game::RETAIL, 'account' => '', 'from' => $at, 'to' => $at]);
        DB::table('ah_deposits')->insert($own + ['realm' => 'R', 'item_id' => $item, 'qty' => 1, 'lost_copper' => 1, 'at' => $at, 'dedupe_key' => sha1('deposit')]);
        DB::table('recipes')->insert($own + ['item_id' => $item, 'name' => 'Recipe', 'cost_copper' => 1, 'bought_at' => $at]);
        DB::table('watchlist_items')->insert($own + ['item_id' => $item]);
        DB::table('alert_states')->insert($own + ['item_id' => $item, 'kind' => 'profit', 'is_on' => true]);
        DB::table('user_activity_days')->insert($own + ['day' => $day]);
        DB::table('user_item_names')->insertOrIgnore($game + ['item_id' => $item, 'name' => 'Thing']);
        DB::table('gold_days')->insert($game + ['day' => $day, 'copper' => 1, 'at' => $at]);
        DB::table('scan_prices')->insert($price + ['scanned_at' => $at]);
        DB::table('scan_stats')->insert($price + ['updated_at' => $at]);
        DB::table('scoreboard_entries')->insert($own + [
            'game' => Game::RETAIL, 'period' => 'all', 'pnl_copper' => 1, 'sales_copper' => 1, 'units' => 1, 'flips' => 1, 'computed_at' => $at,
        ]);
    }
}
