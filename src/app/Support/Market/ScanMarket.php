<?php

namespace App\Support\Market;

use App\Models\User;
use App\Services\Freshness;
use App\Services\ScanStatsService;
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

    public function statsQuery(User $user): Builder
    {
        return DB::table('scan_stats as s')->ownedBy($user, 's.user_id')->inGame($this->game, 's.game')->where('s.region', $user->region);
    }

    /** No fetch runs: the user's newest scan. Scans are only as fresh as the last AH visit, so never stale. */
    public function freshness(User $user, ?int $savedAt): Freshness
    {
        $scan = MarketStats::scans($user, $this->game)->max('taken_at');

        return new Freshness(
            $savedAt,
            $scan === null ? null : Utc::ts($scan),
            null,
            false,
            $user->stale_minutes,
            now()->getTimestamp(),
            scans: true,
        );
    }

    /** Built from the hourly rows (no rollup table): each day with a scan. */
    public function itemDaily(User $user, int $itemId, int $days): array
    {
        $window = ScanStatsService::window($user, $this->game, [$itemId], $days, ['taken_at', 'floor']);
        $out = [];

        foreach (ScanStatsService::byDay($window[1] ?? []) as $day => $floors) {
            $out[] = ['ts' => Utc::midday($day), 'median' => Stats::median($floors), 'min' => min($floors)];
        }

        return $out;
    }

    public function sparklines(User $user, array $ids, int $days): array
    {
        $window = ScanStatsService::window($user, $this->game, $ids, $days);
        $out = [];

        foreach (Rows::byItem($window[1] ?? []) as $id => $group) {
            $out[$id] = array_values(array_map(Stats::median(...), ScanStatsService::byDay($group)));
        }

        return $out;
    }

    public function sharedCatalog(): bool
    {
        return false;
    }

    public function ownScans(): bool
    {
        return true;
    }

    public function supportsWatchlist(): bool
    {
        return false;
    }

    public function hasVolume(): bool
    {
        return false;
    }
}
