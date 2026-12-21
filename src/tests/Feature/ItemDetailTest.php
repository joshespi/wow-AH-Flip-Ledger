<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ItemDetailService;
use App\Services\PositionsService;
use App\Services\TradesService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class ItemDetailTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;
    use SeedsUserRows;

    private const T = 1_791_823_860; // 2026-10-12 16:51 UTC

    private function user(): User
    {
        $this->seedItem(100, 'Practically Pork');

        return $this->utcUser();
    }

    private function sale(User $user, int $at, int $qty, int $unit, int $item = 100): void
    {
        $this->seedSale($user, $item, $qty, $unit, $at);
    }

    private function listing(string $table, User $user, int $at, int $qty): void
    {
        DB::table($table)->insert([
            'user_id' => $user->id, 'realm' => 'R', 'item_id' => 100, 'qty' => $qty,
            'at' => Utc::sql($at), 'dedupe_key' => sha1("$table$at$qty"),
        ]);
    }

    public function test_timeline_and_running_position_match_the_ledger(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);          // 1000/unit
        $trades->add($user, 100, 100, 200_000, self::T + 100, null, game: Game::RETAIL);    // 2000/unit -> avg 1500
        $this->sale($user, self::T - 50, 10, 999);                      // before first buy: untracked
        $this->sale($user, self::T + 200, 50, 2000);                    // sells 50 @ avg 1500
        $this->sale($user, self::T + 300, 400, 2000);                   // only 150 held: 250 own stock
        $this->listing('tsm_expired', $user, self::T + 250, 5);
        $this->listing('tsm_cancelled', $user, self::T + 260, 7);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        // Newest first.
        $this->assertSame(['sale', 'cancelled', 'expired', 'sale', 'buy', 'buy', 'sale'], array_column($d['timeline'], 'kind'));
        $this->assertSame(7, $d['timeline_total']);
        $this->assertSame([75_000, null, null, 25_000, null, null, null], array_column($d['timeline'], 'pnl'));
    }

    public function test_position_agrees_with_the_ledger_service(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $trades->add($user, 100, 100, 200_000, self::T + 100, null, game: Game::RETAIL);
        $this->sale($user, self::T - 50, 10, 999);
        $this->sale($user, self::T + 200, 50, 2000);
        $this->sale($user, self::T + 300, 400, 2000);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $row = collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);

        $this->assertSame($row->held, $d['position']['held']);
        $this->assertSame($row->realized, $d['position']['realized']);
        $this->assertSame(100_000, $d['position']['realized']);
        $this->assertSame(0, $d['position']['held']);
        $this->assertSame(250, $d['position']['own_qty']);

        // Oldest first: the sale before the first buy is not in the ledger.
        $this->assertSame([false, true, true, true, true], array_column(array_reverse($d['timeline']), 'tracked'));
    }

    public function test_same_second_sales_replay_in_the_ledgers_order(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 10, 10_000, self::T, null, game: Game::RETAIL);
        // Together they exceed what is held; inserted larger first, the ledger takes the smaller first.
        $this->sale($user, self::T + 100, 8, 2000);
        $this->sale($user, self::T + 100, 4, 1000);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $row = collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);

        $this->assertSame(0, $row->held);
        $this->assertSame($row->held, $d['position']['held']);
        $this->assertSame($row->realized, $d['position']['realized']);
        $this->assertSame(2, $d['position']['own_qty']);
    }

    public function test_adjustments_agree_with_the_ledger_service(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $this->sale($user, self::T + 200, 40, 2000);
        $trades->adjust($user, 100, 30, self::T + 300, null, game: Game::RETAIL);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $row = collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);

        $this->assertSame(30, $row->held);
        $this->assertSame($row->held, $d['position']['held']);
        $this->assertSame($row->realized, $d['position']['realized']);
        $this->assertSame(['adjust', 'sale', 'buy'], array_column($d['timeline'], 'kind'));
        $this->assertSame([100, 60, 30], array_column($d['steps'], 'held'));
    }

    public function test_write_offs_agree_with_the_ledger_service(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $this->sale($user, self::T + 200, 40, 2000);
        $trades->correctHeld($user, 100, 30, 'writeoff', null, game: Game::RETAIL);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $row = collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);

        $this->assertSame(30, $row->held);
        $this->assertSame(40_000 - 30_000, $row->realized);
        $this->assertSame($row->realized, $d['position']['realized']);
        $this->assertSame($row->held, $d['position']['held']);
        $this->assertSame(['writeoff', 'sale', 'buy'], array_column($d['timeline'], 'kind'));
        $this->assertSame(-30_000, $d['timeline'][0]['pnl']);
    }

    public function test_steps_follow_each_buy_and_sale(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $trades->add($user, 100, 100, 200_000, self::T + 100, null, game: Game::RETAIL);
        $this->sale($user, self::T + 200, 50, 2000);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame([100, 200, 150], array_column($d['steps'], 'held'));
        $this->assertEqualsWithDelta(1500.0, $d['steps'][1]['avg'], 0.001);
        $this->assertEqualsWithDelta(1500.0, $d['steps'][2]['avg'], 0.001);
        $this->assertSame(25_000, $d['position']['realized']);
        $this->assertSame(150, $d['position']['held']);
    }

    public function test_market_numbers_are_gated_and_the_series_is_built(): void
    {
        $user = $this->user();
        $this->seedStats([100 => ['floor' => 700, 'recent' => 800, 'typical' => 1000, 'hist60' => 900, 'sold' => 40, 'days' => 5]]);

        foreach ([['2026-10-10', 900, 800], ['2026-10-11', 950, 850]] as [$day, $median, $min]) {
            $this->seedDaily(100, $day, $median, $min, samples: 24);
        }

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame(700, $d['market']['floor']);
        $this->assertFalse($d['market']['ready']);
        $this->assertNull($d['market']['typical']);
        $this->assertNull($d['market']['sold']);
        $this->assertSame([900, 950, 700], array_column($d['daily'], 'median'));
    }

    public function test_unknown_item_is_a_404_and_priced_item_is_not(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get('/items/555')->assertNotFound();
        $this->get('/items/abc')->assertNotFound();
        $this->get('/items/100')->assertOk()->assertSee('Practically Pork');
    }

    public function test_page_shows_the_users_own_history_only(): void
    {
        $user = $this->user();
        $other = User::factory()->create();
        app(TradesService::class)->add($user, 100, 5, 5000, self::T, null, game: Game::RETAIL);
        $this->sale($other, self::T + 10, 7, 4321);
        $this->listing('tsm_expired', $other, self::T + 20, 3);

        $this->actingAs($user)->get('/items/100')->assertOk()->assertSee('Bought')->assertDontSee('Expired')->assertDontSee('Sold');
    }

    public function test_page_renders_with_a_full_history_and_prices(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $this->sale($user, self::T + 200, 50, 2000);
        $this->listing('tsm_cancelled', $user, self::T + 260, 7);
        $this->seedStats([100 => ['floor' => 700, 'recent' => 800, 'typical' => 1000, 'hist60' => 900, 'sold' => 40, 'days' => 20]]);

        $this->actingAs($user)->get('/items/100')->assertOk()->assertSee('Price history')->assertSee('Cancelled')->assertSee('itemChart', false);
    }

    public function test_other_screens_link_to_the_item(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 5, 5000, self::T, null, game: Game::RETAIL);

        $this->actingAs($user)->get('/trades')->assertSee(route('items.show', 100), false);
        $this->get('/positions')->assertSee(route('items.show', 100), false);
    }

    public function test_a_lost_deposit_is_a_loss_row_and_agrees_with_the_ledger(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $this->sale($user, self::T + 200, 50, 2000);
        DB::table('ah_deposits')->insert([
            ['user_id' => $user->id, 'realm' => 'R', 'item_id' => 100, 'qty' => 10, 'lost_copper' => 1500, 'at' => Utc::sql(self::T + 300), 'dedupe_key' => sha1('a')],
            ['user_id' => $user->id, 'realm' => 'R', 'item_id' => 100, 'qty' => 10, 'lost_copper' => 999, 'at' => Utc::sql(self::T - 10), 'dedupe_key' => sha1('b')],
        ]);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $row = collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);

        $this->assertSame(['deposit', 'sale', 'buy', 'deposit'], array_column($d['timeline'], 'kind'));
        $this->assertSame([-1500, 50_000, null, null], array_column($d['timeline'], 'pnl'));
        $this->assertFalse($d['timeline'][3]['tracked'], 'before the first buy');
        $this->assertSame($row->realized, $d['position']['realized']);
        $this->assertSame(48_500, $d['position']['realized']);
    }

    public function test_sale_range_comes_from_the_stored_sales(): void
    {
        $user = $this->user();
        $this->sale($user, self::T, 10, 1000);
        $this->sale($user, self::T + 10, 30, 2000);
        $this->sale($user, self::T + 20, 7, 500);

        $rows = DB::table('tsm_sales')->ownedBy($user)->where('item_id', 100)->get();
        $units = (int) $rows->sum('qty');
        $net = (int) $rows->sum(fn ($r) => $r->qty * $r->unit_price_copper); // stored after the cut

        $r = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL)['sale_range'];

        $this->assertSame((int) $rows->max('unit_price_copper'), $r['high']);
        $this->assertSame((int) $rows->min('unit_price_copper'), $r['low']);
        $this->assertSame(intdiv($net, $units), $r['avg']);
        $this->assertArrayNotHasKey('avg_net', $r, 'stored prices are already net; no second cut');
        $this->assertSame([2000, 500], [$r['high'], $r['low']]);

        $this->actingAs($user)->get('/items/100')->assertOk()->assertSee('Highest sale')->assertSee('after the AH cut');
    }

    public function test_no_sales_means_no_range(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 10, 10_000, self::T, null, game: Game::RETAIL);

        $this->assertNull(app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL)['sale_range']);
        $this->actingAs($user)->get('/items/100')->assertOk()->assertDontSee('Highest sale');
    }

    public function test_expired_count_is_since_the_last_sale(): void
    {
        $user = $this->user();
        $this->listing('tsm_expired', $user, self::T - 100, 50);
        $this->listing('tsm_expired', $user, self::T - 50, 50);
        $this->sale($user, self::T, 5, 1000);
        $this->listing('tsm_expired', $user, self::T + 100, 900);
        $this->listing('tsm_expired', $user, self::T + 200, 1);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame(['count' => 2, 'sold' => true], $d['expired_after_sale']);
        $this->actingAs($user)->get('/items/100')->assertOk()->assertSee('Expired since last sale');
    }

    public function test_expired_never_sold_counts_all_and_zero_is_hidden(): void
    {
        $user = $this->user();
        $this->listing('tsm_expired', $user, self::T, 20);
        $this->listing('tsm_expired', $user, self::T + 10, 20);

        $this->assertSame(['count' => 2, 'sold' => false], app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL)['expired_after_sale']);
        $this->actingAs($user)->get('/items/100')->assertOk()->assertSee('Expired, never sold');

        $this->sale($user, self::T + 500, 1, 100);

        $this->assertSame(0, app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL)['expired_after_sale']['count']);
        $this->get('/items/100')->assertOk()->assertDontSee('Expired since last sale')->assertDontSee('never sold');
    }

    public function test_a_sale_without_expiries_still_marks_the_item_as_sold(): void
    {
        $user = $this->user();
        $this->sale($user, self::T, 1, 1000);

        $this->assertSame(['count' => 0, 'sold' => true], app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL)['expired_after_sale']);
    }

    public function test_expired_count_uses_history_beyond_the_timeline_cap(): void
    {
        $user = $this->user();

        for ($i = 0; $i < 5000; $i++) {
            $this->sale($user, self::T, 1, 1000);
            $this->seedExpired($user, 100, self::T + 1);
        }

        $this->sale($user, self::T + 2, 1, 1000);
        $this->seedExpired($user, 100, self::T + 2);
        $this->seedExpired($user, 100, self::T + 3);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame(['count' => 1, 'sold' => true], $d['expired_after_sale']);
        // Every row is replayed; only the rows shown are capped.
        $this->assertSame(10_003, $d['timeline_total']);
        $this->assertCount(ItemDetailService::TIMELINE_ROWS, $d['timeline']);
    }

    public function test_a_busy_item_replays_every_row_and_shows_the_newest(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 1000, 1_000_000, self::T, null, game: Game::RETAIL);
        $n = ItemDetailService::TIMELINE_ROWS * 3;

        for ($i = 1; $i <= $n; $i++) {
            $this->sale($user, self::T + $i, 2, 1000 + $i);
        }

        $trades->add($user, 100, 10, 30_000, self::T + $n + 1, null, game: Game::RETAIL);
        $this->sale($user, self::T + $n + 2, 5, 9000);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $row = collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);

        $this->assertSame($n + 3, $d['timeline_total']);
        $this->assertCount(ItemDetailService::TIMELINE_ROWS, $d['timeline']);
        $this->assertSame(['sale', 'buy', 'sale'], array_column(array_slice($d['timeline'], 0, 3), 'kind'), 'newest first');
        $this->assertSame(self::T + $n + 2, $d['timeline'][0]['ts']);
        $this->assertSame([$row->held, $row->realized], [$d['position']['held'], $d['position']['realized']]);
        $this->assertSame(1000 - 2 * $n + 10 - 5, $d['position']['held']);
        $this->assertCount($n + 1, $d['sales']);
        $this->assertCount($n + 3, $d['steps']);
        $this->assertSame(9000, $d['sale_range']['high']);
    }

    public function test_game_query_scopes_the_page_to_an_enabled_game(): void
    {
        $user = $this->user();
        $user->setEnabledGames([Game::RETAIL, Game::FOREVER]);
        $this->seedBuy($user, 100, 7, 7000, self::T, Game::RETAIL);
        $this->seedBuy($user, 100, 3, 3000, self::T, Game::FOREVER);

        $held = fn (string $url) => $this->actingAs($user)->get($url)->assertOk()->viewData('d')['position']['held'];

        $this->assertSame(3, $held('/items/100?game=forever'));
        $this->assertSame(7, $held('/items/100?game=retail'));
        $this->assertSame(7, $held('/items/100'), 'old links use the active game');
        $this->assertSame(7, $held('/items/100?game=bogus'));
        $this->assertSame(7, $held('/items/100?game[]=forever'));
        $this->assertNull($user->fresh()->default_game, 'the session game is left alone');
    }

    public function test_game_not_enabled_falls_back_to_the_active_game(): void
    {
        $user = $this->user();
        $this->seedBuy($user, 100, 7, 7000, self::T, Game::RETAIL);
        $this->seedBuy($user, 100, 3, 3000, self::T, Game::FOREVER);

        $d = $this->actingAs($user)->get('/items/100?game=forever')->assertOk()->viewData('d');

        $this->assertSame(7, $d['position']['held']);
    }

    public function test_item_link_carries_the_game(): void
    {
        $this->assertStringContainsString('/items/5?game=forever', Blade::render('<x-item-link :id="5" game="forever" />'));
        $this->assertStringNotContainsString('game=', Blade::render('<x-item-link :id="5" />'));
    }

    public function test_a_page_naming_its_game_is_drawn_for_it_under_the_all_view(): void
    {
        $user = $this->user();
        $user->setEnabledGames([Game::RETAIL, Game::FOREVER]);
        $user->setGameView(Game::ALL);
        $this->seedBuy($user, 100, 3, 3000, self::T, Game::FOREVER);
        $note = 'This page works on one game at a time';

        // A page that follows the switch says so, so the absence below means something.
        $this->actingAs($user)->get('/trades')->assertOk()->assertSee($note)->assertDontSee('data-game=', false);

        $this->get('/items/100?game=forever')->assertOk()->assertSee('data-game="forever"', false)->assertDontSee($note);

        // Without ?game= the page follows the switch, like any other page.
        $plain = $this->get('/items/100')->assertOk()->assertSee($note)->assertDontSee('data-game=', false);
        $this->assertNull($plain->viewData('pinned'));
    }
}
