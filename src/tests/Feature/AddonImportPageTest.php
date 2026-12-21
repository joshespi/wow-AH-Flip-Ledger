<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AddonFeedService;
use App\Services\PositionsService;
use App\Support\AddonImportString;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\LoadsLedgerFixture;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class AddonImportPageTest extends TestCase
{
    use LoadsLedgerFixture;
    use RefreshDatabase;
    use SeedsUserRows;

    public function test_it_shows_the_active_games_string(): void
    {
        $this->freezeTime();
        $user = $this->fixtureUser(prices: true);
        $feed = app(AddonFeedService::class)->forUser($user, game: Game::RETAIL);

        $this->actingAs($user)->get('/addon/import')->assertOk()
            ->assertSee(e(AddonImportString::encode($feed)), false)
            ->assertSee('/wfl import');

        $open = app(PositionsService::class)->forUser($user, game: Game::RETAIL)->open();
        $this->assertSame(array_map(fn ($p) => $p->itemId, $open), array_column($feed['positions'], 'item_id'));
        $this->assertSame('retail', $feed['game']);
    }

    public function test_through_is_the_games_newest_log_row(): void
    {
        $user = $this->fixtureUser();
        $at = Utc::ts('2030-01-02 03:04:05');
        $this->seedSale($user, self::WYRMFISH, 1, 100, $at);
        $this->seedSale($user, self::WYRMFISH, 1, 100, $at + 99, Game::FOREVER);

        $feeds = app(AddonFeedService::class);

        $this->assertSame($at, $feeds->forUser($user, game: Game::RETAIL)['through']);
        $this->assertSame($at + 99, $feeds->forUser($user, Game::FOREVER)['through']);
        $this->assertNull($feeds->forUser($user, Game::CLASSIC)['through']);
    }

    public function test_through_counts_a_lost_deposit_newer_than_every_log_row(): void
    {
        $user = $this->fixtureUser();
        $at = Utc::ts('2030-01-02 03:04:05');
        $this->seedSale($user, self::WYRMFISH, 1, 100, $at);
        DB::table('ah_deposits')->insert(['user_id' => $user->id, 'game' => Game::RETAIL, 'realm' => 'Area52', 'item_id' => self::WYRMFISH,
            'qty' => 1, 'lost_copper' => 50, 'at' => Utc::sql($at + 60), 'dedupe_key' => str_repeat('d', 40)]);

        // The addon must not replay that deposit "since import": the site already booked it.
        $this->assertSame($at + 60, app(AddonFeedService::class)->forUser($user, game: Game::RETAIL)['through']);
    }

    public function test_a_capped_feed_says_so_on_the_page(): void
    {
        config(['ledger.addon.max_positions' => 1]);
        $user = $this->fixtureUser(prices: true);

        $this->actingAs($user)->get('/addon/import')->assertOk()
            ->assertSee('1 positions')->assertSee('Only your first 1 positions fit.');
    }

    public function test_a_user_without_positions_gets_an_empty_list(): void
    {
        $user = User::factory()->create();
        // The string carries generated_at: keep it the same for the page's encode below.
        $this->freezeSecond();

        $string = AddonImportString::encode(app(AddonFeedService::class)->forUser($user, game: Game::RETAIL));

        $this->assertMatchesRegularExpression('/:0:0:0:0::[0-9a-f]{8}$/', $string);
        $this->actingAs($user)->get('/addon/import')->assertOk()->assertSee(e($string), false);
    }

    public function test_it_follows_the_game_switch(): void
    {
        $user = $this->fixtureUser(attributes: ['enabled_games' => 'retail,forever']);

        $this->actingAs($user)->withSession(['game_view' => Game::FOREVER])->get('/addon/import')->assertOk()
            ->assertSee('WFL1:forever:', false)
            ->assertSee('own auction house scans');
    }

    public function test_a_game_that_is_not_enabled_falls_back_to_one_that_is(): void
    {
        $user = $this->fixtureUser();

        $this->actingAs($user)->withSession(['game_view' => Game::CLASSIC])->get('/addon/import')->assertOk()
            ->assertSee('WFL1:retail:', false);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/addon/import')->assertRedirect('/login');
    }
}
