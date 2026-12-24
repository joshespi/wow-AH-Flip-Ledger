<?php

namespace App\Support;

/**
 * What LedgerService::run() replays. Item ids are only used as array keys, so any int or string id works.
 *
 * - trades: buys, and corrections with `correction` set (a Trade::CORRECTIONS side; `cost` is a vendor sale's gold).
 * - sales: auction sales, unit_price after the AH cut; may be a generator. With `salesOrdered` they arrive
 *   ordered by ts, qty, unit_price, item (as LedgerEvents::sales() reads them) and are merged, not buffered and sorted.
 * - deposits: deposit forfeited on an expired or cancelled auction (a loss, no stock change).
 * - crafts: one craft's rows share `craft`; `out` uses an ingredient, `in` adds the product; the `in` row's `recipe` credits its units to that recipe.
 * - recipes: a recipe bought, a loss on its product.
 * - house (AuctionHouse code, optional) only labels a row's P/L event and timeline row; it never changes the math.
 * - pnlEvents: collect [ts, copper, is a sale, house] for every event that moves realized P/L (LedgerResult::$pnlEvents).
 * - timeline: one item's per-event rows (LedgerTimeline); `listings` are that item's expiries and cancels, shown only.
 *
 * @phpstan-type TradeRow array{ts: int, item: int|string, qty: int, cost: int, correction?: string, house?: string}
 * @phpstan-type SaleRow array{item: int|string, ts: int, qty: int, unit_price: int, house?: string}
 * @phpstan-type DepositRow array{item: int|string, ts: int, lost: int, qty?: int, house?: string}
 * @phpstan-type CraftRow array{ts: int, item: int|string, qty: int, craft: int, kind: 'in'|'out', recipe?: int}
 * @phpstan-type RecipeRow array{item: int|string, ts: int, cost: int}
 * @phpstan-type ListingRow array{ts: int, qty: int, kind: 'expired'|'cancelled', house?: string}
 */
final class LedgerInput
{
    /**
     * @param  list<TradeRow>  $trades
     * @param  iterable<SaleRow>  $sales
     * @param  iterable<DepositRow>  $deposits
     * @param  list<CraftRow>  $crafts
     * @param  list<RecipeRow>  $recipes
     * @param  iterable<ListingRow>  $listings
     */
    public function __construct(
        public array $trades = [],
        public iterable $sales = [],
        public iterable $deposits = [],
        public array $crafts = [],
        public array $recipes = [],
        public bool $salesOrdered = false,
        public bool $pnlEvents = false,
        public ?LedgerTimeline $timeline = null,
        public iterable $listings = [],
    ) {}
}
