<?php

namespace Tests\Feature;

use App\Livewire\Trades;
use App\Models\Trade;
use App\Models\User;
use App\Services\CraftSnapshot;
use App\Services\ItemDetailService;
use App\Services\LedgerService;
use App\Services\PositionsService;
use App\Services\TradesService;
use App\Support\Money;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\FakesBlizzard;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class CraftTest extends TestCase
{
    use FakesBlizzard;
    use RefreshDatabase;
    use SeedsMarketData;
    use SeedsUserRows;

    private const T = 1_791_823_860;

    protected function setUp(): void
    {
        parent::setUp();
        $this->blizzardUnconfigured();
    }

    public function test_a_vendor_ingredient_with_no_earlier_price_uses_the_listed_vendor_price(): void
    {
        $this->seedItem(300, 'Vial');
        $user = User::factory()->create();
        $this->blizzardConfigured();
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'tok', 'expires_in' => 86399]),
            self::ITEM_URL => fn () => Http::response(['id' => 300, 'name' => 'Vial', 'sell_price' => 5, 'purchase_price' => 100, 'purchase_quantity' => 5]),
        ]);

        Livewire::actingAs($user)->test(Trades::class)
            ->set('ingredients.0.vendor', true)
            ->call('pickCraftItem', 300, 0)
            ->assertSet('ingredients.0.price', Money::fmt(20))
            ->assertSee('Use vendor price');
    }

    /** 100 of item 100 held at 1,000 each. At T+10: 5 of 400 from 20 of item 100 and 10 vendor 300 at 50 each. Cost 20,500. */
    private function crafted(): User
    {
        foreach ([100 => 'Ore', 300 => 'Vial', 400 => 'Potion'] as $id => $name) {
            $this->seedItem($id, $name);
        }

        $user = User::factory()->create(['timezone' => 'UTC']);
        app(TradesService::class)->add($user, 100, 100, 100_000, self::T, null);
        app(TradesService::class)->addCraft($user, 400, 5, [
            ['item' => 100, 'qty' => 20, 'vendor' => null],
            ['item' => 300, 'qty' => 10, 'vendor' => 50],
        ], self::T + 10);

        return $user;
    }

    private function row(User $user, int $id): ?object
    {
        return collect(app(PositionsService::class)->forUser($user)->positions)->firstWhere('itemId', $id);
    }

    public function test_a_craft_moves_ingredient_cost_into_the_product_with_no_pnl(): void
    {
        $user = $this->crafted();

        $ore = $this->row($user, 100);
        $this->assertSame([80, 80_000, 0], [$ore->held, $ore->costBasis, $ore->realized]);

        $vial = $this->row($user, 300);
        $this->assertSame([0, 0, 0], [$vial->held, $vial->costBasis, $vial->realized]);

        $potion = $this->row($user, 400);
        $this->assertSame([5, 20_500, 0], [$potion->held, $potion->costBasis, $potion->realized]);
        $this->assertSame([], app(PositionsService::class)->realizedEvents($user));
    }

    public function test_selling_the_product_books_profit_against_the_crafted_cost(): void
    {
        $user = $this->crafted();
        $this->seedSale($user, 400, 2, 5000, self::T + 20);
        $this->seedSale($user, 400, 1, 5000, self::T); // before the craft: ignored

        $potion = $this->row($user, 400);
        $this->assertSame([3, 12_300, 10_000 - 8_200], [$potion->held, $potion->costBasis, $potion->realized]);
    }

    public function test_item_pages_agree_with_the_ledger(): void
    {
        $user = $this->crafted();
        $this->seedSale($user, 400, 2, 5000, self::T + 20);
        $details = app(ItemDetailService::class);

        foreach ([100, 300, 400] as $id) {
            $d = $details->forUser($user, $id);
            $p = $this->row($user, $id);
            $this->assertSame([$p->held, $p->realized], [$d['position']['held'], $d['position']['realized']], "item $id");
        }

        $this->assertSame(['sale', 'craftin'], array_column($details->forUser($user, 400)['timeline'], 'kind'));
        $this->assertSame(3, app(PositionsService::class)->held($user, 400));
        $this->assertSame(80, app(PositionsService::class)->held($user, 100));
    }

    public function test_ledger_order_at_one_time_is_buy_then_use_then_product_then_sale(): void
    {
        $out = (new LedgerService)->buildFromSales(
            [['ts' => 10, 'item' => 1, 'qty' => 10, 'cost' => 1000]],
            [['item' => 2, 'ts' => 10, 'qty' => 2, 'unit_price' => 600]],
            null, [],
            [['ts' => 10, 'item' => 1, 'qty' => 10, 'craft' => 7, 'kind' => 'out'], ['ts' => 10, 'item' => 2, 'qty' => 2, 'craft' => 7, 'kind' => 'in']],
        );

        $this->assertSame([0, 0], [$out[1]['inv'], $out[1]['cost']]);
        $this->assertSame([2, 1200 - 1000], [$out[2]['sq'], $out[2]['pnl']]);
    }

    public function test_it_refuses_ingredients_you_do_not_hold(): void
    {
        $user = $this->crafted();

        $this->expectException(InvalidArgumentException::class);
        app(TradesService::class)->addCraft($user, 400, 1, [['item' => 100, 'qty' => 81, 'vendor' => null]], self::T + 30);
    }

    public function test_a_backdated_craft_cannot_use_ingredients_bought_later(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 5, 500, self::T + 60, null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at the craft time');

        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 5, 'vendor' => null]], self::T);
    }

    public function test_a_backdated_craft_cannot_take_stock_a_later_craft_used(): void
    {
        $this->seedItem(100, 'Ore');
        $this->seedItem(400, 'Potion');
        $user = User::factory()->create(['timezone' => 'UTC']);
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 100);
        $before = Trade::count();

        try {
            $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 5, 'vendor' => null]], self::T + 50);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('craft of Potion', $e->getMessage());
            $this->assertStringContainsString('short of Ore', $e->getMessage());
        }

        $this->assertSame($before, Trade::count());
    }

    public function test_a_shortage_already_there_does_not_block_a_later_craft(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $craft = $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 100);
        Trade::where('craft_id', $craft->id)->where('side', Trade::SIDE_CRAFTOUT)->update(['qty' => 15]);
        $trades->add($user, 100, 5, 500, self::T + 200, null);

        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 5, 'vendor' => null]], self::T + 300);

        $this->assertSame([$craft->id => [100 => 5]], app(PositionsService::class)->craftShortages($user, 'retail', [100]));
    }

    public function test_a_craft_can_still_be_backdated_ahead_of_a_later_sale(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $this->seedSale($user, 100, 10, 200, self::T + 100);

        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 50);

        $this->assertSame(1, Trade::where('side', Trade::SIDE_CRAFTIN)->count());
    }

    public function test_moving_a_craft_earlier_cannot_take_stock_a_later_craft_used(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 100);
        $trades->add($user, 100, 5, 500, self::T + 150, null);
        $moved = $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 5, 'vendor' => null]], self::T + 200);

        try {
            $trades->updateCraftTime($user, $moved->id, self::T + 50);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('short of', $e->getMessage());
        }

        $this->assertSame(self::T + 200, Trade::find($moved->id)->traded_at->getTimestamp());
    }

    public function test_moving_a_craft_later_cannot_strand_a_craft_that_used_its_product(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $potion = $trades->addCraft($user, 400, 5, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 100);
        $trades->addCraft($user, 500, 1, [['item' => 400, 'qty' => 5, 'vendor' => null]], self::T + 200);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('short of Item #400');

        $trades->updateCraftTime($user, $potion->id, self::T + 300);
    }

    public function test_a_failed_craft_writes_nothing(): void
    {
        $user = $this->crafted();
        $before = Trade::count();

        try {
            app(TradesService::class)->addCraft($user, 400, 1, [['item' => 300, 'qty' => 1, 'vendor' => 5], ['item' => 100, 'qty' => 999, 'vendor' => null]], self::T + 30);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame($before, Trade::count());
    }

    public function test_deleting_a_craft_takes_every_row_and_nothing_else(): void
    {
        $user = $this->crafted();
        $other = User::factory()->create();
        $id = Trade::where('side', Trade::SIDE_CRAFTIN)->value('craft_id');

        // made, two used, one vendor buy; plus the ore buy outside the craft.
        $this->assertSame(4, Trade::where('craft_id', $id)->count());
        $this->assertSame(5, Trade::count());

        try {
            app(TradesService::class)->deleteCraft($other, $id);
            $this->fail('another user must not delete it');
        } catch (NotFoundHttpException) {
        }

        app(TradesService::class)->deleteCraft($user, $id);

        $this->assertSame(1, Trade::count());
        $this->assertSame(100, $this->row($user, 100)->held);
    }

    public function test_a_craft_can_be_moved_earlier_or_refused_before_its_ingredients_exist(): void
    {
        $user = $this->crafted();
        $id = Trade::where('side', Trade::SIDE_CRAFTIN)->value('craft_id');
        $svc = app(TradesService::class);
        $at = fn () => Trade::where('craft_id', $id)->pluck('traded_at')->unique()->all();

        $svc->updateCraftTime($user, $id, self::T + 10);
        $this->assertCount(1, $at());
        $times = fn () => Trade::where('craft_id', $id)->orderBy('id')->get()->mapWithKeys(fn (Trade $t) => [$t->id => $t->traded_at->getTimestamp()])->all();
        $before = $times();

        try {
            $svc->updateCraftTime($user, $id, self::T - 1000);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('fewer than', $e->getMessage());
        }

        // Rolled back: every row of the craft keeps its time.
        $this->assertCount(4, $before);
        $this->assertSame(array_fill_keys(array_keys($before), self::T + 10), $times());
    }

    public function test_a_buy_a_craft_used_can_still_be_moved_after_it_or_deleted_leaving_the_craft_short(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $buy = $trades->add($user, 100, 10, 1_000, self::T, null);
        $craft = $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 100);
        $shortages = fn () => app(PositionsService::class)->craftShortages($user, 'retail', [100]);
        $this->assertSame([], $shortages());

        $trades->update($user, $buy->id, 100, 10, 1_000, self::T + 200, null);
        $this->assertSame([$craft->id => [100 => 10]], $shortages());

        $trades->update($user, $buy->id, 100, 10, 1_000, self::T, null);
        $this->assertSame([], $shortages());

        $trades->delete($user, $buy->id);
        $this->assertNull(Trade::find($buy->id));
        $this->assertSame([$craft->id => [100 => 10]], $shortages());
    }

    public function test_a_backdated_craft_that_strands_two_later_crafts_names_the_earliest(): void
    {
        foreach ([100 => 'Ore', 300 => 'Vial', 400 => 'Potion', 500 => 'Elixir'] as $id => $name) {
            $this->seedItem($id, $name);
        }

        $user = User::factory()->create(['timezone' => 'UTC']);
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $trades->add($user, 300, 10, 1_000, self::T, null);
        // The later one first, so the earliest craft has the higher id.
        $trades->addCraft($user, 500, 1, [['item' => 300, 'qty' => 10, 'vendor' => null]], self::T + 200);
        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null]], self::T + 100);
        $before = Trade::count();

        try {
            $trades->addCraft($user, 600, 1, [['item' => 100, 'qty' => 5, 'vendor' => null], ['item' => 300, 'qty' => 5, 'vendor' => null]], self::T + 50);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('craft of Potion on '.$user->local(self::T + 100)->format('M j, Y H:i').' short of Ore', $e->getMessage());
            $this->assertStringNotContainsString('Elixir', $e->getMessage());
        }

        $this->assertSame($before, Trade::count());
    }

    public function test_the_craft_time_can_be_edited_on_the_trades_page(): void
    {
        $user = $this->crafted();
        $id = (int) Trade::where('side', Trade::SIDE_CRAFTIN)->value('craft_id');
        $new = self::T + 20;

        Livewire::actingAs($user)->test(Trades::class)
            ->call('editCraftTime', $id)
            ->assertSet('editingCraft', $id)
            ->assertSet('craftEditTime', $user->inputTime(self::T + 10, seconds: true))
            ->call('cancelCraftTime')
            ->assertSet('editingCraft', null)
            ->call('editCraftTime', $id)
            ->set('craftEditTime', $user->inputTime($new, seconds: true))
            ->call('saveCraftTime')
            ->assertHasNoErrors()
            ->assertSet('editingCraft', null);

        $this->assertSame([$new], Trade::where('craft_id', $id)->get()->map(fn (Trade $t) => $t->traded_at->getTimestamp())->unique()->values()->all());
    }

    public function test_the_form_keeps_only_whole_ingredient_rows_up_to_the_cap(): void
    {
        $user = $this->crafted();
        $rows = array_fill(0, 25, ['item' => '', 'qty' => '1']);

        $page = Livewire::actingAs($user)->test(Trades::class)
            ->set('ingredients.0', 'not a row')
            ->assertOk();
        $this->assertSame([['item' => '', 'qty' => '', 'vendor' => false, 'price' => '']], $page->get('ingredients'));

        $page->set('ingredients', $rows)->assertOk();
        $this->assertCount(20, $page->get('ingredients'));
        $this->assertSame(['item' => '', 'qty' => '1', 'vendor' => false, 'price' => ''], $page->get('ingredients')[19]);
    }

    public function test_repeating_a_batch_scales_stock_and_vendor_buys_and_checks_the_remaining_stock(): void
    {
        $user = $this->crafted();
        $source = Trade::where('side', Trade::SIDE_CRAFTIN)->sole();
        $page = Livewire::actingAs($user)->test(Trades::class)
            ->assertSee('Repeat craft')
            ->call('startRepeatCraft', $source->id)
            ->assertSet('repeatQty', '5')
            ->set('repeatQty', '20')
            ->set('repeatTime', $user->inputTime(self::T + 20, seconds: true))
            ->call('saveRepeatCraft')
            ->assertHasNoErrors()
            ->assertSet('repeatingCraft', null);

        $product = $this->row($user, 400);
        $this->assertSame([25, 102_500], [$product->held, $product->costBasis]);
        $this->assertSame(0, $this->row($user, 100)->held);
        $this->assertDatabaseHas('trades', ['side' => Trade::SIDE_BUY, 'item_id' => 300, 'qty' => 40, 'cost_copper' => 2000]);

        $before = Trade::count();
        $page->call('startRepeatCraft', $source->id)->call('saveRepeatCraft')->assertHasErrors('repeat');
        $this->assertSame($before, Trade::count());
    }

    public function test_repeat_rejects_fractional_ingredient_use(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $source = $trades->addCraft($user, 400, 2, [['item' => 300, 'qty' => 3, 'vendor' => 50]], self::T);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole units');
        $trades->repeatCraft($user, $source->id, 1, self::T + 10);
    }

    public function test_repeat_refuses_a_deleted_or_foreign_craft_and_writes_nothing(): void
    {
        $user = $this->crafted();
        $id = Trade::where('side', Trade::SIDE_CRAFTIN)->sole()->id;
        $trades = app(TradesService::class);
        $before = Trade::count();

        foreach ([[User::factory()->create(), $id], [$user, $id + 1000]] as [$who, $craft]) {
            try {
                $trades->repeatCraft($who, $craft, 5, self::T + 20);
                $this->fail('expected a refusal');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('no longer exists', $e->getMessage());
            }
        }

        $this->assertSame($before, Trade::count());
    }

    public function test_repeat_refuses_a_craft_of_another_game_than_the_active_one(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $source = $trades->addCraft($user, 400, 1, [['item' => 300, 'qty' => 1, 'vendor' => 50]], self::T, null, 'forever');
        $this->assertSame('retail', $user->activeGame());
        $before = Trade::count();

        try {
            $trades->repeatCraft($user, $source->id, 1, self::T + 10);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no longer exists', $e->getMessage());
        }

        $this->assertSame($before, Trade::count());

        // The same craft repeats once Forever is the active game.
        $user->setEnabledGames(['forever']);
        $trades->repeatCraft($user, $source->id, 1, self::T + 10);
        $this->assertSame(2, Trade::where('side', Trade::SIDE_CRAFTIN)->where('game', 'forever')->count());
    }

    public function test_the_stock_check_names_the_short_ingredient_among_several(): void
    {
        $user = User::factory()->create();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $trades->add($user, 300, 2, 200, self::T, null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('fewer than 3 of item 300');
        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 10, 'vendor' => null], ['item' => 300, 'qty' => 3, 'vendor' => null]], self::T + 10);
    }

    public function test_a_craft_buy_cannot_be_deleted_alone(): void
    {
        $user = $this->crafted();
        $buy = Trade::where('side', Trade::SIDE_BUY)->where('source', Trade::SOURCE_CRAFT)->sole();

        $this->expectException(InvalidArgumentException::class);
        app(TradesService::class)->delete($user, $buy->id);
    }

    public function test_a_craft_buy_cannot_be_edited_alone(): void
    {
        $user = $this->crafted();
        $buy = Trade::where('side', Trade::SIDE_BUY)->where('source', Trade::SOURCE_CRAFT)->sole();

        $this->expectException(InvalidArgumentException::class);
        app(TradesService::class)->update($user, $buy->id, 300, 10, 1, self::T + 10, null);
    }

    public function test_the_form_records_a_craft_with_a_vendor_ingredient(): void
    {
        foreach ([100 => 'Ore', 300 => 'Vial', 400 => 'Potion'] as $id => $name) {
            $this->seedItem($id, $name);
        }

        $user = User::factory()->create(['timezone' => 'UTC']);
        app(TradesService::class)->add($user, 100, 10, 10_000, time() - 60, null);

        Livewire::actingAs($user)->test(Trades::class)
            ->set('product', 'i:400')->set('made', '2')
            ->set('ingredients.0.item', 'i:100')->set('ingredients.0.qty', '4')
            ->call('addCraftRow')
            ->set('ingredients.1.item', 'i:300')->set('ingredients.1.qty', '2')->set('ingredients.1.vendor', true)->set('ingredients.1.price', '0.5')
            ->call('saveCraft')->assertHasNoErrors()->assertSet('product', '');

        $potion = $this->row($user, 400);
        $this->assertSame([2, 4_000 + 10_000], [$potion->held, $potion->costBasis]);
    }

    public function test_the_craft_picker_suggests_stock_at_the_craft_time_and_reuses_vendor_purchase_prices(): void
    {
        $user = $this->crafted();
        $trades = app(TradesService::class);
        $trades->addCraft($user, 400, 1, [['item' => 300, 'qty' => 2, 'vendor' => 125]], self::T + 60);
        $trades->addCraft(User::factory()->create(), 400, 1, [['item' => 300, 'qty' => 1, 'vendor' => 250]], self::T + 120);
        $trades->add($user, 100, 10, 10_000, self::T + 120, null);

        Livewire::actingAs($user)->test(Trades::class)
            ->set('craftTime', $user->inputTime(self::T + 60))
            ->set('product', 'Pot')
            ->assertSee('Potion')
            ->assertSee('80 available')
            ->call('pickCraftItem', 400)
            ->assertSet('product', 'i:400')
            ->call('pickCraftItem', 100, 0)
            ->assertSee('80 available at craft time')
            ->set('craftTime', $user->inputTime(self::T + 120))
            ->assertSee('90 available at craft time')
            ->set('ingredients.0.vendor', true)
            ->set('ingredients.0.item', 'Via')
            ->assertSee('Last paid')
            ->call('pickCraftItem', 300, 0)
            ->assertSet('ingredients.0.price', Money::fmt(125))
            ->assertSee('Use last price')
            ->set('ingredients.0.item', 'i:100')
            ->assertSet('ingredients.0.price', '')
            ->call('pickCraftItem', 300, 0)
            ->set('ingredients.0.qty', '3')
            ->set('made', '1')
            ->call('saveCraft')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('trades', [
            'user_id' => $user->id,
            'item_id' => 300,
            'qty' => 3,
            'cost_copper' => 375,
            'side' => Trade::SIDE_BUY,
            'source' => Trade::SOURCE_CRAFT,
        ]);
    }

    public function test_searches_are_kept_by_query_while_some_box_shows_it(): void
    {
        $user = $this->crafted();

        $page = Livewire::actingAs($user)->test(Trades::class)
            ->set('product', 'Pot')
            ->set('ingredients.0.item', 'Vi')
            ->set('item', 'Or');

        $this->assertSame(['Pot', 'Vi', 'Or'], array_keys($page->get('pickerSearches')));
        $this->assertSame([400 => 'Potion'], $page->get('pickerSearches')['Pot'], 'typing elsewhere kept it');

        $page->set('product', 'i:400');
        $this->assertArrayNotHasKey('Pot', $page->get('pickerSearches'), 'an id needs no search');

        $page->call('addCraftRow')->set('ingredients.1.item', 'Or')->call('removeCraftRow', 0);
        $this->assertSame(['Or'], array_keys($page->get('pickerSearches')), 'a removed row drops its search');

        $page->call('pickCraftItem', 400, 0)->call('pick', 400);
        $this->assertSame([], $page->get('pickerSearches'), 'a pick set server-side drops it too');
    }

    public function test_the_stock_replay_is_kept_until_the_craft_time_changes_or_the_page_writes(): void
    {
        $user = $this->crafted();
        $positions = new class(app(LedgerService::class)) extends PositionsService
        {
            public int $replays = 0;

            public function craftSnapshot(User $user, int $ts, string $game): CraftSnapshot
            {
                $this->replays++;

                return parent::craftSnapshot($user, $ts, $game);
            }
        };
        $this->instance(PositionsService::class, $positions);

        $page = Livewire::actingAs($user)->test(Trades::class)
            ->set('note', 'a')
            ->set('ingredients.0.qty', '2');
        $this->assertSame(1, $positions->replays, 'other boxes reuse it');

        $page->set('craftTime', $user->inputTime(self::T + 3 * Utc::HOUR, seconds: true))->set('made', '1');
        $this->assertSame(2, $positions->replays, 'a new craft time replays');

        $page->call('addCraftRow');
        $this->assertSame(3, $positions->replays, 'an action replays');

        $page->set('ingredients.0.item', 'i:100')
            ->set('ingredients.0.vendor', true)
            ->set('ingredients.0.price', '50c');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $page->set('ingredients.0.qty', '3');
            $estimate = $page->instance()->craftEstimate;
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
        }
        $this->assertNotNull($estimate['rows'][0]['total'], 'vendor projection has a cost');
        $this->assertSame(3, $positions->replays, 'vendor projection reuses the snapshot');
        // Trades come from the snapshot; sales are not cached (size), so a projection reads them once.
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"traded_at" <='))));
        $this->assertLessThanOrEqual(1, count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"tsm_sales"'))));
    }

    public function test_the_form_estimates_the_batch_cost(): void
    {
        $user = $this->crafted(); // 80 Ore held at 10s each
        $page = Livewire::actingAs($user)->test(Trades::class)
            ->set('craftTime', $user->inputTime(self::T + Utc::HOUR, seconds: true))
            ->set('made', '5')
            ->call('pickCraftItem', 100, 0)
            ->set('ingredients.0.qty', '8')
            ->call('addCraftRow')
            ->set('ingredients.1.vendor', true)
            ->set('ingredients.1.item', 'i:300')
            ->set('ingredients.1.price', '50c')
            ->set('ingredients.1.qty', '10');

        $this->assertSame([
            'rows' => [['each' => 1_000, 'total' => 8_000], ['each' => 50, 'total' => 500]],
            'total' => 8_500, 'missing' => 0, 'per' => 1_700, 'problem' => null,
        ], $page->instance()->craftEstimate);

        $short = $page->set('ingredients.0.qty', '81')->instance()->craftEstimate;
        $this->assertSame(['each' => 1_000, 'total' => null], $short['rows'][0], 'units beyond the holding have no cost');
        $this->assertSame([500, 1, null], [$short['total'], $short['missing'], $short['per']]);

        $bad = $page->set('ingredients.0.qty', '8')->set('ingredients.1.price', 'lots')->instance()->craftEstimate;
        $this->assertSame(['each' => null, 'total' => null], $bad['rows'][1], 'an unreadable vendor price has no cost');
        $this->assertSame([8_000, 1, null], [$bad['total'], $bad['missing'], $bad['per']]);
    }

    public function test_the_form_estimates_an_item_on_several_rows_in_turn(): void
    {
        $user = $this->crafted(); // 80 Ore held at 10s each
        $page = Livewire::actingAs($user)->test(Trades::class)
            ->set('craftTime', $user->inputTime(self::T + Utc::HOUR, seconds: true))
            ->set('made', '5')
            ->set('ingredients.0.item', 'i:100')
            ->set('ingredients.0.qty', '2')
            ->call('addCraftRow')
            ->set('ingredients.1.vendor', true)
            ->set('ingredients.1.item', 'i:300')
            ->set('ingredients.1.price', '50c')
            ->set('ingredients.1.qty', '10')
            ->call('addCraftRow')
            ->set('ingredients.2.item', 'Ore')
            ->set('ingredients.2.qty', '5')
            ->call('addCraftRow')
            ->set('ingredients.3.vendor', true)
            ->set('ingredients.3.item', 'i:100')
            ->set('ingredients.3.price', '40s')
            ->set('ingredients.3.qty', '20');

        // The vendor Ore joins the 80 held first: 100 at 16s each, used in turn.
        $this->assertSame([
            'rows' => [
                ['each' => 1_600, 'total' => 3_200], ['each' => 50, 'total' => 500],
                ['each' => 1_600, 'total' => 8_000], ['each' => 1_600, 'total' => 32_000],
            ],
            'total' => 43_700, 'missing' => 0, 'per' => null,
            'problem' => 'List each ingredient once, and not the item you are making.',
        ], $page->instance()->craftEstimate);
        $page->assertSee('List each ingredient once, and not the item you are making.')
            ->set('product', 'i:400')->call('saveCraft')->assertHasErrors(['craft']);

        $short = $page->set('ingredients.3.vendor', false)->set('ingredients.0.qty', '76')->instance()->craftEstimate;
        $this->assertSame([null, 500, 5_000, 20_000], array_column($short['rows'], 'total'), 'the rows that fit take the stock first');
    }

    public function test_the_form_estimate_matches_booked_cost_for_same_second_and_vendor_stock(): void
    {
        $user = User::factory()->create(['timezone' => 'UTC']);
        $trades = app(TradesService::class);
        $ts = self::T + 10;
        $trades->add($user, 100, 5, 8, self::T, null);
        $trades->add($user, 300, 10, 1_000, self::T, null);
        $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 3, 'vendor' => null]], $ts);

        $page = Livewire::actingAs($user)->test(Trades::class)
            ->set('craftTime', $user->inputTime($ts, seconds: true))
            ->set('made', '1')
            ->set('ingredients.0.item', 'i:100')
            ->set('ingredients.0.qty', '1');
        $this->assertSame(1, $page->instance()->craftEstimate['total'], 'stock-only preview respects same-second ordering');

        $page->call('addCraftRow')
            ->set('ingredients.1.vendor', true)
            ->set('ingredients.1.item', 'i:300')
            ->set('ingredients.1.price', '50c')
            ->set('ingredients.1.qty', '10');
        $estimate = $page->instance()->craftEstimate;

        $craft = $trades->addCraft($user, 401, 1, [
            ['item' => 100, 'qty' => 1, 'vendor' => null],
            ['item' => 300, 'qty' => 10, 'vendor' => 50],
        ], $ts);

        $this->assertSame([1, 750], array_column($estimate['rows'], 'total'));
        $this->assertSame(751, $estimate['total']);
        $this->assertSame(app(PositionsService::class)->craftCosts($user)[$craft->id], $estimate['total']);
    }

    public function test_the_form_estimate_counts_sales_before_the_craft_for_a_vendor_row(): void
    {
        $user = User::factory()->create(['timezone' => 'UTC']);
        $trades = app(TradesService::class);
        $ts = self::T + 10;
        $trades->add($user, 100, 10, 1_000, self::T, null);
        $this->seedSale($user, 100, 5, 300, self::T + 5);

        $estimate = Livewire::actingAs($user)->test(Trades::class)
            ->set('craftTime', $user->inputTime($ts, seconds: true))
            ->set('made', '1')
            ->set('ingredients.0.vendor', true)
            ->set('ingredients.0.item', 'i:100')
            ->set('ingredients.0.price', '2s')
            ->set('ingredients.0.qty', '5')
            ->instance()->craftEstimate;

        $craft = $trades->addCraft($user, 400, 1, [['item' => 100, 'qty' => 5, 'vendor' => 200]], $ts);

        // 5 left at 100 each plus 5 bought at 200: half of 1,500. Without the sale it would be 666.
        $this->assertSame(750, $estimate['total']);
        $this->assertSame(app(PositionsService::class)->craftCosts($user)[$craft->id], $estimate['total']);
    }

    public function test_the_form_can_use_stock_bought_earlier_in_the_same_minute(): void
    {
        $user = User::factory()->create();
        $craftedAt = self::T + 30;
        app(TradesService::class)->add($user, 100, 1, 500, self::T + 15, null);

        Livewire::actingAs($user)->test(Trades::class)
            ->set('craftTime', $user->inputTime($craftedAt, seconds: true))
            ->set('product', 'i:400')
            ->set('made', '1')
            ->call('pickCraftItem', 100, 0)
            ->assertSee('1 available at craft time')
            ->set('ingredients.0.qty', '1')
            ->call('saveCraft')->assertHasNoErrors();

        $this->assertSame($craftedAt, Trade::where('side', Trade::SIDE_CRAFTIN)->sole()->traded_at->getTimestamp());
    }

    public function test_craft_rows_stay_out_of_trades_csv(): void
    {
        $user = $this->crafted();

        $csv = $this->actingAs($user)->get('/trades/export')->streamedContent();

        $this->assertSame(2, count(array_filter(explode("\n", trim($csv))))); // header and the one plain buy
    }
}
