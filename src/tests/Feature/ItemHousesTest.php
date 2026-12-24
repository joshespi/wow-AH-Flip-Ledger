<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ItemDetailService;
use App\Services\ScanStatsService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** The item page of a game with auction houses: every market compared, and the house of each row. */
class ItemHousesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;
    use SeedsUserRows;

    private const ITEM = 2770;

    private const DAY0 = 1_791_763_200; // 2026-10-12 00:00 UTC

    private const HOME = 'Area52|h';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ledger.prices.scan_days' => 100000, 'ledger.prices.min_days' => 3]);
        $this->user = $this->player();
    }

    private function player(): User
    {
        $user = $this->utcUser();
        $user->forceFill(['enabled_games' => 'forever', 'home_markets' => [Game::FOREVER => self::HOME]])->save();

        return $user;
    }

    /** @param  array<string, array<int, int>>  $markets  market key => [day => floor] */
    private function scans(array $markets, ?User $user = null, int $item = self::ITEM): void
    {
        $rows = [];

        foreach ($markets as $key => $days) {
            [$realm, $house] = explode('|', $key);

            foreach ($days as $day => $floor) {
                $rows[] = ['time' => (string) (self::DAY0 + $day * Utc::DAY + 15 * Utc::HOUR), 'item' => (string) $item, 'floor' => (string) $floor,
                    'quantity' => '10', 'auctions' => '1', 'realm' => $realm, 'house' => $house];
            }
        }

        $svc = new ScanStatsService;
        $svc->store($user ?? $this->user, Game::FOREVER, $rows);
        $svc->recompute($user ?? $this->user, Game::FOREVER);
    }

    private function page(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->get(route('items.show', self::ITEM));
    }

    public function test_markets_are_compared_each_with_its_own_history(): void
    {
        $this->scans([self::HOME => [4 => 400], 'Area52|a' => [0 => 100, 1 => 110, 2 => 120, 3 => 130], '|' => [2 => 50]]);

        $d = app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER);
        $this->assertSame([self::HOME, 'Area52|a', '|'], array_map(fn (array $m) => $m['market']->key(), $d['markets']));
        $this->assertSame([400, 130, 50], array_map(fn (array $m) => $m['stats']['floor'], $d['markets']));
        $this->assertSame([false, true, false], array_map(fn (array $m) => $m['stats']['ready'], $d['markets']));
        $this->assertNull($d['markets'][0]['stats']['typical']);
        $this->assertNotNull($d['markets'][1]['stats']['typical']);
        $this->assertSame([$d['market'], $d['daily']], [$d['markets'][0]['stats'], $d['markets'][0]['daily']], 'the single numbers are the home market\'s');

        $page = $this->page()->assertOk()
            ->assertSeeInOrder(['By auction house', 'Area52 · Horde', 'Home', 'collecting data (1/3)', '2026-10-16 15:00', 'Area52 · Alliance', '2026-10-15 15:00', 'Unknown (older scans)', '2026-10-14 15:00', 'Price history'])
            ->assertSee('You have no buys, sales or listings for this item.');

        $chart = $page->viewData('chart');
        $this->assertSame('Daily median floor (Area52 · Horde)', $chart['labels']['median']);
        $this->assertSame([400, 400], array_column($chart['daily'], 'median'));
        $this->assertTrue($chart['daily'][1]['live']);
        $this->assertSame(['Area52 · Alliance', 'Unknown'], array_column($chart['markets'], 'label'));
        $this->assertSame([[self::DAY0 + 12 * Utc::HOUR, 100], [self::DAY0 + 3 * Utc::DAY + 15 * Utc::HOUR, 130]], [$chart['markets'][0]['points'][0], $chart['markets'][0]['points'][4]]);
        $this->assertNotSame($chart['markets'][0]['shape'], $chart['markets'][1]['shape']);
        $this->assertNotSame($chart['markets'][0]['dash'], $chart['markets'][1]['dash']);
    }

    public function test_a_market_with_a_daily_series_but_no_stats(): void
    {
        $this->scans([self::HOME => [1 => 400], 'Dalaran|h' => [0 => 7]]);
        $this->scans(['Dalaran|h' => [65 => 999]], item: 1); // moves that market's anchor: ITEM leaves its stats window

        $d = app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER);
        $this->assertNull($d['markets'][1]['stats']);
        $this->assertSame([7], array_column($d['markets'][1]['daily'], 'median'));

        $this->page()->assertOk()->assertSeeInOrder(['Dalaran · Horde', '2026-10-12', 'A dash means']);
    }

    public function test_an_item_known_only_outside_the_home_market_opens(): void
    {
        $this->scans(['Area52|n' => [0 => 70]]);

        $page = $this->page()->assertOk()->assertSeeInOrder(['No price yet.', 'By auction house', 'Area52 · Neutral'])->assertDontSee('Nothing to chart yet.');
        $chart = $page->viewData('chart');
        $this->assertSame([], $chart['daily']);
        $this->assertSame(['Area52 · Neutral'], array_column($chart['markets'], 'label'));
    }

    public function test_only_the_unknown_market_shows_no_table(): void
    {
        $this->user->forceFill(['home_markets' => null])->save();
        $this->scans(['|' => [0 => 70]]);

        $page = $this->page()->assertOk()->assertDontSee('By auction house');
        $this->assertSame([], $page->viewData('chart')['markets']);
        $this->assertSame('Daily median floor', $page->viewData('chart')['labels']['median']);
    }

    public function test_another_users_markets_neither_open_the_item_nor_show(): void
    {
        $other = $this->player();
        $this->scans([self::HOME => [0 => 100], 'Secret|a' => [0 => 5]], $other);
        $this->page()->assertNotFound();
        $this->assertNull(app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER));

        $this->scans([self::HOME => [0 => 200]]);
        $this->page()->assertOk()->assertDontSee('Secret');
        $this->page($other)->assertOk()->assertSee('Secret · Alliance');
    }

    public function test_timeline_rows_name_a_known_house(): void
    {
        $t = self::DAY0;
        $this->seedBuy($this->user, self::ITEM, 10, 1_000, $t, Game::FOREVER, ['house' => 'h']);
        $this->seedSale($this->user, self::ITEM, 1, 200, $t + 10, Game::FOREVER, house: 'a');
        $this->seedExpired($this->user, self::ITEM, $t + 20, Game::FOREVER, house: 'n');
        DB::table('tsm_cancelled')->insert(['user_id' => $this->user->id, 'game' => Game::FOREVER, 'realm' => 'R', 'item_id' => self::ITEM, 'qty' => 1,
            'at' => Utc::sql($t + 30), 'dedupe_key' => sha1('cancel'), 'house' => 'a']);
        $this->seedDeposit($this->user, self::ITEM, 5, $t + 40, Game::FOREVER, 'n');
        $this->seedSale($this->user, self::ITEM, 1, 200, $t + 50, Game::FOREVER);
        $this->seedBuy($this->user, self::ITEM, 1, 0, $t + 60, Game::FOREVER, ['side' => 'writeoff']);

        $rows = app(ItemDetailService::class)->forUser($this->user, self::ITEM, Game::FOREVER)['timeline'];
        $this->assertSame([['writeoff', ''], ['sale', ''], ['deposit', 'n'], ['cancelled', 'a'], ['expired', 'n'], ['sale', 'a'], ['buy', 'h']],
            array_map(fn (array $r) => [$r['kind'], $r['house']], $rows));

        $this->page()->assertOk()->assertSeeInOrder(['Deposit lost', 'Neutral', 'Cancelled', 'Alliance', 'Expired', 'Neutral', 'Sold', 'Alliance', 'Bought', 'Horde']);
    }

    public function test_retail_is_unchanged(): void
    {
        $retail = $this->utcUser();
        $this->seedItem(self::ITEM, 'Copper Ore');
        $this->seedDaily(self::ITEM, '2026-10-12', 500);
        $this->seedBuy($retail, self::ITEM, 10, 1_000, self::DAY0);

        $page = $this->page($retail)->assertOk()->assertDontSee('By auction house')->assertDontSee('other auction houses');
        $this->assertSame([], $page->viewData('chart')['markets']);
        $this->assertSame('Daily median floor', $page->viewData('chart')['labels']['median']);
        $this->assertSame([500], array_column($page->viewData('chart')['daily'], 'median'));
    }
}
