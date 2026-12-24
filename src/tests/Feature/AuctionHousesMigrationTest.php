<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuctionHousesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const AT = '2026-11-01 10:00:00';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_23_000001_add_auction_houses.php');
    }

    /** @return list<string> */
    private function primary(string $table): array
    {
        return collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'];
    }

    /** @param array<string, mixed> $market */
    private function scan(User $u, int $floor, string $scanned, array $market = []): void
    {
        $row = $market + ['user_id' => $u->id, 'region' => 'us', 'game' => 'forever', 'item_id' => 1, 'floor' => $floor, 'quantity' => 1];
        DB::table('scan_prices')->insert($row + ['taken_at' => self::AT, 'scanned_at' => $scanned]);
        DB::table('scan_stats')->insert($row + ['taken_at' => $scanned, 'updated_at' => self::AT]);
    }

    public function test_down_keeps_the_newest_scan_and_up_marks_it_unknown(): void
    {
        $u = User::factory()->create();
        $this->scan($u, 100, '2026-11-01 10:05:00');
        $this->scan($u, 300, '2026-11-01 10:30:00', ['realm' => 'Area52', 'house' => 'a']);
        $this->scan($u, 200, '2026-11-01 10:20:00', ['realm' => 'Area52', 'house' => 'h']);

        $this->migration()->down();

        foreach (['scan_prices' => ['user_id', 'region', 'game', 'taken_at', 'item_id'], 'scan_stats' => ['user_id', 'region', 'game', 'item_id']] as $table => $key) {
            $this->assertSame([300], DB::table($table)->pluck('floor')->map(intval(...))->all(), $table);
            $this->assertSame($key, $this->primary($table));
            $this->assertFalse(Schema::hasColumn($table, 'realm'));
        }
        $this->assertFalse(Schema::hasColumn('trades', 'house'));
        $this->assertFalse(Schema::hasColumn('users', 'home_markets'));

        $this->migration()->up();
        $this->migration()->up(); // a rerun finds nothing left to do

        $this->assertSame(['user_id', 'region', 'game', 'realm', 'house', 'taken_at', 'item_id'], $this->primary('scan_prices'));
        $this->assertSame(['user_id', 'region', 'game', 'realm', 'house', 'item_id'], $this->primary('scan_stats'));
        $row = DB::table('scan_prices')->sole();
        $this->assertSame(['', '', 300], [$row->realm, $row->house, (int) $row->floor]);
    }
}
