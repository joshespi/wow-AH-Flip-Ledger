<?php

namespace Tests\Feature;

use App\Livewire\Scan;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\AddonParser;
use App\Services\DataExportService;
use App\Services\Freshness;
use App\Services\IngestService;
use App\Services\ItemDetailService;
use App\Services\PositionsService;
use App\Services\PricePruner;
use App\Services\ScanService;
use App\Services\ScanStatsService;
use App\Services\TradesService;
use App\Support\AuctionMarket;
use App\Support\Game;
use App\Support\MarketStats;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** Forever's prices: the user's own addon scans, stored and turned into item_stats-shaped numbers. */
class ScanPricesTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;
    use SeedsMarketData;
    use SeedsUserRows;

    private const ITEM = 2770;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    /** "time|item|lowest|qty|auctions" a number of hours after T. */
    private function scan(int $hours, int $floor, int $qty = 100, int $item = self::ITEM, int $auctions = 3, int $seconds = 120): string
    {
        return implode('|', [self::T + $hours * Utc::HOUR + $seconds, $item, $floor, $qty, $auctions]);
    }

    private function scans(string $game = Game::FOREVER): int
    {
        return DB::table('scan_prices')->where('game', $game)->count();
    }

    private function stat(string $game = Game::FOREVER, ?User $user = null): ?object
    {
        return MarketStats::forItems($user ?? $this->user, $game, [self::ITEM])[self::ITEM] ?? null;
    }

    private function ingestAs(User $user, array $prices): void
    {
        app(IngestService::class)->ingest($user, AddonFile::make(prices: $prices, interface: 16001), self::T + 10 * self::DAY, game: Game::FOREVER);
    }

    public function test_the_parser_reads_price_scans_and_skips_malformed_ones(): void
    {
        $data = (new AddonParser)->parse(AddonFile::make(prices: [
            $this->scan(0, 150),
            'garbage',
            self::T.'|2770|x|5|1',
            self::T.'|2770|150|5',
        ], interface: 16001));

        $this->assertSame([[
            'time' => (string) (self::T + 120), 'item' => '2770', 'floor' => '150', 'quantity' => '100', 'auctions' => '3', 'realm' => '', 'house' => '',
        ]], iterator_to_array($data->priceRecords()));
        $this->assertSame(Game::FOREVER, $data->game);
    }

    public function test_an_upload_counts_only_the_first_valid_price_rows_up_to_the_cap(): void
    {
        $this->app->instance(AddonParser::class, new AddonParser(maxPriceRows: 2));

        $upload = $this->addon([], prices: [
            $this->scan(0, 100), self::T.'|2770|bad|5|1', $this->scan(1, 110), $this->scan(2, 120),
        ], game: Game::FOREVER);

        $this->assertSame(['seen' => 2], $upload->counts['prices']);
        $this->assertSame([100, 110], DB::table('scan_prices')->orderBy('taken_at')->pluck('floor')->all());
    }

    public function test_bucketed_prices_keep_their_scan_time_and_share_one_cap_across_hours(): void
    {
        $this->app->instance(AddonParser::class, new AddonParser(maxPriceRows: 2));
        $hour = intdiv(self::T, Utc::HOUR) * Utc::HOUR;
        $next = $hour + Utc::HOUR;

        $upload = app(IngestService::class)->ingest($this->user, <<<LUA
            WowFlipLedgerDB = {
            ["prices"] = {
            [$hour] = {
            ["2770"] = "3600|999|100|3",
            ["2771"] = "175|150|100|3",
            },
            [$next] = {
            ["2771"] = "3500|160|90|5",
            ["2772"] = "500|170|80|3",
            },
            },
            ["interface"] = 16001,
            }
            LUA, self::T + 10 * self::DAY, game: Game::FOREVER);

        $this->assertSame(['seen' => 2], $upload->counts['prices']);
        $rows = DB::table('scan_prices')->orderBy('taken_at')->get();
        $this->assertSame([2771, 2771], $rows->pluck('item_id')->all());
        $this->assertSame([Utc::sql($hour + 175), Utc::sql($next + 3500)], $rows->pluck('scanned_at')->all());
        $this->assertSame([150, 160], $rows->pluck('floor')->all());
    }

    public function test_a_forever_upload_stores_scans_and_stats(): void
    {
        $upload = $this->addon([], prices: [$this->scan(0, 150, 400), $this->scan(1, 140, 380), $this->scan(2, 160, 300)], game: Game::FOREVER);

        $this->assertSame(['seen' => 3], $upload->counts['prices']);
        $this->assertSame(3, $this->scans());

        $stat = $this->stat();

        $this->assertSame(160, (int) $stat->floor, 'the newest scan is the floor');
        $this->assertSame(300, (int) $stat->quantity);
        $this->assertSame(150, (int) $stat->recent, 'median of the last 24 h');
        $this->assertSame(1, (int) $stat->days_of_data);
        $this->assertNull($stat->sold_per_day_est, 'scans are too sparse to estimate sales');
        $this->assertNull($this->stat(Game::RETAIL), 'retail never sees them');
    }

    public function test_derived_numbers_wait_for_min_days(): void
    {
        $prices = [];
        foreach (range(0, 12) as $day) {
            $prices[] = $this->scan($day * 24, 100 + $day);
        }
        $this->addon([], prices: $prices, game: Game::FOREVER);

        $this->assertSame(13, (int) $this->stat()->days_of_data);
        $this->assertFalse(MarketStats::ready($this->stat()));
        $this->assertNull(MarketStats::derived($this->stat(), 'typical'));

        $this->addon([], prices: [$this->scan(13 * 24, 113)], game: Game::FOREVER);

        $this->assertTrue(MarketStats::ready($this->stat()));
        $this->assertSame(107, MarketStats::derived($this->stat(), 'typical'), 'median of the daily medians');
        $this->assertSame(107, MarketStats::derived($this->stat(), 'hist60'));
    }

    public function test_one_row_per_item_per_hour_and_a_later_upload_replaces_it(): void
    {
        $first = $this->addon([], prices: [$this->scan(0, 150, auctions: 0), $this->scan(0, 140, auctions: 0, seconds: 300)], game: Game::FOREVER);
        $this->assertSame(1, $first->counts['prices']['seen'], 'two scans in an hour are one row');
        $this->assertSame(140, (int) DB::table('scan_prices')->value('floor'), 'the newer scan of the hour');

        // The addon replaced the hour's browse with a full search after the first sync.
        $this->addon([], prices: [$this->scan(0, 130, 999, auctions: 7, seconds: 600)], game: Game::FOREVER);

        $this->assertSame(1, $this->scans());
        $row = DB::table('scan_prices')->first();
        $this->assertSame([130, 999, 7], [(int) $row->floor, (int) $row->quantity, (int) $row->num_auctions]);
        $this->assertSame(130, (int) $this->stat()->floor);
    }

    public function test_scan_storage_uses_row_times_in_an_interleaved_stream(): void
    {
        $hour = intdiv(self::T, Utc::HOUR) * Utc::HOUR;
        $next = $hour + Utc::HOUR;
        $row = static fn (int $time, int $floor, int $item = self::ITEM): array => [
            'time' => (string) $time, 'item' => (string) $item, 'floor' => (string) $floor,
            'quantity' => '100', 'auctions' => '3',
        ];

        $result = app(ScanStatsService::class)->store($this->user, Game::FOREVER, [
            $row($hour + 300, 130),
            $row($next + 120, 160),
            $row($hour + 480, 0),
            $row($hour + 300, 170),
            $row($hour + 120, 110),
            $row($next + 300, 140),
            $row($hour + 200, 150, self::ITEM + 1),
        ], $next + 300);

        $this->assertSame(['seen' => 3], $result);
        $rows = DB::table('scan_prices')->orderBy('taken_at')->orderBy('item_id')->get();
        $this->assertSame([self::ITEM, self::ITEM + 1, self::ITEM], $rows->pluck('item_id')->all());
        $this->assertSame([Utc::sql($hour), Utc::sql($hour), Utc::sql($next)], $rows->pluck('taken_at')->all());
        $this->assertSame([Utc::sql($hour + 300), Utc::sql($hour + 200), Utc::sql($next + 300)], $rows->pluck('scanned_at')->all());
        $this->assertSame([130, 150, 140], $rows->pluck('floor')->all());
    }

    public function test_a_full_scan_larger_than_one_chunk_is_stored_whole(): void
    {
        $rows = array_map(fn (int $i) => $this->scan(0, 100 + $i, item: 10_000 + $i), range(1, 1200));

        $result = $this->addon([], prices: $rows, game: Game::FOREVER);

        $this->assertSame(1200, $result->counts['prices']['seen']);
        $this->assertSame(1200, $this->scans());
        $this->assertSame(1300, (int) DB::table('scan_prices')->where('item_id', 11_200)->value('floor'), 'the last chunk too');
    }

    public function test_an_older_upload_does_not_replace_a_newer_scan_of_the_hour(): void
    {
        $this->addon([], prices: [$this->scan(0, 130, seconds: 600)], game: Game::FOREVER);
        $this->addon([], prices: [$this->scan(0, 150, seconds: 120)], game: Game::FOREVER);

        $this->assertSame(130, (int) DB::table('scan_prices')->value('floor'));
    }

    public function test_a_scan_stored_before_scan_times_is_replaced(): void
    {
        $this->addon([], prices: [$this->scan(0, 130, seconds: 600)], game: Game::FOREVER);
        DB::table('scan_prices')->update(['scanned_at' => DB::raw('taken_at')]); // the migration's backfill

        $this->addon([], prices: [$this->scan(0, 150, seconds: 120)], game: Game::FOREVER);

        $this->assertSame(150, (int) DB::table('scan_prices')->value('floor'));
    }

    public function test_implausible_scans_are_dropped(): void
    {
        $upload = $this->addon([], prices: [
            $this->scan(0, 0),
            $this->scan(1, 150, 0),
            $this->scan(2, 150_000_000_000_000),
            (time() + 30 * Utc::DAY).'|2770|150|5|1',
            (time() + 3 * Utc::HOUR).'|2770|150|5|1',
            '1000000000|2770|150|5|1',
            $this->scan(3, 150),
        ], game: Game::FOREVER);

        $this->assertSame(1, $upload->counts['prices']['seen'], 'a clock hours ahead must not anchor the stats');
    }

    public function test_retail_stores_no_scans(): void
    {
        $upload = $this->addon([], prices: [$this->scan(0, 150)], game: Game::RETAIL);

        $this->assertArrayNotHasKey('prices', $upload->counts);
        $this->assertSame(0, DB::table('scan_prices')->count());
    }

    public function test_scans_are_kept_per_game_and_region(): void
    {
        $this->addon([], prices: [$this->scan(0, 150)], game: Game::FOREVER);
        $this->addon([], prices: [$this->scan(0, 90)], game: Game::CLASSIC);

        $this->assertSame(150, (int) $this->stat(Game::FOREVER)->floor);
        $this->assertSame(90, (int) $this->stat(Game::CLASSIC)->floor);

        $this->user->update(['region' => 'eu']);
        $this->assertNull($this->stat(Game::FOREVER), 'another region has its own prices');
    }

    public function test_market_scan_follows_the_game_switch_and_uses_only_the_players_history(): void
    {
        config(['ledger.prices.min_days' => 2]);
        $this->user->forceFill(['enabled_games' => 'retail,forever,classic'])->save();
        $this->addon([], prices: [$this->scan(0, 200), $this->scan(2, 100), $this->scan(24, 90)], game: Game::FOREVER);
        $this->addon([], prices: [$this->scan(0, 400)], game: Game::CLASSIC);
        $this->ingestAs(User::factory()->create(), [$this->scan(0, 10), $this->scan(24, 5)]);
        $this->seedItem(self::ITEM, 'Retail catalog name');

        $this->actingAs($this->user)->post(route('game.switch'), ['game' => Game::FOREVER]);
        $this->get(route('scan.index', ['mode' => 'volume', 'minSold' => 10]))->assertOk()
            ->assertSee('Item #2770')->assertDontSee('Retail catalog name')->assertDontSee('Fast sellers');
        $scan = app(ScanService::class);
        $rows = $scan->scan($this->user->fresh(), Game::FOREVER);
        $this->assertCount(1, $rows);
        $this->assertCount(1, $scan->scan($this->user->fresh(), Game::FOREVER, minSoldPerDay: 10), 'no sold/day here: the filter is ignored');
        $this->assertSame(90, $rows[0]['floor']);
        $this->assertSame([150, 90], $rows[0]['spark']);

        $this->post(route('game.switch'), ['game' => Game::CLASSIC]);
        $this->get(route('scan.index'))->assertOk()->assertSee('1 of 2 days collected');
        $this->addon([], prices: [$this->scan(24, 350)], game: Game::CLASSIC);
        $this->assertSame([400, 350], $scan->scan($this->user->fresh(), Game::CLASSIC)[0]['spark']);
    }

    public function test_forever_scan_ranks_its_own_winners_and_adds_to_its_own_watchlist(): void
    {
        config(['ledger.prices.min_days' => 2]);
        $this->user->forceFill(['enabled_games' => 'retail,forever', 'game_view' => Game::FOREVER])->save();
        $other = self::ITEM + 1;
        $this->addon([], prices: [$this->scan(0, 150), $this->scan(24, 100), $this->scan(0, 150, item: $other), $this->scan(24, 100, item: $other)], game: Game::FOREVER);

        // Bought at 10, sold at 20 in Forever. The other item is a winner only in Retail.
        foreach ([[self::ITEM, Game::FOREVER], [$other, Game::RETAIL]] as [$item, $game]) {
            $this->seedBuy($this->user, $item, 10, 100, '2026-09-01 00:00:00', $game);
            $this->seedSale($this->user, $item, 10, 20, '2026-10-01 00:00:00', $game);
        }

        $scan = app(ScanService::class);
        $this->assertCount(2, $scan->scan($this->user, Game::FOREVER));
        $this->assertSame([self::ITEM], array_column($scan->scan($this->user, Game::FOREVER, mode: 'winners'), 'item_id'));

        Livewire::actingAs($this->user)->test(Scan::class)
            ->assertSee('Item #2770')->assertSeeHtml('wire:click="add(')->assertDontSee('Sold / day')->assertDontSee('Min sold / day')
            ->call('add', self::ITEM)->assertHasNoErrors()->assertSee('Watching');
        $this->assertSame([Game::FOREVER], WatchlistItem::pluck('game')->all());
    }

    public function test_one_users_scans_never_price_another_users_items(): void
    {
        $this->addon([], prices: [$this->scan(0, 150), $this->scan(1, 150)], game: Game::FOREVER);
        $attacker = User::factory()->create();
        $this->ingestAs($attacker, [$this->scan(0, 1), $this->scan(1, 1), $this->scan(2, 1)]);

        $this->assertSame(150, (int) $this->stat()->floor, 'the attacker\'s newer, lower scan is not ours');
        $this->assertSame(1, (int) $this->stat(user: $attacker)->floor);
        $this->assertSame(intdiv(self::T + Utc::HOUR + 120, Utc::HOUR) * Utc::HOUR, Freshness::for($this->user, Game::FOREVER)->pricesAt);

        $this->seedItem(self::ITEM, 'Copper Ore');
        app(TradesService::class)->add($this->user, self::ITEM, 10, 1000, self::T, null, game: Game::FOREVER);
        $this->assertSame([150, 150], array_column(app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER)['daily'], 'median'));
    }

    public function test_scans_are_exported_and_deleted_with_the_account(): void
    {
        $this->seedItem(self::ITEM, 'Copper Ore');
        $this->addon([], prices: [$this->scan(0, 150, 40, auctions: 2)], game: Game::FOREVER);
        $other = User::factory()->create();
        $this->ingestAs($other, [$this->scan(0, 90)]);

        $zip = new \ZipArchive;
        $path = app(DataExportService::class)->build($this->user);
        $zip->open($path);
        $csv = $zip->getFromName('price_scans.csv');
        $zip->close();
        unlink($path);

        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $csv))));
        $this->assertSame('time,item,item_name,lowest_unit_price_copper,quantity,listings,region,game,realm,house,scanned_at', $lines[0]);
        $this->assertCount(2, $lines, 'only this user\'s scan');
        // A Forever scan never takes the retail catalog name; this user has no Forever name for it.
        $this->assertSame(['i:2770', '', '150', '40', '2', 'us', 'forever'], array_slice(str_getcsv($lines[1]), 1, 7));
        $this->assertNotSame('', str_getcsv($lines[1])[10], 'the scan time');

        $this->user->delete();

        $this->assertSame(1, DB::table('scan_prices')->count());
        $this->assertSame(1, DB::table('scan_stats')->count());
    }

    public function test_positions_use_the_scan_floor(): void
    {
        $this->seedItem(self::ITEM, 'Copper Ore');
        app(TradesService::class)->add($this->user, self::ITEM, 10, 1000, self::T, null, game: Game::FOREVER);

        $before = app(PositionsService::class)->forUser($this->user, Game::FOREVER);
        $this->assertNull($before->summary['stock_at_floor'], 'nothing priced yet');
        $this->assertNull($before->positions[0]->floor);

        $this->addon([], prices: [$this->scan(0, 200)], game: Game::FOREVER);

        $portfolio = app(PositionsService::class)->forUser($this->user, Game::FOREVER);
        $row = $portfolio->positions[0];

        $this->assertSame(200, $row->floor);
        $this->assertNotNull($row->valueAtFloor);
        $this->assertNotNull($portfolio->summary['unrealized']);
        $this->assertFalse($row->statsReady, 'one day of data is still collecting');
        $this->assertTrue(app(PositionsService::class)->forUser($this->user, game: Game::RETAIL)->isEmpty(), 'Retail is untouched');
    }

    public function test_the_item_page_charts_scans(): void
    {
        $this->seedItem(self::ITEM, 'Copper Ore');
        app(TradesService::class)->add($this->user, self::ITEM, 10, 1000, self::T, null, game: Game::FOREVER);
        $this->addon([], prices: [$this->scan(0, 150), $this->scan(2, 130), $this->scan(26, 170)], game: Game::FOREVER);

        $d = app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER);

        $this->assertSame([140, 170, 170], array_column($d['daily'], 'median'), 'a median per day, then the latest scan');
        $this->assertSame([130, 170, 170], array_column($d['daily'], 'min'));
    }

    public function test_an_items_window_ends_at_its_own_newest_scan(): void
    {
        $this->addon([], prices: [$this->scan(0, 150), $this->scan(40 * 24, 90, item: self::ITEM + 1)], game: Game::FOREVER);

        [$anchor, $rows] = ScanStatsService::window($this->user, Game::FOREVER, AuctionMarket::unknown(), [self::ITEM], 30);
        $hour = fn (int $t): int => intdiv($t, Utc::HOUR) * Utc::HOUR; // scans are kept per hour
        $this->assertSame($hour(self::T + 120), $anchor);
        $this->assertSame([150], $rows->map(fn ($r) => (int) $r->floor)->all());

        [$anchor] = ScanStatsService::window($this->user, Game::FOREVER, AuctionMarket::unknown(), null, 30);
        $this->assertSame($hour(self::T + 40 * Utc::DAY + 120), $anchor);
    }

    public function test_sparkline_chart_and_stats_share_the_daily_medians(): void
    {
        config(['ledger.prices.min_days' => 2]);
        $this->user->forceFill(['enabled_games' => 'retail,forever'])->save();
        $this->seedItem(self::ITEM, 'Copper Ore');
        app(TradesService::class)->add($this->user, self::ITEM, 10, 1000, self::T, null, game: Game::FOREVER);
        $this->addon([], prices: [
            $this->scan(0, 200), $this->scan(2, 100),
            $this->scan(24, 90), $this->scan(25, 130), $this->scan(26, 110),
            $this->scan(48, 80),
        ], game: Game::FOREVER);

        $daily = [150, 110, 80];
        $chart = array_column(array_filter(app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER)['daily'],
            fn (array $p) => ! isset($p['live'])), 'median');
        $this->actingAs($this->user)->post(route('game.switch'), ['game' => Game::FOREVER]);
        $spark = app(ScanService::class)->scan($this->user->fresh(), Game::FOREVER)[0]['spark'];
        $stat = $this->stat();

        $this->assertSame($daily, $chart);
        $this->assertSame($daily, $spark);
        $this->assertSame(110, (int) $stat->typical, 'median of the daily medians');
        $this->assertSame(3, (int) $stat->days_of_data);
    }

    public function test_the_header_shows_the_newest_scan(): void
    {
        $this->addon([], prices: [$this->scan(5, 150)], game: Game::FOREVER);

        $forever = Freshness::for($this->user, Game::FOREVER);
        $retail = Freshness::for($this->user, Game::RETAIL);

        $this->assertSame(intdiv(self::T + 5 * Utc::HOUR + 120, Utc::HOUR) * Utc::HOUR, $forever->pricesAt, 'the scan, cut to its hour');
        $this->assertTrue($forever->scans);
        $this->assertFalse($forever->pricesStale());
        $this->assertNull($retail->pricesAt, 'Retail still reads fetch runs');
    }

    public function test_pruning_drops_old_scans_only(): void
    {
        $now = time();
        $row = ['user_id' => $this->user->id, 'region' => 'us', 'game' => 'forever', 'item_id' => 1, 'floor' => 5, 'quantity' => 5, 'num_auctions' => 1];
        DB::table('scan_prices')->insert([
            $row + ['taken_at' => Utc::sql($now - 100 * Utc::DAY), 'scanned_at' => Utc::sql($now - 100 * Utc::DAY)],
            $row + ['taken_at' => Utc::sql($now - Utc::DAY), 'scanned_at' => Utc::sql($now - Utc::DAY)],
        ]);

        $this->assertSame(1, app(PricePruner::class)->prune()['scans']);
        $this->assertSame(1, DB::table('scan_prices')->count());
    }

    public function test_stats_drop_items_with_no_scan_left_in_the_window(): void
    {
        $this->addon([], prices: [$this->scan(0, 150), $this->scan(0, 90, 10, 2771)], game: Game::FOREVER);
        $this->assertSame(2, DB::table('scan_stats')->count());

        DB::table('scan_prices')->where('item_id', 2771)->delete();
        app(ScanStatsService::class)->recompute($this->user, Game::FOREVER);

        $this->assertSame([self::ITEM], DB::table('scan_stats')->pluck('item_id')->map(fn ($i) => (int) $i)->all());
    }
}
