<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\AddonFeedService;
use App\Support\AddonImportString;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** The import's merge cutoff (saved_at, TSM span) and tracked items with their exact cost. */
class AddonFeedCutoffTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;
    use SeedsUserRows;

    private const ITEM = 238371;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    /** @return array<string, mixed> */
    private function feed(string $game = Game::RETAIL): array
    {
        return app(AddonFeedService::class)->forUser($this->user->fresh(), $game);
    }

    public function test_saved_at_is_the_newest_addon_files_time_not_a_tsm_files(): void
    {
        $this->addon([AddonFile::sale(self::T + 100, self::ITEM, 1, 5000)]);
        $this->tsm([['i:'.self::ITEM, 1, 100, self::T + 5000, 'Auction']], self::T + 20 * self::DAY);

        $feed = $this->feed();

        $this->assertSame(self::T + 10 * self::DAY, $feed['saved_at']);
        $this->assertSame([Utc::ts($this->span()[0]), Utc::ts($this->span()[1])], $feed['tsm_span']);
        $this->assertSame(self::T + 20 * self::DAY, $feed['tsm_span'][1]);
    }

    public function test_without_an_addon_upload_there_is_no_saved_at(): void
    {
        $this->tsm([['i:'.self::ITEM, 1, 100, self::T + 5000, 'Auction']]);
        $this->seedUpload($this->user, Upload::STATUS_FAILED, ['file_mtime' => Utc::sql(self::T + 30 * self::DAY), 'counts' => ['covered_by_tsm' => 0]]);
        $this->seedUpload($this->user, extra: ['game' => Game::FOREVER, 'file_mtime' => Utc::sql(self::T + 30 * self::DAY), 'counts' => ['covered_by_tsm' => 0]]);

        $feed = $this->feed();

        $this->assertNull($feed['saved_at'], 'a failed upload or another game does not count');
        $this->assertNotNull($feed['tsm_span']);
        $this->assertNull(app(AddonFeedService::class)->forUser(User::factory()->create(), game: Game::RETAIL)['tsm_span']);
    }

    public function test_tracked_items_carry_the_exact_cost_of_held_stock_and_the_sold_flag(): void
    {
        $this->seedBuy($this->user, 10, 3, 1000, self::T);        // held: avg 333.33, cost exact
        $this->seedBuy($this->user, 11, 2, 500, self::T + 10);    // sold out, still tracked
        $this->seedSale($this->user, 11, 2, 400, self::T + 20);
        $this->seedExpired($this->user, 12, self::T + 30);        // expiry only: not tracked
        $this->seedBuy($this->user, 13, 1, 100, self::T, Game::FOREVER);
        $this->seedBuy(User::factory()->create(), 14, 1, 100, self::T);

        $feed = $this->feed();

        $this->assertSame([
            ['item_id' => 10, 'cost' => 1000, 'sold' => false],
            ['item_id' => 11, 'cost' => null, 'sold' => true],
        ], $feed['tracked']);
        $this->assertSame(333, $feed['positions'][0]['avg_cost'], 'the rounded average, which the exact cost replaces');

        $entries = explode(';', explode(':', AddonImportString::encode($feed))[11]);
        $this->assertContains('-10,,0,0,0,,1000,1,,,,', $entries);
        $this->assertContains('-11,,0,0,0,1,,1,,,,', $entries);
        $this->assertContains('-12,,1,1,0,,,,,,,', $entries, 'an expiry-only item is sent untracked');
    }
}
