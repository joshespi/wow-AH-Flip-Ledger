<?php

namespace App\Support;

/**
 * What LedgerService::run() returns.
 *
 * items: keyed by item id. bq/bc bought qty/cost, sq/sr sold qty/net revenue, pnl realized,
 * oq/orev own-stock qty/revenue, inv/cost still held qty/cost basis.
 *
 * @phpstan-type Position array{bq: int, bc: int, sq: int, sr: int, pnl: int, oq: int, orev: int, inv: int, cost: int}
 */
final class LedgerResult
{
    /**
     * @param  array<int|string, Position>  $items
     * @param  array<int, int>  $craftCosts  craft id => copper its ingredients cost
     * @param  array<int, array{sold: int, profit: int}>  $recipeStats  recipe id => units of its crafts sold and their P/L
     * @param  array<int, array<int|string, int>>  $shortages  craft id => ingredient => units used but not held
     * @param  list<array{0: int, 1: int, 2: bool, 3: string}>  $pnlEvents  [ts, copper, is a sale, house (sales and lost deposits; '' unknown or no auction)] per sale, correction, deposit or recipe that moved P/L (only when asked)
     * @param  int  $depositsLost  lost deposits the ledger counted (recipes excluded)
     */
    public function __construct(
        public array $items,
        public array $craftCosts,
        public array $recipeStats,
        public array $shortages,
        public array $pnlEvents,
        public int $depositsLost,
    ) {}
}
