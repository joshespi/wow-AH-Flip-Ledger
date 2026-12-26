<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WatchlistGameMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** Table => its unique key without the game. */
    private const KEYS = ['watchlist_items' => ['user_id', 'item_id'], 'alert_states' => ['user_id', 'item_id', 'kind']];

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_25_000001_add_game_to_watchlist_and_alerts.php');
    }

    public function test_down_keeps_retail_rows_and_up_marks_them_retail(): void
    {
        $u = User::factory()->create();

        foreach (['retail' => 10, 'forever' => 20] as $game => $target) {
            DB::table('watchlist_items')->insert(['user_id' => $u->id, 'game' => $game, 'item_id' => 1, 'target_buy_copper' => $target]);
            DB::table('alert_states')->insert(['user_id' => $u->id, 'game' => $game, 'item_id' => 1, 'kind' => 'buy_target', 'is_on' => $game === 'retail']);
        }

        $this->migration()->down();

        foreach (self::KEYS as $table => $key) {
            $this->assertFalse(Schema::hasColumn($table, 'game'), $table);
            $this->assertTrue(Schema::hasIndex($table, $key, 'unique'), $table);
        }

        $this->migration()->up();
        $this->migration()->up(); // a rerun finds nothing left to do

        foreach (self::KEYS as $table => $key) {
            $this->assertTrue(Schema::hasIndex($table, ['user_id', 'game', ...array_slice($key, 1)], 'unique'), $table);
            $this->assertFalse(Schema::hasIndex($table, $key, 'unique'), $table);
            $this->assertSame('retail', DB::table($table)->sole()->game);
        }

        $this->assertSame(10, (int) DB::table('watchlist_items')->sole()->target_buy_copper);
        $this->assertTrue((bool) DB::table('alert_states')->sole()->is_on);
    }
}
