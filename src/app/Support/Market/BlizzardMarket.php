<?php

namespace App\Support\Market;

use App\Models\FetchRun;
use App\Models\User;
use App\Services\Freshness;
use App\Support\AuctionMarket;
use App\Support\MarketScope;
use App\Support\Utc;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Retail: Blizzard's commodity feed (item_stats, price_daily, fetch_runs) and the shared catalog. */
final class BlizzardMarket implements MarketSource
{
    public function statsQuery(User $user, AuctionMarket|MarketScope|null $market = null): Builder
    {
        return DB::table('item_stats as s')->where('s.region', $user->region);
    }

    public function freshness(User $user, ?int $savedAt): Freshness
    {
        // Uses the (region, started_at) index; item_stats would mean scanning a whole region.
        [$last, $good] = FetchRun::latestPair($user->region);

        return new Freshness(
            $savedAt,
            $good?->pricesAt(),
            $last?->status === FetchRun::STATUS_FAILED,
            $user->stale_minutes,
            now()->getTimestamp(),
        );
    }

    /** Anchored at the item's newest day held, not the clock. */
    public function itemDaily(User $user, int $itemId, int $days, AuctionMarket $market): array
    {
        $region = $user->region;
        $newest = DB::table('price_daily')->where('region', $region)->where('item_id', $itemId)->max('day');
        $out = [];

        if ($newest !== null) {
            $from = Utc::day(Utc::daysAgo($days - 1, Utc::ts($newest)));

            foreach (DB::table('price_daily')->where('region', $region)->where('item_id', $itemId)->where('day', '>=', $from)
                ->orderBy('day')->get(['day', 'floor_median', 'floor_min']) as $d) {
                // Midday UTC, so the point sits inside its day.
                $out[] = ['ts' => Utc::midday(Utc::dayOf((string) $d->day)), 'median' => (int) $d->floor_median, 'min' => (int) $d->floor_min];
            }
        }

        return $out;
    }

    /** Anchored at the region's newest day held. */
    public function sparklines(User $user, array $ids, int $days, AuctionMarket $market): array
    {
        $region = $user->region;
        $newest = DB::table('price_daily')->where('region', $region)->max('day');

        if ($newest === null) {
            return [];
        }

        $out = [];

        foreach (DB::table('price_daily')->where('region', $region)->whereIn('item_id', $ids)
            ->where('day', '>=', Utc::day(Utc::daysAgo($days - 1, Utc::ts($newest))))
            ->orderBy('item_id')->orderBy('day')->get(['item_id', 'floor_median']) as $d) {
            $out[(int) $d->item_id][] = (int) $d->floor_median;
        }

        return $out;
    }

    public function sharedCatalog(): bool
    {
        return true;
    }

    public function supportsWatchlist(): bool
    {
        return true;
    }

    public function hasVolume(): bool
    {
        return true;
    }

    public function hasHouses(): bool
    {
        return false;
    }
}
