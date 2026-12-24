<?php

namespace App\Services;

use App\Support\AuctionHouse;
use App\Support\Game;

/** Realized P/L split by auction house. Input is Portfolio::$realizedEvents, so the rows add up to the portfolio's realized figure. */
class RealizedHousesService
{
    /**
     * One row per house with events, in display order, then (house '') everything without one:
     * auctions whose house is unknown, and write-offs, vendor sales and recipes. `sales` counts the
     * sales that booked P/L. Empty for a game without houses and when no event has a known one.
     *
     * @param  list<array{int, int, bool, string}>  $events
     * @return list<array{house: string, pnl: int, sales: int}>
     */
    public function split(string $game, array $events): array
    {
        if (! Game::market($game)->hasHouses()) {
            return [];
        }

        // Keyed in display order, the house-less row last.
        $rows = array_fill_keys([...AuctionHouse::HOUSES, AuctionHouse::UNKNOWN], null);

        foreach ($events as [, $copper, $sale, $house]) {
            $rows[$house] ??= ['house' => $house, 'pnl' => 0, 'sales' => 0];
            $rows[$house]['pnl'] += $copper;
            $rows[$house]['sales'] += $sale ? 1 : 0;
        }

        $rows = array_values(array_filter($rows));

        return AuctionHouse::valid($rows[0]['house'] ?? null) ? $rows : [];
    }
}
