<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PriceRollup;
use App\Services\PriceStatsService;
use App\Services\ScanStatsService;
use App\Support\Game;
use App\Support\Rows;
use App\Support\Stats;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\IngestsFiles;
use Tests\TestCase;

/**
 * The incremental and SQL-side paths (scan stats per touched item, skipped complete rollup days,
 * SQL counts and middle ranks for item stats) must give exactly what the full PHP passes gave.
 */
class StatsIncrementalEqualityTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        mt_srand(20261219);
        config(['ledger.prices.scan_days' => 100000]); // fixtures are older than the prune horizon
    }

    // ---- scan stats ----

    private function scanRow(int $time, int $item, int $floor, string $realm = '', string $house = ''): array
    {
        return ['time' => (string) $time, 'item' => (string) $item, 'floor' => (string) $floor, 'quantity' => (string) mt_rand(1, 500), 'auctions' => (string) mt_rand(0, 9), 'realm' => $realm, 'house' => $house];
    }

    /** scan_stats without updated_at, by market and item. */
    private function scanStats(): array
    {
        return DB::table('scan_stats')->orderBy('realm')->orderBy('house')->orderBy('item_id')->get()
            ->map(fn ($r) => collect((array) $r)->except('updated_at')->map(fn ($v) => $v === null ? null : (string) $v)->all())->all();
    }

    /** What a full rebuild (a fresh instance, nothing stored first) writes. */
    private function fullScanStats(): array
    {
        $before = $this->scanStats();
        (new ScanStatsService)->recompute($this->user, Game::FOREVER);
        $full = $this->scanStats();
        $this->assertSame($before, $full, 'incremental stats equal a full rebuild');

        return $full;
    }

    public function test_incremental_scan_stats_equal_a_full_rebuild(): void
    {
        $svc = new ScanStatsService;
        $day0 = intdiv(time(), Utc::DAY) * Utc::DAY - 70 * Utc::DAY; // a UTC midnight
        $items = range(100, 139);

        // Upload 1: 65 days of scans (some before the 60 d window), up to 10:00 on the last day.
        $rows = [];
        foreach ($items as $item) {
            for ($h = 0; $h < 64 * 24 + 10; $h += mt_rand(1, 40)) {
                $rows[] = $this->scanRow($day0 + $h * Utc::HOUR + mt_rand(0, 3000), $item, mt_rand(50, 60) * 10);
            }
        }
        $rows[] = $this->scanRow($day0 + (64 * 24 + 10) * Utc::HOUR + 60, 100, 555); // anchor 10:00
        $rows[] = $this->scanRow($day0 + (63 * 24 + 12) * Utc::HOUR + 60, 101, 777); // in today's band: drops out at 12:00
        $svc->store($this->user, Game::FOREVER, $rows);
        $this->assertSame(count($items), $svc->recompute($this->user, Game::FOREVER), 'nothing before: full');
        $this->fullScanStats();
        $recent101 = DB::table('scan_stats')->where('item_id', 101)->value('recent');

        // Upload 2, same UTC day: the anchor moves to 14:00; a few items get a new hour, one an older
        // hour replaced by a later scan, one a gap filled; 101 is untouched but its 24 h set shrinks.
        $last = $day0 + 64 * Utc::DAY;
        $svc->store($this->user, Game::FOREVER, [
            $this->scanRow($last + 14 * Utc::HOUR + 100, 102, 900),
            $this->scanRow($last + 11 * Utc::HOUR + 100, 103, 901),
            $this->scanRow($day0 + (64 * 24 + 10) * Utc::HOUR + 3500, 100, 1), // replaces 100's anchor hour
            $this->scanRow($day0 + 20 * Utc::DAY + 5 * Utc::HOUR + 7, 104, 1000), // gap fill, old hour
            $this->scanRow($day0 + 2 * Utc::DAY, 105, 3), // before the window: no change
        ]);
        $written = $svc->recompute($this->user, Game::FOREVER);
        $this->assertGreaterThanOrEqual(4, $written);
        $this->assertLessThan(count($items), $written, 'only changed items rebuilt');
        $this->fullScanStats();
        $this->assertNotEquals($recent101, DB::table('scan_stats')->where('item_id', 101)->value('recent'), 'untouched item left the 24 h window');

        // Upload 3: the anchor stays; one item gets an older hour.
        $svc->store($this->user, Game::FOREVER, [
            $this->scanRow($last + 9 * Utc::HOUR + 3599, 106, 42),
        ]);
        $this->assertSame(1, $svc->recompute($this->user, Game::FOREVER));
        $this->fullScanStats();

        // Upload 4: a new item; the anchor moves to the next day, so everything is rebuilt.
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($last + Utc::DAY + 3 * Utc::HOUR, 200, 10)]);
        $this->assertSame(count($items) + 1, $svc->recompute($this->user, Game::FOREVER));
        $this->fullScanStats();
    }

    public function test_stats_rebuilt_elsewhere_or_pruned_windows_fall_back_to_a_full_rebuild(): void
    {
        $svc = new ScanStatsService;
        $t = intdiv(time(), Utc::DAY) * Utc::DAY - 10 * Utc::DAY;
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($t + 3600, 1, 10), $this->scanRow($t + 3600, 2, 10)]);
        $svc->recompute($this->user, Game::FOREVER);

        // Stats emptied behind its back: they no longer match what store() saw.
        DB::table('scan_stats')->delete();
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($t + 7200, 1, 20)]);
        $this->assertSame(2, $svc->recompute($this->user, Game::FOREVER));
        $this->fullScanStats();

        // The window reaches past the prune horizon.
        config(['ledger.prices.scan_days' => 5]);
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($t + 3 * 3600, 1, 30)]);
        $this->assertSame(2, $svc->recompute($this->user, Game::FOREVER));
        $this->fullScanStats();
    }

    public function test_successive_uploads_keep_scan_stats_equal_to_a_full_rebuild(): void
    {
        $scan = fn (int $hours, int $item, int $floor, int $s = 120) => implode('|', [self::T + $hours * Utc::HOUR + $s, $item, $floor, 10, 1]);

        $first = [];
        foreach (range(0, 20) as $d) {
            foreach ([7, 8, 9] as $item) {
                $first[] = $scan($d * 24 + 2, $item, 100 + $d * $item % 13);
            }
        }
        $first[] = $scan(20 * 24 + 1, 10, 50);
        $this->addon([], prices: $first, game: Game::FOREVER);
        $this->fullScanStats();

        // Same file plus a later scan of one item the same day: the cumulative file again.
        $this->addon([], prices: [...$first, $scan(20 * 24 + 5, 8, 400), $scan(20 * 24 + 2, 9, 1, 3000)], game: Game::FOREVER);
        $this->assertSame('400', (string) DB::table('scan_stats')->where('item_id', 8)->value('floor'));
        $this->fullScanStats();
    }

    public function test_incremental_equals_full_with_markets_on_their_own_clocks(): void
    {
        $svc = new ScanStatsService;
        $day0 = intdiv(time(), Utc::DAY) * Utc::DAY - 20 * Utc::DAY;
        $items = range(1, 12);
        $markets = [['Area52', 'h'], ['Area52', 'a'], ['Dalaran', 'h'], ['', '']];

        $rows = [];
        foreach ($markets as $n => [$realm, $house]) {
            foreach ($items as $item) {
                foreach ([0, 1, 2] as $d) {
                    foreach ([3, 8 + $n] as $h) {
                        $rows[] = $this->scanRow($day0 + $d * Utc::DAY + $h * Utc::HOUR, $item, mt_rand(100, 900), $realm, $house);
                    }
                }
            }
        }
        $svc->store($this->user, Game::FOREVER, $rows);
        $this->assertSame(48, $svc->recompute($this->user, Game::FOREVER));
        $this->fullScanStats();

        // A sentinel only a rebuild of the row would undo.
        $sentinel = fn () => DB::table('scan_stats')->where('realm', 'Dalaran')->update(['num_auctions' => 77]);
        $sentinels = fn (): int => DB::table('scan_stats')->where('realm', 'Dalaran')->where('num_auctions', 77)->count();
        $sentinel();

        // One market goes a new day (all its items), one gets two items the same day, the others nothing.
        $svc->store($this->user, Game::FOREVER, [
            $this->scanRow($day0 + 3 * Utc::DAY + Utc::HOUR, 1, 50, 'Area52', 'h'),
            $this->scanRow($day0 + 2 * Utc::DAY + 12 * Utc::HOUR, 1, 60, 'Area52', 'a'),
            $this->scanRow($day0 + Utc::DAY + 5 * Utc::HOUR, 2, 70, 'Area52', 'a'),
        ]);
        $this->assertSame(12 + 2, $svc->recompute($this->user, Game::FOREVER));
        $this->assertSame(12, $sentinels(), 'the untouched market is left alone');
        DB::table('scan_stats')->where('realm', 'Dalaran')->delete();
        (new ScanStatsService)->recompute($this->user, Game::FOREVER);
        $full = $this->scanStats();

        // Emptied and rebuilt: the same again.
        DB::table('scan_stats')->delete();
        $svc->recompute($this->user, Game::FOREVER);
        $this->assertSame($full, $this->fullScanStats());

        // Random uploads over random markets, new markets included.
        $markets[] = ['Dalaran', 'n'];
        for ($i = 0; $i < 25; $i++) {
            $new = [];
            for ($j = mt_rand(1, 6); $j > 0; $j--) {
                [$realm, $house] = $markets[array_rand($markets)];
                $new[] = $this->scanRow($day0 + mt_rand(0, 5 * 24 * 60) * 60, mt_rand(1, 14), mt_rand(1, 900), mt_rand(0, 1) ? $realm : strtoupper($realm), $house);
            }
            $svc->store($this->user, Game::FOREVER, $new);
            $svc->recompute($this->user, Game::FOREVER);
            $this->fullScanStats();
        }

        // A market with no scans left loses its stats; the others keep theirs.
        DB::table('scan_prices')->where('realm', 'Area52')->where('house', 'a')->delete();
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($day0 + Utc::HOUR, 3, 5, 'Dalaran', 'h')]);
        $svc->recompute($this->user, Game::FOREVER);
        $this->assertSame(0, DB::table('scan_stats')->where('realm', 'Area52')->where('house', 'a')->count());
        $this->assertGreaterThan(0, DB::table('scan_stats')->where('realm', 'Area52')->where('house', 'h')->count());
        $this->fullScanStats();
    }

    /** Ten items, two hourly scans each on one UTC day, stored and computed. */
    private function tenScannedItems(int $day): array
    {
        $rows = [];
        foreach (range(1, 10) as $item) {
            $rows[] = $this->scanRow($day + Utc::HOUR + 60, $item, 100 + $item);
            $rows[] = $this->scanRow($day + 2 * Utc::HOUR + 60, $item, 200 + $item);
        }

        $svc = new ScanStatsService;
        $svc->store($this->user, Game::FOREVER, $rows);
        $this->assertSame(10, $svc->recompute($this->user, Game::FOREVER));

        return $rows;
    }

    public function test_the_same_scans_again_rewrite_no_scan_stats(): void
    {
        $day = intdiv(time(), Utc::DAY) * Utc::DAY - 10 * Utc::DAY;
        $rows = $this->tenScannedItems($day);
        $floor = fn (int $item): int => (int) DB::table('scan_stats')->where('item_id', $item)->value('floor');

        // Only a rebuild of the item would undo these.
        DB::table('scan_stats')->whereIn('item_id', [1, 2])->update(['floor' => 1]);

        $svc = new ScanStatsService;
        $svc->store($this->user, Game::FOREVER, $rows);
        $this->assertSame(0, $svc->recompute($this->user, Game::FOREVER));
        $this->assertSame(1, $floor(1));
        $this->assertSame(1, $floor(2));

        $svc = new ScanStatsService;
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($day + 3 * Utc::HOUR + 60, 1, 999)]);
        $this->assertSame(1, $svc->recompute($this->user, Game::FOREVER));
        $this->assertSame(999, $floor(1), 'a new scan rebuilds its item');
        $this->assertSame(1, $floor(2), 'and no other');
    }

    public function test_a_repeat_upload_then_a_new_scan_equals_a_full_rebuild(): void
    {
        $day = intdiv(time(), Utc::DAY) * Utc::DAY - 10 * Utc::DAY;
        $rows = $this->tenScannedItems($day);

        $svc = new ScanStatsService;
        $svc->store($this->user, Game::FOREVER, $rows);
        $svc->store($this->user, Game::FOREVER, [$this->scanRow($day + 3 * Utc::HOUR + 60, 4, 5)]);
        $this->assertSame(1, $svc->recompute($this->user, Game::FOREVER));
        $this->fullScanStats();
    }

    // ---- rollup ----

    private function snap(string $at, int $item, int $floor): void
    {
        DB::table('price_snapshots')->insert(['region' => 'us', 'taken_at' => $at, 'item_id' => $item, 'floor' => $floor, 'quantity' => mt_rand(1, 999), 'num_auctions' => mt_rand(1, 50)]);
    }

    private function daily(): array
    {
        return DB::table('price_daily')->orderBy('day')->orderBy('item_id')->get()->map(fn ($r) => array_map('strval', (array) $r))->all();
    }

    /** The old rollupRecent: every day rolled again. */
    private function rollEveryDay(int $days = 2): int
    {
        $n = 0;
        for ($i = 0; $i < $days; $i++) {
            $n += app(PriceRollup::class)->rollupDay('us', Utc::day(Utc::daysAgo($i)));
        }

        return $n;
    }

    public function test_rollup_skips_only_days_it_would_write_the_same_way(): void
    {
        $today = Utc::day(time());
        $yesterday = Utc::day(Utc::daysAgo(1));
        foreach ([$yesterday, $today] as $day) {
            foreach (['01', '05', '09'] as $h) {
                foreach (range(1, 30) as $item) {
                    if (mt_rand(0, 3) > 0) {
                        $this->snap("{$day} {$h}:00:00", $item, mt_rand(1, 9999));
                    }
                }
            }
        }

        $rollup = app(PriceRollup::class);
        $first = $rollup->rollupRecent('us');
        $rows = $this->daily();

        DB::enableQueryLog();
        $again = $rollup->rollupRecent('us');
        $writes = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'insert into "price_daily"'))->count();
        DB::disableQueryLog();

        $this->assertSame(0, $writes, 'both days complete: nothing rolled again');
        $this->assertSame($rows, $this->daily());
        $this->assertSame($first, $again);
        $this->assertSame($first, $this->rollEveryDay(), 'same count as rolling every day');
        $this->assertSame($rows, $this->daily());

        // A late snapshot for yesterday: rolled again, identical to the old pass.
        $this->snap("{$yesterday} 23:00:00", 3, 1);
        $this->snap("{$yesterday} 23:00:00", 31, 2);
        $n = $rollup->rollupRecent('us');
        $got = $this->daily();
        DB::table('price_daily')->delete();
        $this->assertSame($this->rollEveryDay(), $n);
        $this->assertSame($this->daily(), $got);
    }

    // ---- item stats ----

    /** The old PHP pass over every row, as PriceStatsService had it. */
    private function referenceStats(int $anchor): array
    {
        $recent = [];
        $rows = DB::table('price_snapshots')->where('region', 'us')->where('taken_at', '>', Utc::sql(Utc::daysAgo(1, $anchor)))
            ->where('taken_at', '<=', Utc::sql($anchor))->orderBy('item_id')->select('item_id', 'floor')->cursor();
        foreach (Rows::byItem($rows) as $id => $g) {
            $recent[$id] = Stats::median(Rows::ints($g, 'floor'));
        }

        $first30 = Utc::day(Utc::daysAgo(29, $anchor));
        $out = [];
        $rows = DB::table('price_daily')->where('region', 'us')->whereBetween('day', [Utc::day(Utc::daysAgo(59, $anchor)), Utc::day($anchor)])
            ->orderBy('item_id')->orderBy('day')->select('item_id', 'day', 'floor_median')->cursor();
        foreach (Rows::byItem($rows) as $id => $g) {
            $all = Rows::ints($g, 'floor_median');
            $thirty = Rows::ints(array_filter($g, fn ($r) => $r->day >= $first30), 'floor_median');
            $out[$id] = ['recent' => $recent[$id] ?? null, 'typical' => Stats::median($thirty ?: $all), 'hist60' => Stats::mean($all), 'days' => count($all)];
        }

        foreach ($recent as $id => $m) {
            $out[$id] ??= ['recent' => $m, 'typical' => null, 'hist60' => null, 'days' => 0];
        }
        ksort($out);

        return $out;
    }

    public function test_sql_counts_and_middle_ranks_match_the_php_pass(): void
    {
        $anchor = Utc::ts('2026-10-20 12:00:00');
        $items = range(1, 60);

        foreach ($items as $item) {
            // 0..40 hourly snapshots in the last ~40 h (odd and even counts, ties, huge values).
            $n = mt_rand(0, 40);
            for ($h = 0; $h < $n; $h++) {
                $floor = $item % 7 === 0 ? 5 : mt_rand(1, $item % 5 === 0 ? 9_000_000_000_000 : 99);
                $this->snap(Utc::sql($anchor - $h * Utc::HOUR), $item, $floor);
            }
            // Daily rows over 70 days; some items only older than 30 days, some none.
            $kind = $item % 4;
            for ($d = 0; $d < 70; $d++) {
                if ($kind === 3 || ($kind === 2 && $d < 30) || mt_rand(0, 2) === 0) {
                    continue;
                }
                DB::table('price_daily')->insert(['region' => 'us', 'day' => Utc::day(Utc::daysAgo($d, $anchor)), 'item_id' => $item,
                    'floor_min' => 1, 'floor_median' => mt_rand(1, $item % 5 === 0 ? 9_000_000_000_000 : 50), 'qty_avg' => 1, 'auctions_avg' => 1, 'samples' => 1]);
            }
        }
        // Everyone has a current floor, so every item gets a row.
        foreach ($items as $item) {
            DB::table('price_snapshots')->insertOrIgnore(['region' => 'us', 'taken_at' => Utc::sql($anchor), 'item_id' => $item, 'floor' => 7, 'quantity' => 1, 'num_auctions' => 1]);
        }

        app(PriceStatsService::class)->recompute('us');
        $expected = $this->referenceStats($anchor);

        $got = [];
        foreach (DB::table('item_stats')->orderBy('item_id')->get() as $r) {
            $got[(int) $r->item_id] = ['recent' => $r->recent === null ? null : (int) $r->recent, 'typical' => $r->typical === null ? null : (int) $r->typical,
                'hist60' => $r->hist60 === null ? null : (int) $r->hist60, 'days' => (int) $r->days_of_data];
        }

        $this->assertSame($expected, $got);
        $this->assertContains(0, array_column($got, 'days'), 'fixture has items with no daily rows');
    }
}
