<?php

namespace App\Support;

use App\Models\User;

/**
 * Which market a view that shows one number per item uses: the user's home market, else the one
 * scanned last. The only resolver. Nothing is remembered between calls (an ingest or a save would
 * make it stale): resolve once and pass the market down. HomeMarketService saves it.
 */
final class MarketHome
{
    public static function for(User $user, string $game): AuctionMarket
    {
        if (! Game::market($game)->hasHouses()) {
            return AuctionMarket::unknown();
        }

        if (($stored = self::stored($user, $game)) !== null) {
            return $stored;
        }

        return self::newest($user, $game, self::scanned($user, $game));
    }

    /**
     * for() and options() from one read of the scans.
     *
     * @return array{home: AuctionMarket, options: list<AuctionMarket>}
     */
    public static function choices(User $user, string $game): array
    {
        if (! Game::market($game)->hasHouses()) {
            return ['home' => AuctionMarket::unknown(), 'options' => []];
        }

        $scanned = self::scanned($user, $game);
        $stored = self::stored($user, $game);
        $options = array_column($scanned, 'market');

        if ($stored !== null && ! $stored->in($options)) {
            $options[] = $stored;
            usort($options, AuctionMarket::compare(...));
        }

        return ['home' => $stored ?? self::newest($user, $game, $scanned), 'options' => $options];
    }

    /** The market the user chose, scanned or not; null when none (or not a market). */
    public static function stored(User $user, string $game): ?AuctionMarket
    {
        $homes = $user->home_markets;

        return is_array($homes) ? AuctionMarket::parse($homes[$game] ?? null) : null;
    }

    /**
     * The markets a user can choose from: those with scans and the stored home. Empty for a game
     * without houses.
     *
     * @return list<AuctionMarket>
     */
    public static function options(User $user, string $game): array
    {
        return self::choices($user, $game)['options'];
    }

    /**
     * The market scanned last. `taken_at` is the hour, so markets of the same hour are told apart by
     * their scans' own times; still equal, the first in display order.
     *
     * @param  array<string, array{market: AuctionMarket, taken_at: string}>  $scanned
     */
    private static function newest(User $user, string $game, array $scanned): AuctionMarket
    {
        if ($scanned === []) {
            return AuctionMarket::unknown();
        }

        $hour = max(array_column($scanned, 'taken_at'));
        $last = array_column(array_filter($scanned, fn (array $m): bool => $m['taken_at'] === $hour), 'market');

        if (count($last) === 1) {
            return $last[0];
        }

        $times = array_map(fn (AuctionMarket $m): string => (string) MarketStats::scans($user, $game, $m)->where('taken_at', $hour)->max('scanned_at'), $last);

        return $last[array_search(max($times), $times, true)];
    }

    /**
     * Markets with their newest scan, in display order. Once every scan is pruned, the stats that
     * are left say it.
     *
     * @return array<string, array{market: AuctionMarket, taken_at: string}>
     */
    private static function scanned(User $user, string $game): array
    {
        return MarketStats::newestScans($user, $game) ?: MarketStats::newestStats($user, $game);
    }
}
