<?php

namespace App\Services;

use App\Models\User;
use App\Support\AuctionMarket;
use App\Support\Game;
use App\Support\MarketHome;
use App\Support\MarketStats;

/** One item's prices in every market the user scanned, for comparing auction houses. */
class ItemMarketsService
{
    /**
     * Each market with prices for the item, the home market first; empty for a game without houses.
     * `stat` is its scan_stats row (read it through MarketStats: each market has its own days of
     * data), null when its scans are older than the stats window. `daily` ends at that market's own
     * newest scan of the item.
     *
     * @return list<array{market: AuctionMarket, home: bool, stat: ?object, daily: list<array{ts: int, median: int, min: int}>}>
     */
    public function forItem(User $user, string $game, int $itemId, int $days = ItemDetailService::CHART_DAYS): array
    {
        $source = Game::market($game);

        if (! $source->hasHouses()) {
            return [];
        }

        ['home' => $home, 'options' => $markets] = MarketHome::choices($user, $game);
        // Stable: the others stay in display order.
        usort($markets, fn (AuctionMarket $a, AuctionMarket $b): int => $b->is($home) <=> $a->is($home));
        $out = [];

        foreach ($markets as $market) {
            $stat = MarketStats::forItems($user, $game, [$itemId], $market)[$itemId] ?? null;
            $daily = $source->itemDaily($user, $itemId, $days, $market);

            if ($stat !== null || $daily !== []) {
                $out[] = ['market' => $market, 'home' => $market->is($home), 'stat' => $stat, 'daily' => $daily];
            }
        }

        return $out;
    }
}
