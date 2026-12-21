<?php

namespace App\Support\Market;

use App\Models\User;
use App\Services\Freshness;
use Illuminate\Database\Query\Builder;

/**
 * Where a game's market data comes from: Blizzard's shared feed and catalog (Retail) or the user's
 * own addon scans and names (the others). Get one with Game::market(); ask it instead of
 * branching on the game.
 */
interface MarketSource
{
    /** Stats rows aliased `s` (the item_stats columns) in the user's region. */
    public function statsQuery(User $user): Builder;

    /** The header's "Prices" line; $savedAt is the newest upload's file time. */
    public function freshness(User $user, ?int $savedAt): Freshness;

    /**
     * Median and lowest floor per day for one item, the last $days days held, oldest first.
     *
     * @return list<array{ts: int, median: int, min: int}> ts is midday UTC
     */
    public function itemDaily(User $user, int $itemId, int $days): array;

    /**
     * The last $days daily median floors per item, oldest first.
     *
     * @param  list<int>  $ids
     * @return array<int, list<int>>
     */
    public function sparklines(User $user, array $ids, int $days): array;

    /** Whether the shared item catalog (Blizzard's names) names this game's items, next to the user's own. */
    public function sharedCatalog(): bool;

    /** Whether prices are the user's own uploaded scans (stored at ingest; a held item may have none). */
    public function ownScans(): bool;

    /** Watchlist, alerts and the addon feed's watch rows. */
    public function supportsWatchlist(): bool;

    /** Whether stats carry a sold-per-day estimate. */
    public function hasVolume(): bool;
}
