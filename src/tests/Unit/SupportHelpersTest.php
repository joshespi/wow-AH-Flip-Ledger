<?php

namespace Tests\Unit;

use App\Support\Game;
use App\Support\Market\BlizzardMarket;
use App\Support\Market\ScanMarket;
use App\Support\Stats;
use App\Support\Utc;
use PHPUnit\Framework\TestCase;

class SupportHelpersTest extends TestCase
{
    public function test_midday_is_noon_utc_of_the_day(): void
    {
        $this->assertSame(Utc::ts('2026-12-01 12:00:00'), Utc::midday('2026-12-01'));
        $this->assertSame(Utc::ts('2026-12-01 00:00:00') + 12 * Utc::HOUR, Utc::midday('2026-12-01'));
    }

    public function test_mean_of_a_sum_and_count_matches_mean_and_rounds_half_up(): void
    {
        $this->assertSame(Stats::mean([1, 2]), Stats::meanOf(3, 2));
        $this->assertSame(2, Stats::meanOf(3, 2));
        $this->assertSame(1, Stats::meanOf(4, 3));
        $this->assertSame(Stats::mean([10, 20, 31]), Stats::meanOf(61, 3));
    }

    public function test_market_source_per_game(): void
    {
        $retail = Game::market(Game::RETAIL);
        $this->assertInstanceOf(BlizzardMarket::class, $retail);
        $this->assertTrue($retail->sharedCatalog());
        $this->assertFalse($retail->ownScans());
        $this->assertTrue($retail->supportsWatchlist());
        $this->assertTrue($retail->hasVolume());

        foreach ([Game::FOREVER, Game::CLASSIC] as $game) {
            $market = Game::market($game);
            $this->assertInstanceOf(ScanMarket::class, $market, $game);
            $this->assertFalse($market->sharedCatalog(), $game);
            $this->assertTrue($market->ownScans(), $game);
            $this->assertFalse($market->supportsWatchlist(), $game);
            $this->assertFalse($market->hasVolume(), $game);
        }
    }
}
