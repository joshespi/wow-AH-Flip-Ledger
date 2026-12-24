<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\AddonFeedService;
use App\Services\Freshness;
use App\Services\HomeMarketService;
use App\Services\ItemDetailService;
use App\Services\ItemMarketsService;
use App\Services\PositionsService;
use App\Services\ScanService;
use App\Services\ScanStatsService;
use App\Services\TradesService;
use App\Services\UploadService;
use App\Support\AuctionMarket;
use App\Support\Game;
use App\Support\MarketHome;
use App\Support\MarketScope;
use App\Support\MarketStats;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\TestCase;

/** Prices per market (realm + auction house), the home market and the house on log rows. */
class AuctionMarketsTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;

    private const ITEM = 2770;

    private const HOUR = self::T - self::T % Utc::HOUR;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        config(['ledger.prices.scan_days' => 100000, 'ledger.prices.min_days' => 1]);
    }

    /** @param  list<array{string, int, int}>  $scans  [market key, hours after HOUR, floor] of ITEM */
    private function scans(array $scans, ?User $user = null, int $item = self::ITEM, string $game = Game::FOREVER): void
    {
        $rows = array_map(function (array $s) use ($item): array {
            [$realm, $house] = explode('|', $s[0]);

            return ['time' => (string) (self::HOUR + $s[1] * Utc::HOUR + 60), 'item' => (string) $item, 'floor' => (string) $s[2],
                'quantity' => '10', 'auctions' => '1', 'realm' => $realm, 'house' => $house];
        }, $scans);

        $svc = new ScanStatsService;
        $svc->store($user ?? $this->user, $game, $rows);
        $svc->recompute($user ?? $this->user, $game);
    }

    private function home(?User $user = null, string $game = Game::FOREVER): string
    {
        return MarketHome::for($user ?? $this->user, $game)->key();
    }

    private function setHome(mixed $home): void
    {
        $this->user->forceFill(['home_markets' => $home])->save();
    }

    /** @return list<string> */
    private function optionKeys(?User $user = null, string $game = Game::FOREVER): array
    {
        return array_map(fn (AuctionMarket $m) => $m->key(), MarketHome::options($user ?? $this->user, $game));
    }

    // ---- ingest ----

    public function test_two_markets_in_one_hour_stay_apart_in_every_reader(): void
    {
        app(TradesService::class)->add($this->user, self::ITEM, 10, 1000, self::T, null, game: Game::FOREVER);
        $this->addon([], game: Game::FOREVER, markets: ['Area52|h', 'Area52|a'], buckets: [
            self::HOUR.'|1' => [self::ITEM => '5|100|20|3'],
            self::HOUR.'|2' => [self::ITEM => '9|900|7|1'],
            self::HOUR => [self::ITEM => '7|500|8|2'],
        ]);

        $floors = fn (string $table) => DB::table($table)->orderBy('floor')->get()->map(fn ($r) => [$r->realm, $r->house, (int) $r->floor])->all();
        $expected = [['Area52', 'h', 100], ['', '', 500], ['Area52', 'a', 900]];
        $this->assertSame($expected, $floors('scan_prices'));
        $this->assertSame($expected, $floors('scan_stats'));

        foreach (['Area52|h' => 100, 'Area52|a' => 900, '|' => 500] as $home => $floor) {
            $this->setHome([Game::FOREVER => $home]);
            $user = $this->user->fresh();

            $this->assertSame($floor, (int) MarketStats::forItems($user, Game::FOREVER, [self::ITEM])[self::ITEM]->floor);
            $this->assertSame($floor, app(PositionsService::class)->forUser($user, Game::FOREVER)->open()[0]->floor);
            $this->assertSame($floor, app(AddonFeedService::class)->forUser($user, Game::FOREVER)['positions'][0]['floor']);

            $scan = app(ScanService::class)->scan($user, Game::FOREVER);
            $this->assertCount(1, $scan);
            $this->assertSame([$floor, [$floor]], [$scan[0]['floor'], $scan[0]['spark']]);

            $item = app(ItemDetailService::class)->forUser($user, self::ITEM, Game::FOREVER);
            $this->assertSame($floor, $item['market']['floor']);
            $this->assertSame([$floor, $floor], array_column($item['daily'], 'median'));
        }
    }

    public function test_the_newest_scan_of_an_hour_wins_per_market(): void
    {
        $markets = ['Area52|h', 'Area52|a'];
        $file = fn (string $h, string $a) => $this->addon([], game: Game::FOREVER, markets: $markets, buckets: [
            self::HOUR.'|1' => [self::ITEM => $h], self::HOUR.'|2' => [self::ITEM => $a]]);
        $floors = fn () => DB::table('scan_prices')->orderBy('house')->pluck('floor')->map(intval(...))->all();

        $file('100|10|5|1', '100|20|5|1');
        $file('200|11|5|1', '50|21|5|1');
        $this->assertSame([20, 11], $floors(), 'a newer one replaces, an older one does not');
        $this->assertSame([20, 11], DB::table('scan_stats')->orderBy('house')->pluck('floor')->map(intval(...))->all());
    }

    public function test_an_old_file_stores_the_unknown_market_and_house(): void
    {
        $this->addon([AddonFile::buy(self::T, self::ITEM, 5, 500)], game: Game::FOREVER, prices: [self::T.'|'.self::ITEM.'|100|20|3']);

        foreach (['scan_prices', 'scan_stats'] as $table) {
            $this->assertSame(['', ''], [DB::table($table)->sole()->realm, DB::table($table)->sole()->house]);
        }
        $this->assertSame('', DB::table('tsm_buy_candidates')->sole()->house);
        $this->assertSame('|', $this->home());
    }

    /** @return list<string> one record of each kind */
    private function records(string $house): array
    {
        $tail = $house === '' ? '' : '|'.$house;

        return [
            AddonFile::buy(self::T, self::ITEM, 5, 500, house: $house),
            AddonFile::sale(self::T + 10, self::ITEM, 2, 400, house: $house),
            'expired|'.(self::T + 20).'|Area52|'.self::ITEM.'|1'.$tail,
            'cancelled|'.(self::T + 30).'|Area52|'.self::ITEM.'|1'.$tail,
            'deposit|'.(self::T + 40).'|Area52|'.self::ITEM.'|1|50'.$tail,
        ];
    }

    private const HOUSE_TABLES = ['tsm_buy_candidates', 'tsm_sales', 'tsm_expired', 'tsm_cancelled', 'ah_deposits'];

    public function test_every_log_table_keeps_the_house_and_a_resent_row_changes_nothing(): void
    {
        $houses = fn (): array => array_map(fn (string $t) => DB::table($t)->pluck('house')->all(), self::HOUSE_TABLES);

        $this->addon($this->records('h'), game: Game::FOREVER);
        $this->assertSame(array_fill(0, 5, ['h']), $houses());

        $this->addon($this->records(''), game: Game::FOREVER);
        $this->addon($this->records('a'), game: Game::FOREVER);
        $this->assertSame(array_fill(0, 5, ['h']), $houses());
    }

    public function test_a_house_added_later_makes_no_new_rows(): void
    {
        $houses = fn (): array => array_map(fn (string $t) => DB::table($t)->pluck('house')->all(), self::HOUSE_TABLES);

        $this->addon($this->records(''), game: Game::FOREVER);
        $upload = $this->addon($this->records('h'), game: Game::FOREVER);

        $this->assertSame(array_fill(0, 5, ['']), $houses());
        $this->assertSame([1, 0], [$upload->counts['sales']['seen'], $upload->counts['sales']['new']]);
    }

    public function test_retail_and_tsm_rows_have_no_house(): void
    {
        $this->addon($this->records('h'));
        $this->tsm([['i:'.self::ITEM, 1, 100, self::T - self::DAY, 'Auction']], game: Game::CLASSIC);

        foreach (self::HOUSE_TABLES as $table) {
            $this->assertSame(['' => 1], DB::table($table)->inGame(Game::RETAIL)->pluck('house')->countBy()->all(), $table);
        }
        $this->assertSame([''], DB::table('tsm_sales')->inGame(Game::CLASSIC)->pluck('house')->all());
    }

    public function test_undo_leaves_scans(): void
    {
        $upload = $this->addon($this->records('h'), game: Game::FOREVER, markets: ['Area52|h'], buckets: [self::HOUR.'|1' => [self::ITEM => '5|100|20|3']]);
        $this->assertSame(Upload::STATUS_OK, $upload->status);

        app(UploadService::class)->undo($this->user, $upload->id, false);

        $this->assertSame(0, $this->rowsOf('tsm_sales') + $this->rowsOf('ah_deposits'));
        $this->assertSame([1, 1], [$this->rowsOf('scan_prices'), $this->rowsOf('scan_stats')]);
    }

    // ---- realm spelling ----

    public function test_a_realm_keeps_its_stored_spelling(): void
    {
        $this->scans([['Área52|h', 0, 100]]);
        $this->scans([['AREA52|h', 0, 90], ['area52|h', 1, 80], ['area52|a', 1, 70]]);

        $this->assertSame(['Área52'], DB::table('scan_prices')->distinct()->pluck('realm')->all());
        $this->assertSame([['a', 70], ['h', 80]], DB::table('scan_stats')->orderBy('house')->get()->map(fn ($r) => [$r->house, (int) $r->floor])->all());
        $this->assertSame(2, DB::table('scan_prices')->where('house', 'h')->count(), 'the same hour is one row');
    }

    public function test_two_spellings_in_one_file_are_one_market(): void
    {
        $this->scans([['area52|h', 0, 100], ['Area52|h', 0, 90], ['Area52|h', 1, 80]]);

        $this->assertSame(['area52', 'area52'], DB::table('scan_prices')->pluck('realm')->all());
        $this->assertSame(80, (int) DB::table('scan_stats')->sole()->floor);
    }

    public function test_the_home_markets_spelling_is_kept_when_its_scans_are_gone(): void
    {
        $this->setHome([Game::FOREVER => 'Area52|h']);
        $this->scans([['AREA52|h', 0, 100]]);

        $this->assertSame('Area52', DB::table('scan_prices')->sole()->realm);
        $this->assertSame(100, (int) MarketStats::forItems($this->user, Game::FOREVER, [self::ITEM])[self::ITEM]->floor);
    }

    // ---- home market ----

    public function test_home_falls_back_to_the_newest_scan(): void
    {
        $this->assertSame('|', $this->home(), 'no scans');

        $this->scans([['|', 0, 1], ['Dalaran|h', 0, 1], ['Area52|n', 0, 1], ['Area52|h', 0, 1]]);
        $this->assertSame('Area52|h', $this->home(), 'a tie: known first, then realm and house');

        $this->scans([['Dalaran|h', 1, 1]]);
        $this->assertSame('Dalaran|h', $this->home());

        $this->scans([['|', 2, 1]]);
        $this->assertSame('|', $this->home(), 'the unknown market when it is the newest');
        $this->assertSame(['Area52|h', 'Area52|n', 'Dalaran|h', '|'], $this->optionKeys());
    }

    public function test_home_is_the_last_scanned_of_two_markets_in_one_hour(): void
    {
        $row = fn (string $house, int $minute): array => ['time' => (string) (self::HOUR + $minute * 60), 'item' => (string) self::ITEM,
            'floor' => '5', 'quantity' => '10', 'auctions' => '1', 'realm' => 'Area52', 'house' => $house];
        $svc = new ScanStatsService;
        $svc->store($this->user, Game::FOREVER, [$row('a', 5), $row('n', 50), $row('h', 20)]);
        $svc->recompute($this->user, Game::FOREVER);

        $this->assertSame('Area52|n', $this->home());
        $this->assertSame('Area52|n', MarketHome::choices($this->user, Game::FOREVER)['home']->key());
    }

    public function test_stats_left_after_a_prune_still_name_the_market(): void
    {
        $this->scans([['Area52|h', 0, 100]]);
        DB::table('scan_prices')->delete();

        $this->assertSame('Area52|h', $this->home());
        $this->assertArrayHasKey(self::ITEM, MarketStats::forItems($this->user, Game::FOREVER, [self::ITEM]));
    }

    public function test_a_stored_home_wins_even_without_scans(): void
    {
        $this->scans([['Area52|h', 0, 100]]);
        $this->setHome([Game::FOREVER => 'Dalaran|n']);

        $this->assertSame('Dalaran|n', $this->home());
        $this->assertSame(['Area52|h', 'Dalaran|n'], $this->optionKeys());
        $this->assertSame([], MarketStats::forItems($this->user, Game::FOREVER, [self::ITEM]));
        $this->assertSame('|', $this->home(game: Game::CLASSIC), 'per game');
    }

    /** @return array<string, array{mixed}> */
    public static function badHomes(): array
    {
        return ['garbage' => [[Game::FOREVER => 'nope']], 'bad house' => [[Game::FOREVER => 'Area52|x']], 'empty' => [[Game::FOREVER => '']],
            'not a string' => [[Game::FOREVER => ['Area52|a']]], 'not a map' => ['Area52|a']];
    }

    #[DataProvider('badHomes')]
    public function test_a_stored_home_that_does_not_parse_is_ignored(mixed $home): void
    {
        $this->scans([['Area52|h', 0, 100]]);
        $this->setHome($home);

        $this->assertSame('Area52|h', $this->home($this->user->fresh()));
        $this->assertSame(['Area52|h'], $this->optionKeys());
    }

    public function test_retail_is_one_market_without_a_query(): void
    {
        $this->setHome([Game::RETAIL => 'Area52|h']);
        DB::enableQueryLog();

        $this->assertSame('|', $this->home(game: Game::RETAIL));
        $this->assertSame([], $this->optionKeys(game: Game::RETAIL));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_saving_and_clearing_the_home_market(): void
    {
        $this->scans([['Area52|h', 0, 100], ['Area52|a', 1, 90]]);
        $this->scans([['Dalaran|a', 0, 100]], game: Game::CLASSIC);
        $svc = app(HomeMarketService::class);

        $svc->set($this->user, Game::FOREVER, 'Area52|h');
        $svc->set($this->user, Game::CLASSIC, 'Dalaran|a');
        $this->assertSame('Area52|h', $this->home(), 'at once, in the same process');
        $this->assertSame([Game::FOREVER => 'Area52|h', Game::CLASSIC => 'Dalaran|a'], $this->user->fresh()->home_markets);

        $svc->set($this->user, Game::FOREVER, null);
        $svc->set($this->user, Game::CLASSIC, null);
        $this->assertSame('Area52|a', $this->home());
        $this->assertNull($this->user->fresh()->home_markets);
    }

    public function test_only_a_scanned_market_of_a_game_with_houses_can_be_saved(): void
    {
        $this->scans([['Area52|h', 0, 100]]);
        $this->scans([['Dalaran|h', 0, 100]], User::factory()->create());

        foreach ([[Game::FOREVER, 'Dalaran|h'], [Game::FOREVER, 'junk'], [Game::FOREVER, ''], [Game::RETAIL, '|'], [Game::RETAIL, null], ['bogus', null]] as [$game, $market]) {
            try {
                app(HomeMarketService::class)->set($this->user, $game, $market);
                $this->fail("{$game} {$market} was accepted");
            } catch (\InvalidArgumentException) {
                $this->assertNull($this->user->fresh()->home_markets);
            }
        }
    }

    public function test_a_read_only_account_cannot_save_one(): void
    {
        $this->scans([['Area52|h', 0, 100]]);
        $this->user->forceFill(['is_demo' => true])->save();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('read-only');
        app(HomeMarketService::class)->set($this->user, Game::FOREVER, 'Area52|h');
    }

    public function test_another_users_markets_are_invisible(): void
    {
        $other = User::factory()->create();
        $this->scans([['Area52|h', 5, 100]], $other);
        $other->forceFill(['home_markets' => [Game::FOREVER => 'Area52|h']])->save();

        $this->assertSame(['|', []], [$this->home(), $this->optionKeys()]);
        $this->assertSame([], app(ItemMarketsService::class)->forItem($this->user, Game::FOREVER, self::ITEM));
        $this->assertSame(0, MarketStats::scans($this->user, Game::FOREVER, MarketScope::All)->count());
        $this->assertNull(Freshness::for($this->user, Game::FOREVER)->pricesAt);
    }

    // ---- all markets, freshness ----

    public function test_an_items_markets_side_by_side(): void
    {
        $this->scans([['Area52|h', 0, 100], ['Area52|h', 1, 200], ['Area52|h', 30, 300], ['Area52|a', 2, 50], ['|', 3, 10], ['Dalaran|h', -70 * 24, 7]]);
        $this->scans([['Dalaran|h', 0, 999]], item: 1); // moves that market's anchor: ITEM leaves its window
        $this->setHome([Game::FOREVER => 'Area52|h']);

        $rows = app(ItemMarketsService::class)->forItem($this->user, Game::FOREVER, self::ITEM);

        $this->assertSame(['Area52|h', 'Area52|a', 'Dalaran|h', '|'], array_map(fn (array $r) => $r['market']->key(), $rows));
        $this->assertSame([true, false, false, false], array_column($rows, 'home'));
        $this->assertSame([300, 50, null, 10], array_map(fn (array $r) => $r['stat'] === null ? null : (int) $r['stat']->floor, $rows));
        $this->assertSame([[150, 300], [50], [7], [10]], array_map(fn (array $r) => array_column($r['daily'], 'median'), $rows));
        $this->assertSame([], app(ItemMarketsService::class)->forItem($this->user, Game::RETAIL, self::ITEM));
    }

    public function test_freshness_is_the_home_markets(): void
    {
        $this->scans([['Area52|h', 0, 100], ['Area52|a', 5, 100]]);
        $this->setHome([Game::FOREVER => 'Area52|h']);
        $this->user->forceFill(['enabled_games' => 'forever'])->save();

        $fresh = Freshness::for($this->user, Game::FOREVER);
        $this->assertSame([self::HOUR, 'Area52 · Horde'], [$fresh->pricesAt, $fresh->marketLabel()]);
        $this->assertNull(Freshness::for($this->user, Game::RETAIL)->marketLabel());
        $this->assertNull(Freshness::for($this->user, Game::CLASSIC)->marketLabel(), 'the unknown market is not named');

        $this->actingAs($this->user)->get(route('dashboard'))->assertOk()->assertSee('Area52 · Horde');
    }
}
