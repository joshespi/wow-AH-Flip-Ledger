<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ItemDetailService;
use App\Services\PositionsService;
use App\Services\RecipesService;
use App\Services\TradesService;
use App\Support\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** The item page's timeline from the shared replay: recipe rows and the cap. */
class ItemDetailTimelineRowsTest extends TestCase
{
    use RefreshDatabase, SeedsMarketData, SeedsUserRows;

    private const T = 1_791_823_860;

    private function user(): User
    {
        $this->seedItem(100, 'Practically Pork');

        return $this->utcUser();
    }

    private function row(User $user): ?object
    {
        return collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);
    }

    public function test_a_recipe_cost_is_a_loss_row_with_no_unit_price_and_agrees_with_the_ledger(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $this->seedSale($user, 100, 50, 2000, self::T + 200);
        app(RecipesService::class)->add($user, 'Recipe: Pork', 100, 3_000, self::T + 300, null, game: Game::RETAIL);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame(['recipe', 'sale', 'buy'], array_column($d['timeline'], 'kind'));
        $recipe = $d['timeline'][0];
        $this->assertSame([null, -3_000, true], [$recipe['unit'], $recipe['pnl'], $recipe['tracked']]);
        $this->assertSame($this->row($user)->realized, $d['position']['realized']);
        $this->assertSame(50 * 2000 - 50 * 1000 - 3_000, $d['position']['realized']);
        $this->assertSame([], array_filter($d['buys'], fn ($b) => $b['ts'] === self::T + 300), 'a recipe is not a buy point');
    }

    public function test_a_recipe_for_an_untracked_item_is_marked_untracked_and_books_no_loss(): void
    {
        $user = $this->user();
        $this->seedSale($user, 100, 5, 1000, self::T);
        app(RecipesService::class)->add($user, 'Recipe: Pork', 100, 3_000, self::T + 300, null, game: Game::RETAIL);

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);
        $recipe = collect($d['timeline'])->firstWhere('kind', 'recipe');

        $this->assertNotNull($recipe);
        $this->assertFalse($recipe['tracked']);
        $this->assertSame(0, $d['position']['realized']);
        $this->assertSame($this->row($user)?->realized ?? 0, $d['position']['realized']);
    }

    public function test_the_capped_timeline_is_a_suffix_of_the_uncapped_one_and_totals_do_not_move(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $trades->add($user, 100, 100_000, 100_000, self::T, null, game: Game::RETAIL);
        $n = ItemDetailService::TIMELINE_ROWS + 25;

        for ($i = 1; $i <= $n; $i++) {
            $this->seedSale($user, 100, 3, 1000, self::T + $i);
        }

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame($n + 1, $d['timeline_total']);
        $this->assertCount(ItemDetailService::TIMELINE_ROWS, $d['timeline']);
        $this->assertSame(self::T + $n, $d['timeline'][0]['ts']);
        $this->assertSame(self::T + $n - ItemDetailService::TIMELINE_ROWS + 1, $d['timeline'][ItemDetailService::TIMELINE_ROWS - 1]['ts']);
        // Realized P/L covers the sales that are no longer shown.
        $this->assertSame($n * 3 * (1000 - 1), $d['position']['realized']);
        $this->assertSame($this->row($user)->realized, $d['position']['realized']);
        $this->assertCount($n, $d['sales']);
        $this->assertSame(3 * $n, array_sum(array_column($d['sales'], 'qty')));
    }

    public function test_exactly_the_cap_shows_every_row(): void
    {
        $user = $this->user();
        app(TradesService::class)->add($user, 100, 1000, 1_000_000, self::T, null, game: Game::RETAIL);

        for ($i = 1; $i < ItemDetailService::TIMELINE_ROWS; $i++) {
            $this->seedSale($user, 100, 1, 1000, self::T + $i);
        }

        $d = app(ItemDetailService::class)->forUser($user, 100, game: Game::RETAIL);

        $this->assertSame(ItemDetailService::TIMELINE_ROWS, $d['timeline_total']);
        $this->assertCount(ItemDetailService::TIMELINE_ROWS, $d['timeline']);
        $this->assertSame('buy', end($d['timeline'])['kind']);
    }
}
