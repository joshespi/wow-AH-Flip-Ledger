<?php

namespace Tests\Feature;

use App\Livewire\CorrectHoldings;
use App\Livewire\Crafts;
use App\Livewire\Market;
use App\Livewire\Recipes;
use App\Livewire\Reconcile;
use App\Livewire\Scan;
use App\Livewire\Trades;
use App\Models\Recipe;
use App\Models\Trade;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\RecipesService;
use App\Services\TradesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** Livewire writes use the game the page was drawn for, and refuse once another tab switched it. */
class GameLockTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;
    use SeedsUserRows;

    private const STALE = 'The game changed in another tab. Reload this page.';

    private const OTHER_GAME = 'That entry belongs to another game.';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['enabled_games' => 'retail,forever']);
        $this->seedItem(100, 'Ore');
        $this->seedItem(400, 'Potion');
    }

    private function inGame(string $game): void
    {
        session(['game_view' => $game]);
    }

    public function test_a_buy_lands_in_the_page_game_and_is_refused_after_a_switch(): void
    {
        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Trades::class)->assertSet('game', 'forever')
            ->set('item', 'i:100')->set('qty', '2')->set('cost', '1g');
        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['forever'], Trade::pluck('game')->all());

        $this->inGame('retail');
        $page->set('item', 'i:100')->set('qty', '2')->set('cost', '1g')->call('save')->assertHasErrors('form')->assertSee(self::STALE);
        $page->set('pasted', 'You won an auction for [Ore]x5 for 2g')->call('addPasted')->assertHasErrors('pasted');
        $this->assertSame(1, Trade::count(), 'no row in either game');
    }

    public function test_the_list_follows_the_page_game(): void
    {
        $this->seedBuy($this->user, 100, 7, 700, time() - 60, 'forever', ['note' => 'forever lot']);
        $this->seedBuy($this->user, 100, 3, 300, time() - 60, 'retail', ['note' => 'retail lot']);

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Trades::class);
        $this->inGame('retail');
        $page->call('$refresh')->assertSee('forever lot')->assertDontSee('retail lot');
    }

    public function test_a_craft_lands_in_the_page_game_and_is_refused_after_a_switch(): void
    {
        $this->seedBuy($this->user, 100, 10, 1000, time() - 3600, 'forever');
        $this->inGame('forever');

        $fill = fn ($page) => $page->set('product', 'i:400')->set('made', '1')
            ->set('ingredients.0.item', 'i:100')->set('ingredients.0.qty', '2');

        $page = $fill(Livewire::actingAs($this->user)->test(Crafts::class));
        $page->call('saveCraft')->assertHasNoErrors()->assertDispatched('craft-recorded');
        $this->assertSame(['forever'], Trade::where('side', Trade::SIDE_CRAFTIN)->pluck('game')->all());

        $this->inGame('retail');
        $fill($page)->call('saveCraft')->assertHasErrors('craft')->assertSee(self::STALE);
        $this->assertSame(1, Trade::where('side', Trade::SIDE_CRAFTIN)->count());
    }

    public function test_a_watchlist_write_lands_in_the_page_game_and_is_refused_after_a_switch(): void
    {
        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Market::class)->assertSet('game', 'forever')
            ->set('item', 'i:100')->call('add')->assertHasNoErrors();
        $row = WatchlistItem::sole();
        $this->assertSame('forever', $row->game);

        $this->inGame('retail');
        $page->set('item', 'i:400')->call('add')->assertHasErrors('add')->assertSee(self::STALE)
            ->call('remove', $row->id)->assertHasErrors('list');

        // A Retail page never touches Forever's row.
        Livewire::actingAs($this->user)->test(Market::class)
            ->call('edit', $row->id)->assertSet('editing', null)
            ->call('move', $row->id, 1)->assertHasErrors('list')->assertSee(self::OTHER_GAME)
            ->call('remove', $row->id)->assertHasErrors('list')
            ->set('editing', $row->id)->set('buy', '1g')->call('save')->assertHasErrors('edit');
        $this->assertSame(1, WatchlistItem::count());
        $this->assertNull($row->fresh()->target_buy_copper);
    }

    public function test_a_recipe_lands_in_the_page_game_and_is_refused_after_a_switch(): void
    {
        $this->inGame('forever');
        $fill = fn ($page) => $page->set('name', 'Potion recipe')->set('item', 'i:400')->set('cost', '5g');

        $page = $fill(Livewire::actingAs($this->user)->test(Recipes::class));
        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['forever'], Recipe::pluck('game')->all());

        $this->inGame('retail');
        $fill($page)->set('name', 'Second')->call('save')->assertHasErrors('form')->assertSee(self::STALE);
        $this->assertSame(1, Recipe::count());
    }

    public function test_a_holdings_correction_lands_in_the_page_game_and_is_refused_after_a_switch(): void
    {
        $this->seedBuy($this->user, 100, 10, 1000, time() - 3600, 'forever');
        $this->inGame('forever');

        $page = Livewire::actingAs($this->user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 10]);
        $this->inGame('retail');
        $page->set('held', '4')->call('save')->assertHasErrors('correct')->assertSee(self::STALE);
        $this->assertSame(0, Trade::whereIn('side', Trade::CORRECTIONS)->count(), 'no row in either game');

        $this->inGame('forever');
        $page->set('held', '4')->call('save')->assertHasNoErrors();
        $this->assertSame(['forever'], Trade::whereIn('side', Trade::CORRECTIONS)->pluck('game')->all());
    }

    public function test_reconcile_lists_the_page_game_and_refuses_writes_after_a_switch(): void
    {
        $forever = $this->seedCandidate($this->user, 100, 2, 200, time() - 3600, 'forever lot', ['game' => 'forever']);
        $this->seedCandidate($this->user, 400, 3, 300, time() - 3600, 'retail lot');

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Reconcile::class)->assertSet('game', 'forever')
            ->call('selectAll')->assertSet('selected', [$forever]);

        $this->inGame('retail');
        $page->call('accept', $forever)->assertHasErrors('row'.$forever)->assertSee(self::STALE);
        $page->call('ignore', $forever)->assertHasErrors('row'.$forever);
        $page->set('selected', [$forever])->call('acceptSelected')->assertHasErrors('bulk');
        $this->assertSame(0, Trade::count());
        $this->assertSame(0, DB::table('tsm_buy_candidates')->where('status', '!=', 'pending')->count(), 'nothing handled');

        $this->inGame('forever');
        $page->call('accept', $forever)->assertHasNoErrors();
        $this->assertSame(['forever'], Trade::pluck('game')->all());
    }

    public function test_reconcile_refuses_a_candidate_of_another_game(): void
    {
        $retail = $this->seedCandidate($this->user, 400, 3, 300, time() - 3600, 'retail lot');

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Reconcile::class);
        $page->call('accept', $retail)->assertHasErrors(['row'.$retail => 'That suggestion was already handled.']);
        $page->call('ignore', $retail)->assertHasErrors('row'.$retail);
        $page->set('editing', $retail)->set('qty', '3')->set('cost', '3c')->set('time', $this->user->inputTime(time() - 3600))
            ->call('saveEdited')->assertHasErrors('row'.$retail);
        // A tampered request: the ids arrive with the call, before render() drops unlisted ones.
        $bulk = fn (string $method) => $page->update([['method' => $method, 'params' => [], 'path' => '']], ['selected' => [$retail]]);
        $bulk('acceptSelected')->assertHasNoErrors()->assertSet('message', '0 buys added. 1 skipped (implausible values or already handled).');
        $bulk('ignoreSelected')->assertSet('message', '0 suggestions ignored.');
        $page->call('edit', $retail)->assertSet('editing', null);

        $this->assertSame(0, Trade::count());
        $this->assertSame(['pending'], DB::table('tsm_buy_candidates')->pluck('status')->all(), 'nothing handled');
    }

    public function test_watching_from_scan_is_refused_after_a_switch(): void
    {
        $this->inGame('retail');
        $page = Livewire::actingAs($this->user)->test(Scan::class);

        $this->inGame('forever');
        $page->call('add', 100)->assertHasErrors('add')->assertSee(self::STALE);
        $this->assertSame(0, WatchlistItem::count());

        $this->inGame('retail');
        $page->call('add', 100)->assertHasNoErrors();
        $this->assertSame(1, WatchlistItem::count());
    }

    public function test_editing_a_buy_is_refused_after_a_switch_or_for_another_games_row(): void
    {
        $id = $this->seedBuy($this->user, 100, 2, 200, time() - 3600, 'forever');
        $other = $this->seedBuy($this->user, 100, 3, 300, time() - 3600, 'retail');
        $before = Trade::orderBy('id')->get()->toArray();

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Trades::class)->call('edit', $id)->set('qty', '9');
        $this->inGame('retail');
        $page->call('save')->assertHasErrors('form')->assertSee(self::STALE);

        $this->inGame('forever');
        $page->call('edit', $other)->set('qty', '9')->call('save')->assertHasErrors(['form' => self::OTHER_GAME]);
        $this->assertSame($before, Trade::orderBy('id')->get()->toArray());
    }

    public function test_deleting_a_buy_is_refused_after_a_switch_or_for_another_games_row(): void
    {
        $id = $this->seedBuy($this->user, 100, 2, 200, time() - 3600, 'forever');
        $other = $this->seedBuy($this->user, 100, 3, 300, time() - 3600, 'retail');
        $before = Trade::orderBy('id')->get()->toArray();

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Trades::class);
        $this->inGame('retail');
        $page->call('delete', $id)->assertHasErrors('form')->assertSee(self::STALE);

        $this->inGame('forever');
        $page->call('delete', $other)->assertHasErrors(['form' => self::OTHER_GAME]);
        $this->assertSame($before, Trade::orderBy('id')->get()->toArray());
    }

    public function test_editing_a_craft_time_is_refused_after_a_switch_or_for_another_games_craft(): void
    {
        $craft = $this->recordForeverCraft();
        $before = Trade::orderBy('id')->get()->toArray();
        $time = $this->user->inputTime(time() - 60, seconds: true);

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Trades::class)->call('editCraftTime', $craft)->set('craftEditTime', $time);
        $this->inGame('retail');
        $page->call('saveCraftTime')->assertHasErrors('form')->assertSee(self::STALE);

        $retail = Livewire::actingAs($this->user)->test(Trades::class)->call('editCraftTime', $craft)->set('craftEditTime', $time);
        $retail->call('saveCraftTime')->assertHasErrors(['form' => self::OTHER_GAME]);
        $this->assertSame($before, Trade::orderBy('id')->get()->toArray());
    }

    public function test_deleting_a_craft_is_refused_after_a_switch_or_for_another_games_craft(): void
    {
        $craft = $this->recordForeverCraft();
        $before = Trade::orderBy('id')->get()->toArray();

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Trades::class);
        $this->inGame('retail');
        $page->call('deleteCraft', $craft)->assertHasErrors('form')->assertSee(self::STALE);

        Livewire::actingAs($this->user)->test(Trades::class)->call('deleteCraft', $craft)
            ->assertHasErrors(['form' => self::OTHER_GAME]);
        $this->assertSame($before, Trade::orderBy('id')->get()->toArray());
    }

    public function test_editing_a_recipe_is_refused_after_a_switch_or_for_another_games_recipe(): void
    {
        [$id, $other] = [$this->recipeIn('forever'), $this->recipeIn('retail')];
        $before = Recipe::orderBy('id')->get()->toArray();

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Recipes::class)->call('edit', $id)->set('name', 'Changed');
        $this->inGame('retail');
        $page->call('save')->assertHasErrors('form')->assertSee(self::STALE);

        $this->inGame('forever');
        $page->call('edit', $other)->set('name', 'Changed')->call('save')->assertHasErrors(['form' => self::OTHER_GAME]);
        $this->assertSame($before, Recipe::orderBy('id')->get()->toArray());
    }

    public function test_deleting_a_recipe_is_refused_after_a_switch_or_for_another_games_recipe(): void
    {
        [$id, $other] = [$this->recipeIn('forever'), $this->recipeIn('retail')];
        $before = Recipe::orderBy('id')->get()->toArray();

        $this->inGame('forever');
        $page = Livewire::actingAs($this->user)->test(Recipes::class);
        $this->inGame('retail');
        $page->call('delete', $id)->assertHasErrors('form')->assertSee(self::STALE);

        $this->inGame('forever');
        $page->call('delete', $other)->assertHasErrors(['form' => self::OTHER_GAME]);
        $this->assertSame($before, Recipe::orderBy('id')->get()->toArray());
    }

    /** A one-ingredient Forever craft; returns its craft id. */
    private function recordForeverCraft(): int
    {
        $this->seedBuy($this->user, 100, 10, 1000, time() - 7200, 'forever');
        app(TradesService::class)->addCraft($this->user, 400, 1, [['item' => 100, 'qty' => 2, 'vendor' => null]], time() - 3600, null, 'forever');

        return (int) Trade::where('side', Trade::SIDE_CRAFTIN)->value('craft_id');
    }

    private function recipeIn(string $game): int
    {
        return app(RecipesService::class)->add($this->user, $game.' recipe', 400, 500, time() - 3600, null, $game)->id;
    }
}
