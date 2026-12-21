<?php

namespace Tests\Feature;

use App\Services\PriceRollup;
use App\Services\PriceStatsService;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SeedsMarketData;
use Tests\TestCase;

/**
 * Deterministic edges of the SQL medians (window functions: SQLite in tests, MariaDB in
 * production, so smoke-test on MariaDB too) and of the rollup's complete-day skip.
 */
class PriceMediansAndRollupSkipTest extends TestCase
{
    use RefreshDatabase, SeedsMarketData;

    private const ANCHOR = '2026-10-20 12:00:00';

    private function snap(string $at, int $item, int $floor, string $region = 'us', int $qty = 10): void
    {
        DB::table('price_snapshots')->insert(['region' => $region, 'taken_at' => $at, 'item_id' => $item, 'floor' => $floor, 'quantity' => $qty, 'num_auctions' => 1]);
    }

    private function ago(int $hours): string
    {
        return Utc::sql(Utc::ts(self::ANCHOR) - $hours * Utc::HOUR);
    }

    private function dayAgo(int $days): string
    {
        return Utc::day(Utc::daysAgo($days, Utc::ts(self::ANCHOR)));
    }

    private function stat(int $item): object
    {
        return DB::table('item_stats')->where('region', 'us')->where('item_id', $item)->firstOrFail();
    }

    /** @return array<int, ?int> */
    private function recents(): array
    {
        app(PriceStatsService::class)->recompute('us');

        return DB::table('item_stats')->orderBy('item_id')->pluck('recent', 'item_id')->map(fn ($v) => $v === null ? null : (int) $v)->all();
    }

    // ---- medians ----

    public function test_recent_medians_for_one_two_odd_and_even_sample_counts_side_by_side(): void
    {
        // Item 1: one sample. 2: two (mean of both). 3: three (the middle). 4: four, unsorted (mean of the middle two).
        $this->snap($this->ago(0), 1, 500);
        $this->snap($this->ago(1), 2, 10);
        $this->snap($this->ago(0), 2, 20);
        foreach ([[2, 900], [1, 100], [0, 300]] as [$h, $f]) {
            $this->snap($this->ago($h), 3, $f);
        }
        foreach ([[3, 40], [2, 10], [1, 30], [0, 20]] as [$h, $f]) {
            $this->snap($this->ago($h), 4, $f);
        }

        $this->assertSame([1 => 500, 2 => 15, 3 => 300, 4 => 25], $this->recents());
    }

    public function test_an_even_median_that_lands_on_a_half_rounds_up(): void
    {
        $this->snap($this->ago(1), 1, 10);
        $this->snap($this->ago(0), 1, 11);

        $this->assertSame([1 => 11], $this->recents());
    }

    public function test_tied_floors_have_one_median_not_two_rows(): void
    {
        foreach ([3, 2, 1, 0] as $h) {
            $this->snap($this->ago($h), 1, 77);
        }
        $this->snap($this->ago(0), 2, 5);

        $this->assertSame([1 => 77, 2 => 5], $this->recents());
    }

    public function test_the_recent_window_is_the_last_24_hours_exclusive_at_the_start(): void
    {
        $this->snap($this->ago(24), 1, 1_000_000); // exactly 24 h before the anchor: outside
        $this->snap($this->ago(23), 1, 10);
        $this->snap($this->ago(0), 1, 30);

        $this->assertSame([1 => 20], $this->recents());
    }

    public function test_typical_is_the_median_of_an_even_number_of_daily_medians(): void
    {
        $this->snap($this->ago(0), 1, 1);
        foreach ([[0, 10], [1, 40], [2, 20], [3, 30]] as [$d, $m]) {
            $this->seedDaily(1, $this->dayAgo($d), $m);
        }

        app(PriceStatsService::class)->recompute('us');

        $this->assertSame(25, (int) $this->stat(1)->typical);
        $this->assertSame(25, (int) $this->stat(1)->hist60);
        $this->assertSame(4, (int) $this->stat(1)->days_of_data);
    }

