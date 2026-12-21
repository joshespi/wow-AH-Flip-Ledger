<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AddonFeedService;
use App\Support\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\LoadsLedgerFixture;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** What /wfl import carries: AddonFeedService::forUser, encoded by AddonImportString. */
class AddonFeedServiceTest extends TestCase
{
    use LoadsLedgerFixture;
    use RefreshDatabase;
    use SeedsUserRows;

    /** @return array<string, mixed> */
    private function feed(User $user): array
    {
        return app(AddonFeedService::class)->forUser($user->fresh(), game: Game::RETAIL);
    }

    public function test_it_returns_the_owners_open_positions_with_exact_and_derived_fields(): void
    {
        $user = $this->fixtureUser(prices: true);
        $this->seedFetchRun('ok', time() - 300, time() - 600);

        $r = $this->feed($user);

        $this->assertSame('retail', $r['game']);
        $this->assertEquals(15, $r['margin']);
        $this->assertFalse($r['prices_stale']);
        foreach (['generated_at', 'through', 'prices_at', 'summary', 'truncated', 'positions'] as $key) {
            $this->assertArrayHasKey($key, $r);
        }
        foreach (['realized', 'unrealized', 'stock_at_floor'] as $key) {
            $this->assertArrayHasKey($key, $r['summary']);
        }

        $this->assertNotEmpty($r['positions']);

        foreach ($r['positions'] as $p) {
            $this->assertGreaterThan(0, $p['held']);
        }
    }

    public function test_derived_fields_are_null_while_collecting_data(): void
    {
        $positions = $this->feed($this->fixtureUser(prices: true))['positions'];

        // Swarmer and Glimmerline have 5 and 3 days of history: floors are real, derived numbers are not.
        $collecting = array_values(array_filter($positions, fn (array $p) => ! $p['stats_ready']));
        $this->assertNotEmpty($collecting);

        foreach ($collecting as $p) {
            $this->assertNull($p['recent']);
            $this->assertNull($p['typical']);
            $this->assertNull($p['market']);
        }

        $this->assertNotEmpty(array_filter($collecting, fn (array $p) => $p['floor'] !== null));
        $this->assertNotEmpty(array_filter($positions, fn (array $p) => $p['stats_ready']));
    }

    public function test_it_never_includes_another_users_rows(): void
    {
        $this->fixtureUser(prices: true);

        $r = $this->feed(User::factory()->create());

        $this->assertSame([], $r['positions']);
        $this->assertNull($r['through']);
    }

    public function test_the_feed_is_capped_and_says_so(): void
    {
        config(['ledger.addon.max_positions' => 1]);

        $r = $this->feed($this->fixtureUser(prices: true));

        $this->assertCount(1, $r['positions']);
        $this->assertTrue($r['truncated']);
    }

    /** @return array<int, array<string, mixed>> */
    private function expiries(User $user, string $game = Game::RETAIL): array
    {
        return array_column(app(AddonFeedService::class)->forUser($user->fresh(), $game)['expiries'], null, 'item_id');
    }

    public function test_expiries_count_auctions_since_the_newest_sale(): void
    {
        $user = User::factory()->create();
        $t = 1764000000;
        $this->seedExpired($user, 10, $t, qty: 20);
        $this->seedExpired($user, 10, $t + 100);
        $this->seedSale($user, 10, 1, 500, $t + 200);
        $this->seedSale($user, 10, 1, 500, $t + 150);
        $this->seedExpired($user, 10, $t + 200);
        $this->seedExpired($user, 10, $t + 300, qty: 5);
        $this->seedExpired($user, 10, $t + 400);

        // The expiry at the sale's own second is not after it.
        $this->assertSame(
            ['item_id' => 10, 'since' => 2, 'total' => 5, 'last_expired_at' => $t + 400, 'sold' => true],
            $this->expiries($user)[10],
        );
    }

    public function test_a_never_sold_item_counts_every_expiry(): void
    {
        $user = User::factory()->create();
        $this->seedExpired($user, 11, 1764000000);
        $this->seedExpired($user, 11, 1764000500);

        $this->assertSame(
            ['item_id' => 11, 'since' => 2, 'total' => 2, 'last_expired_at' => 1764000500, 'sold' => false],
            $this->expiries($user)[11],
        );
    }

    public function test_items_without_expiries_are_left_out(): void
    {
        $user = User::factory()->create();
        $this->seedSale($user, 12, 1, 500, 1764000000);
        $this->seedExpired($user, 13, 1764000000);
        $this->seedSale($user, 13, 1, 500, 1764000100);

        $e = $this->expiries($user);

        $this->assertSame([13], array_keys($e));
        $this->assertSame(0, $e[13]['since'], 'sold since: kept for its all-time count');
        $this->assertSame(1, $e[13]['total']);
    }

    public function test_only_an_auction_sale_resets_the_count(): void
    {
        $user = User::factory()->create();
        $this->seedExpired($user, 15, 1764000000);
        $this->seedSale($user, 15, 1, 500, 1764000100, source: 'Vendor');

        $e = $this->expiries($user)[15];

        $this->assertSame(1, $e['since'], 'a vendor sale is not an auction sale, as on the item page');
        $this->assertFalse($e['sold']);
    }

    public function test_expiries_are_scoped_to_the_user_and_game(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->seedExpired($user, 14, 1764000000);
        $this->seedExpired($user, 14, 1764000100, Game::FOREVER);
        $this->seedSale($user, 14, 1, 500, 1764000200, Game::FOREVER);
        $this->seedExpired($other, 14, 1764000300);
        $this->seedSale($other, 14, 1, 500, 1764000050);

        $retail = $this->expiries($user)[14];
        $this->assertSame(1, $retail['total']);
        $this->assertSame(1, $retail['since'], "another user's or game's sale does not reset it");
        $this->assertSame(1764000000, $retail['last_expired_at']);
        $this->assertFalse($retail['sold']);

        $forever = $this->expiries($user, Game::FOREVER)[14];
        $this->assertSame(1, $forever['total']);
        $this->assertSame(0, $forever['since']);
        $this->assertTrue($forever['sold']);

        $this->assertSame([], $this->expiries(User::factory()->create()));
    }

    public function test_expiries_are_capped_newest_first(): void
    {
        config(['ledger.addon.max_positions' => 2]);
        $user = User::factory()->create();
        $this->seedExpired($user, 20, 1764000000);
        $this->seedExpired($user, 21, 1764000300);
        $this->seedExpired($user, 23, 1764000200);
        $this->seedExpired($user, 22, 1764000200);

        $this->assertSame([21, 22], array_keys($this->expiries($user)));
    }
}
