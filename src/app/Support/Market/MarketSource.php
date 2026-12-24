<?php

namespace App\Support\Market;

use App\Models\User;
use App\Services\Freshness;
use App\Support\AuctionMarket;
use App\Support\MarketScope;
use Illuminate\Database\Query\Builder;

/**
 * Where a game's market data comes from: Blizzard's shared feed and catalog (Retail) or the user's
 * own addon scans and names (the others). Get one with Game::market(); ask it instead of
 * branching on the game.
 */
interface MarketSource
{
    /**
     * Stats rows aliased `s` (the item_stats columns) in the user's region. In a game with houses
     * $market is one market (null: the home market), or all of them, when an item has a row in each.
     */
    public function statsQuery(User $user, AuctionMarket|MarketScope|null $market = null): Builder;

    /** The header's "Prices" line; $savedAt is the newest upload's file time. */
    public function freshness(User $user, ?int $savedAt): Freshness;

    /**
     * Median and lowest floor per day for one item, the last $days days held, oldest first.
     * One market's (AuctionMarket::unknown() in a game without houses).
     *
     * @return list<array{ts: int, median: int, min: int}> ts is midday UTC
     */
    public function itemDaily(User $user, int $itemId, int $days, AuctionMarket $market): array;

    /**
     * The last $days daily median floors per item, oldest first. $market as in itemDaily().
     *
     * @param  list<int>  $ids
     * @return array<int, list<int>>
     */
    public function sparklines(User $user, array $ids, int $days, AuctionMarket $market): array;

    /** Whether the shared item catalog (Blizzard's names) names this game's items, next to the user's own. */
    public function sharedCatalog(): bool;

    /** Watchlist, alerts and the addon feed's watch rows. */
    public function supportsWatchlist(): bool;

    /** Whether stats carry a sold-per-day estimate. */
    public function hasVolume(): bool;

    /** Whether prices are kept per auction house (AuctionMarket); else the game is one market. */
    public function hasHouses(): bool;
}