    public function test_typical_uses_all_60_days_for_an_item_with_nothing_in_the_last_30_and_the_last_30_otherwise(): void
    {
        $this->snap($this->ago(0), 1, 1);
        $this->snap($this->ago(0), 2, 1);
        // Item 1: only old days (35, 45, 55 ago): median of all three.
        foreach ([[35, 100], [45, 300], [55, 200]] as [$d, $m]) {
            $this->seedDaily(1, $this->dayAgo($d), $m);
        }
        // Item 2: one recent day among old ones: the recent day alone.
        $this->seedDaily(2, $this->dayAgo(2), 70);
        foreach ([40, 50] as $d) {
            $this->seedDaily(2, $this->dayAgo($d), 9_000);
        }

        app(PriceStatsService::class)->recompute('us');

        $this->assertSame(200, (int) $this->stat(1)->typical);
        $this->assertSame(70, (int) $this->stat(2)->typical);
        $this->assertSame(3, (int) $this->stat(2)->days_of_data);
    }

    public function test_daily_rows_of_another_region_do_not_count(): void
    {
        $this->snap($this->ago(0), 1, 1);
        $this->seedDaily(1, $this->dayAgo(1), 50);
        $this->seedDaily(1, $this->dayAgo(2), 99_999, region: 'eu');

        app(PriceStatsService::class)->recompute('us');

        $this->assertSame(50, (int) $this->stat(1)->typical);
        $this->assertSame(1, (int) $this->stat(1)->days_of_data);
    }

    // ---- rollup skip ----

    private function writes(callable $do): int
    {
        DB::enableQueryLog();
        $do();
        $n = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'insert into "price_daily"'))->count();
        DB::disableQueryLog();

        return $n;
    }

    public function test_a_day_that_gained_a_snapshot_is_rolled_again_with_the_new_sample(): void
    {
        $today = Utc::day(time());
        $this->snap($today.' 00:00:01', 1, 100);
        $this->snap($today.' 00:00:02', 1, 300);
        $rollup = app(PriceRollup::class);

        $this->assertSame(1, $rollup->rollupRecent('us', 1));
        $this->assertSame(0, $this->writes(fn () => $rollup->rollupRecent('us', 1)), 'complete: skipped');

        $this->snap($today.' 00:00:03', 1, 500);

        $this->assertSame(1, $this->writes(fn () => $rollup->rollupRecent('us', 1)), 'one more snapshot: rolled again');
        $row = DB::table('price_daily')->where('item_id', 1)->first();
        $this->assertSame([3, 300, 100], [(int) $row->samples, (int) $row->floor_median, (int) $row->floor_min]);
    }

    public function test_a_new_item_in_a_late_snapshot_gets_its_row_even_when_old_items_are_complete(): void
    {
        $today = Utc::day(time());
        $this->snap($today.' 00:00:01', 1, 100);
        $rollup = app(PriceRollup::class);
        $rollup->rollupRecent('us', 1);

        $this->snap($today.' 00:00:02', 2, 50);

        $this->assertSame(2, $rollup->rollupRecent('us', 1));
        $this->assertSame(2, DB::table('price_daily')->count());
    }

    public function test_pruned_snapshots_make_the_day_incomplete_so_it_is_rebuilt_from_what_is_left(): void
    {
        $today = Utc::day(time());
        $this->snap($today.' 00:00:01', 1, 100);
        $this->snap($today.' 00:00:02', 1, 300);
        $rollup = app(PriceRollup::class);
        $rollup->rollupRecent('us', 1);

        DB::table('price_snapshots')->where('floor', 100)->delete();

        $rollup->rollupRecent('us', 1);

        $this->assertSame(1, (int) DB::table('price_daily')->value('samples'));
    }

    public function test_a_day_with_no_snapshots_and_no_rows_writes_nothing(): void
    {
        $this->assertSame(0, app(PriceRollup::class)->rollupRecent('us', 3));
        $this->assertSame(0, DB::table('price_daily')->count());
    }

    public function test_another_regions_rows_never_mark_this_region_complete(): void
    {
        $today = Utc::day(time());
        $this->snap($today.' 00:00:01', 1, 100, 'us');
        $this->snap($today.' 00:00:01', 1, 100, 'eu');
        $rollup = app(PriceRollup::class);
        $rollup->rollupDay('eu', $today);

        $this->assertSame(1, $rollup->rollupRecent('us', 1));
        $this->assertSame(['eu', 'us'], DB::table('price_daily')->orderBy('region')->pluck('region')->all());
    }

    public function test_a_snapshot_at_the_last_second_of_the_day_counts_for_that_day(): void
    {
        $yesterday = Utc::day(Utc::daysAgo(1));
        $this->snap($yesterday.' 23:59:59', 1, 100);
        $rollup = app(PriceRollup::class);

        $this->assertSame(1, $rollup->rollupRecent('us', 2));
        $this->assertSame(0, $this->writes(fn () => $rollup->rollupRecent('us', 2)));
    }
}
