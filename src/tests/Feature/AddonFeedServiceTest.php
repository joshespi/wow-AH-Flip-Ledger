<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AddonFeedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\LoadsLedgerFixture;
use Tests\TestCase;

/** What /wfl import carries: AddonFeedService::forUser, encoded by AddonImportString. */
class AddonFeedServiceTest extends TestCase
{
    use LoadsLedgerFixture;
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function feed(User $user): array
    {
        return app(AddonFeedService::class)->forUser($user->fresh());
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
}
