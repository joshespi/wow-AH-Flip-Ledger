<?php

namespace App\Support\Market;

use App\Models\User;
use App\Services\Freshness;
use App\Services\ScanStatsService;
use App\Support\AuctionMarket;
use App\Support\MarketHome;
use App\Support\MarketScope;
use App\Support\MarketStats;
use App\Support\Rows;
use App\Support\Stats;
use App\Support\Utc;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Games with no Blizzard feed: the user's own addon scans (scan_prices, scan_stats) and the
 * user's own names. Per user: anyone can upload, so pooled scans would let one account fake
 * everyone's floor.
 */
final readonly class ScanMarket implements MarketSource
{
    public function __construct(private string $game) {}

    public function statsQuery(User $user, AuctionMarket|MarketScope|null $market = null): Builder
    {
        $query = DB::table('scan_stats as s')->ownedBy($user, 's.user_id')->inGame($this->game, 's.game')->where('s.region', $user->region);
        $market ??= $this->home($user);

        return $market instanceof AuctionMarket ? $market->scope($query, 's.') : $query;
    }

    /** No fetch runs: the home market's newest scan. Scans are only as fresh as the last AH visit, so never stale. */
    public function freshness(User $user, ?int $savedAt): Freshness
    {
        $home = $this->home($user);
        $scan = MarketStats::scans($user, $this->game, $home)->max('taken_at');

        return new Freshness(
            $savedAt,
            $scan === null ? null : Utc::ts($scan),
            false,
            $user->stale_minutes,
            now()->getTimestamp(),
            scans: true,
            market: $home,
        );
    }

    /** Built from the hourly rows (no rollup table): each day with a scan. */
    public function itemDaily(User $user, int $itemId, int $days, AuctionMarket $market): array
    {
        $window = ScanStatsService::window($user, $this->game, $market, [$itemId], $days, ['taken_at', 'floor']);
        $out = [];

        foreach (ScanStatsService::byDay($window[1] ?? []) as $day => $floors) {
            $out[] = ['ts' => Utc::midday($day), 'median' => Stats::median($floors), 'min' => min($floors)];
        }

        return $out;
    }

    public function sparklines(User $user, array $ids, int $days, AuctionMarket $market): array
    {
        $window = ScanStatsService::window($user, $this->game, $market, $ids, $days);
        $out = [];

        foreach (Rows::byItem($window[1] ?? []) as $id => $group) {
            $out[$id] = array_values(array_map(Stats::median(...), ScanStatsService::byDay($group)));
        }

        return $out;
    }

    private function home(User $user): AuctionMarket
    {
        return MarketHome::for($user, $this->game);
    }

    public function sharedCatalog(): bool
    {
        return false;
    }

    public function supportsWatchlist(): bool
    {
        return false;
    }

    public function hasVolume(): bool
    {
        return false;
    }

    public function hasHouses(): bool
    {
        return true;
    }
}
