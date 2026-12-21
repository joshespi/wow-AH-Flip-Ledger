<?php

namespace Tests\Feature;

use App\Livewire\Crafts;
use App\Livewire\Recipes;
use App\Livewire\Trades;
use App\Models\User;
use App\Services\TradesService;
use App\Support\Game;
use App\Support\ItemName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\SeedsMarketData;
use Tests\TestCase;

/** One set of name rules for every item box: suggestions and typed names agree. */
class ItemNameLookupTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;

    private function named(User $user, string $game, int $id, string $name): void
    {
        DB::table('user_item_names')->insert(['user_id' => $user->id, 'game' => $game, 'item_id' => $id, 'name' => $name]);
    }

    private function refused(?User $user, string $game, string $text, string $message): void
    {
        try {
            ItemName::resolve($user, $game, $text);
            $this->fail("\"{$text}\" resolved");
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_ids_names_and_aliases_resolve_by_the_shown_name(): void
    {
        $this->seedItem(100, 'Practically Pork');
        $this->seedItem(200, 'Ore');
        $user = User::factory()->create();
        $this->named($user, Game::RETAIL, 100, 'My Pork');

        $this->assertSame(42, ItemName::resolve($user, Game::RETAIL, ' i:42 '));
        $this->assertSame(100, ItemName::resolve($user, Game::RETAIL, 'my pork'));
        $this->assertSame(200, ItemName::resolve($user, Game::RETAIL, 'ORE'));
        // The catalog name the user's own replaced still works while nothing else shows it.
        $this->assertSame(100, ItemName::resolve($user, Game::RETAIL, 'Practically Pork'));
        $this->refused($user, Game::RETAIL, 'Nope', 'No item named');
    }

    public function test_a_name_two_items_show_needs_an_id(): void
    {
        $this->seedItem(100, 'Pork');
        $this->seedItem(300, 'Ore');
        $user = User::factory()->create();
        // Item 300's own name collides with item 100's catalog name.
        $this->named($user, Game::RETAIL, 300, 'Pork');

        $this->refused($user, Game::RETAIL, 'Pork', 'matches several items');
        $this->assertSame([100 => 'Pork', 300 => 'Pork'], ItemName::search($user, Game::RETAIL, 'por', 8));
    }

    public function test_an_alias_never_beats_an_item_that_shows_the_name(): void
    {
        $this->seedItem(100, 'Pork');
        $user = User::factory()->create();
        $this->named($user, Game::RETAIL, 100, 'Bacon');
        $this->named($user, Game::RETAIL, 200, 'Pork');

        $this->assertSame(200, ItemName::resolve($user, Game::RETAIL, 'Pork'));
    }

    public function test_other_games_never_use_the_retail_catalog(): void
    {
        $this->seedItem(100, 'Practically Pork');
        $user = User::factory()->create();
        $this->named($user, Game::FOREVER, 6522, 'Deviate Fish');
        $this->named($user, Game::RETAIL, 7000, 'Deviate Fish');

        $this->refused($user, Game::FOREVER, 'Practically Pork', 'No item named');
        $this->assertSame(6522, ItemName::resolve($user, Game::FOREVER, 'deviate fish'));
        $this->assertSame([], ItemName::search($user, Game::FOREVER, 'pork', 8));
        $this->assertSame([6522 => 'Deviate Fish'], ItemName::search($user, Game::FOREVER, 'fish', 8));
    }

    public function test_the_buy_box_suggests_from_the_active_game(): void
    {
        $this->seedItem(100, 'Retail Ore');
        $user = User::factory()->create(['enabled_games' => Game::FOREVER, 'game_view' => Game::FOREVER]);
        $this->named($user, Game::FOREVER, 6522, 'Deviate Fish');

        Livewire::actingAs($user)->test(Trades::class)
            ->set('item', 'reta')->assertDontSee('Retail Ore')
            ->set('item', 'devi')->assertSee('Deviate Fish')
            ->call('pick', 6522)->assertSet('item', 'i:6522')->assertSee('Deviate Fish');
    }

    public function test_the_recipe_box_suggests_and_saves_the_shown_name(): void
    {
        $this->seedItem(400, 'Potion');
        $user = User::factory()->create();
        $this->named($user, Game::RETAIL, 400, 'Big Potion');

        Livewire::actingAs($user)->test(Recipes::class)
            ->set('item', 'big')->assertSee('Big Potion')
            ->call('pick', 400)->assertSet('item', 'i:400')
            ->set('item', 'Big Potion')->set('name', 'Recipe: Big Potion')->set('cost', '5g')
            ->call('save')->assertHasNoErrors();

        $this->assertSame(400, (int) DB::table('recipes')->value('item_id'));
    }

    public function test_without_a_user_only_the_retail_catalog_counts(): void
    {
        $this->seedItem(100, 'Pork');
        $this->seedItem(200, 'Ore');
        $this->seedItem(201, 'Ore');
        $this->named(User::factory()->create(), Game::RETAIL, 300, 'Mine');

        $this->assertSame(100, ItemName::resolve(null, Game::RETAIL, 'PORK'));
        $this->assertSame(7, ItemName::resolve(null, Game::RETAIL, 'i:7'));
        $this->refused(null, Game::RETAIL, 'Mine', 'No item named');
        $this->refused(null, Game::RETAIL, 'Ore', 'matches several items');
    }

    public function test_a_catalog_name_two_items_share_is_refused_renamed_or_not(): void
    {
        $this->seedItem(100, 'Ore');
        $this->seedItem(101, 'Ore');
        $user = User::factory()->create();

        $this->refused($user, Game::RETAIL, 'Ore', 'matches several items');

        $this->named($user, Game::RETAIL, 100, 'Copper');
        $this->named($user, Game::RETAIL, 101, 'Tin');
        // Nothing shows "Ore" any more, and two catalog items have it: still refused.
        $this->refused($user, Game::RETAIL, 'Ore', 'No item named');
    }

    public function test_search_treats_like_wildcards_as_text(): void
    {
        $this->seedItem(100, 'Ore');
        $this->seedItem(200, '50% Pork');
        $user = User::factory()->create();

        $this->assertSame([200 => '50% Pork'], ItemName::search($user, Game::RETAIL, '%', 8));
        $this->assertSame([], ItemName::search($user, Game::RETAIL, '_', 8));
    }

    public function test_the_picker_ignores_bad_ids_and_short_queries_and_caps_its_choices(): void
    {
        foreach (range(1, 10) as $i) {
            $this->seedItem(100 + $i, "Ore {$i}");
        }
        $box = Livewire::actingAs(User::factory()->create())->test(Trades::class);
        $picker = fn (string $text) => $box->set('item', $text)->instance()->itemPicker($text);

        foreach (['i:0', '99999999999'] as $bad) {
            $this->assertSame(['selected' => null, 'choices' => []], array_intersect_key($picker($bad), ['selected' => 0, 'choices' => 0]), $bad);
        }
        $this->assertSame([], $picker('o')['choices'], 'one letter searches nothing');
        $this->assertCount(8, $picker('ore')['choices']);
        $this->assertSame('Ore 3', $picker('i:103')['selected']['name']);
    }

    public function test_the_item_box_still_suggests_while_a_buy_is_edited(): void
    {
        $this->seedItem(100, 'Ore');
        $user = User::factory()->create();
        $trade = app(TradesService::class)->add($user, 100, 1, 100, time() - 60, null, game: Game::RETAIL);

        Livewire::actingAs($user)->test(Trades::class)
            ->call('edit', $trade->id)->set('item', 'or')->assertSee('Suggested items');
    }

    public function test_only_the_box_that_changed_searches_the_catalog(): void
    {
        $this->seedItem(100, 'Ore');
        $box = Livewire::actingAs(User::factory()->create())->test(Trades::class)->set('item', 'or')->assertSee('Suggested items');

        DB::enableQueryLog();
        $box->set('qty', '5')->assertSee('Suggested items');
        $searches = array_filter(DB::getQueryLog(), fn (array $q) => str_contains(strtolower($q['query']), ' like '));
        DB::disableQueryLog();

        $this->assertSame([], array_values($searches), 'another field re-ran no search, and the choices stayed');
        $this->assertSame([], $box->set('item', 'ore x')->instance()->itemPicker('ore x')['choices']);
    }

    public function test_the_craft_form_looks_up_every_entered_name_at_once(): void
    {
        foreach (range(1, 5) as $i) {
            $this->seedItem(100 + $i, "Ore {$i}");
        }
        $box = Livewire::actingAs(User::factory()->create())->test(Crafts::class)
            ->set('ingredients', array_map(fn ($i) => ['item' => 'i:'.(100 + $i), 'qty' => '1', 'vendor' => false, 'price' => ''], range(1, 5)));

        DB::enableQueryLog();
        $box->set('made', '2')->assertSee('Ore 5');
        $lookups = array_filter(DB::getQueryLog(), fn (array $q) => str_starts_with($q['query'], 'select "name", "item_id" from "user_item_names"'));
        DB::disableQueryLog();

        $this->assertCount(1, $lookups, 'one name lookup for five boxes');
    }
}
