<?php

namespace App\Services;

use App\Models\Trade;
use App\Models\User;
use App\Support\LedgerInput;
use App\Support\LedgerTimeline;
use App\Support\Utc;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use SplMinHeap;

/**
 * Loads a user's rows into the shape LedgerService replays: one loader for positions, the item
 * page and the craft checks, so they all replay the same events.
 */
final class LedgerEvents
{
    /**
     * Every item (null), or one item's events (`$itemId`; all items when it is in a craft, since a
     * craft ties items together). A timeline also gets the item's rows the ledger does not count
     * (sales and deposits before the first buy) and its expiries and cancels.
     *
     * @param  SplMinHeap<array{int, int, int, int}>|null  $newest  see sales()
     */
    public static function forUser(User $user, string $game, ?int $itemId = null, ?LedgerTimeline $timeline = null, bool $pnlEvents = false, ?SplMinHeap $newest = null): LedgerInput
    {
        $scope = $itemId !== null && ! DB::table('trades')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->whereIn('side', Trade::CRAFT_SIDES)->exists() ? $itemId : null;
        [$buys, $adjustments, $crafts] = self::trades($user, $game, $scope);
        $first = self::firstBuys($buys, $crafts);
        $items = array_keys($first);

        if ($timeline !== null && ! isset($first[$timeline->item])) {
            $items[] = $timeline->item;
        }

        return new LedgerInput(
            trades: [...$buys, ...$adjustments],
            sales: $items === [] ? [] : self::sales($user, $game, $items, $newest, $first),
            deposits: $items === [] ? [] : self::deposits($user, $game, $items),
            crafts: $crafts,
            recipes: self::recipes($user, $game, $scope),
            salesOrdered: true,
            pnlEvents: $pnlEvents,
            timeline: $timeline,
            listings: $timeline === null ? [] : self::listings($user, $game, (int) $timeline->item),
        );
    }

    /**
     * The user's buys, stock corrections and craft rows, from one query. All items, or just $items.
     *
     * @param  int|list<int>|null  $items
     * @return array{0: list<array{ts: int, item: int, qty: int, cost: int, house: string}>, 1: list<array{ts: int, item: int, qty: int, cost: int, correction: string}>, 2: list<array{ts: int, item: int, qty: int, craft: int, kind: 'in'|'out', recipe: int}>}
     */
    public static function trades(User $user, string $game, int|array|null $items = null, ?int $through = null): array
    {
        $buys = [];
        $adjustments = [];
        $crafts = [];

        foreach (DB::table('trades')->ownedBy($user)->inGame($game)->whereIn('side', [Trade::SIDE_BUY, ...Trade::CORRECTIONS, ...Trade::CRAFT_SIDES])
            ->when($items !== null, fn ($q) => $q->whereIn('item_id', (array) $items))
            ->when($through !== null, fn ($q) => $q->where('traded_at', '<=', Utc::sql($through)))
            ->get(['side', 'item_id', 'traded_at', 'qty', 'cost_copper', 'craft_id', 'recipe_id', 'house']) as $r) {
            // LedgerService reads a correction's cost only as its proceeds.
            $row = ['ts' => Utc::ts($r->traded_at), 'item' => (int) $r->item_id, 'qty' => (int) $r->qty, 'cost' => (int) $r->cost_copper];

            if (in_array($r->side, Trade::CRAFT_SIDES, true)) {
                $crafts[] = ['ts' => $row['ts'], 'item' => $row['item'], 'qty' => $row['qty'], 'craft' => (int) $r->craft_id,
                    'kind' => $r->side === Trade::SIDE_CRAFTIN ? 'in' : 'out', 'recipe' => (int) $r->recipe_id];
            } elseif ($r->side !== Trade::SIDE_BUY) {
                $adjustments[] = $row + ['correction' => $r->side];
            } else {
                $buys[] = $row + ['house' => $r->house];
            }
        }

        return [$buys, $adjustments, $crafts];
    }

    /**
     * The ledger's tracking start per item: the first buy or craft product.
     *
     * @return array<int, int> item id => first buy time
     */
    public static function firstBuys(array $trades, array $crafts = []): array
    {
        $first = [];

        foreach ([...$trades, ...array_filter($crafts, fn (array $c): bool => $c['kind'] === 'in')] as $t) {
            $first[$t['item']] = min($first[$t['item']] ?? PHP_INT_MAX, $t['ts']);
        }

        return $first;
    }

    /**
     * Replay input for buys, corrections and crafts with the auction sales of their tracked items
     * (sold before $before, when given). $first overrides the items whose sales are read.
     *
     * @param  array<int, int>|null  $first  item id => first buy time; null derives it from $buys and $crafts
     */
    public static function input(User $user, string $game, array $buys, array $adjustments, array $crafts, ?int $before = null, ?array $first = null): LedgerInput
    {
        $first ??= self::firstBuys($buys, $crafts);
        $sales = $first === [] ? [] : self::sales($user, $game, array_keys($first), before: $before);

        return new LedgerInput([...$buys, ...$adjustments], $sales, crafts: $crafts, salesOrdered: true);
    }

    /** The user's auction-house sales in one game: the only sales the ledger counts. */
    public static function auctionSales(User $user, string $game): Builder
    {
        return DB::table('tsm_sales')->ownedBy($user)->inGame($game)->where('source', TsmData::SOURCE_AUCTION);
    }

    /**
     * Streams the user's auction sales of these items, in the order LedgerInput::$salesOrdered
     * expects. On the way through it keeps the newest ledger-counted ones (on or after the item's
     * first buy in $first) in $newest, so recent activity needs no second query.
     *
     * @param  list<int>  $items
     * @param  SplMinHeap<array{int, int, int, int}>|null  $newest  [ts, item, qty, unit]
     * @param  array<int, int>  $first  item id => first buy timestamp
     * @return \Generator<int, array{item: int, ts: int, qty: int, unit_price: int, house: string}>
     */
    public static function sales(User $user, string $game, array $items, ?SplMinHeap $newest = null, array $first = [], ?int $before = null): \Generator
    {
        $keep = $newest === null ? 0 : (int) config('ledger.positions.recent_activity');
        $rows = self::auctionSales($user, $game)
            ->whereIn('item_id', $items)
            ->when($before !== null, fn ($query) => $query->where('sold_at', '<', Utc::sql($before)))
            ->orderBy('sold_at')->orderBy('qty')->orderBy('unit_price_copper')->orderBy('item_id')
            ->orderBy('id') // rows alike but for their house replay in one order every time
            ->select('item_id', 'qty', 'unit_price_copper', 'sold_at', 'house')->cursor();

        foreach ($rows as $r) {
            $sale = ['item' => (int) $r->item_id, 'ts' => Utc::ts($r->sold_at), 'qty' => (int) $r->qty, 'unit_price' => (int) $r->unit_price_copper, 'house' => $r->house];

            if ($newest !== null && isset($first[$sale['item']]) && $sale['ts'] >= $first[$sale['item']]) {
                $newest->insert([$sale['ts'], $sale['item'], $sale['qty'], $sale['unit_price']]);

                if ($newest->count() > $keep) {
                    $newest->extract();
                }
            }

            yield $sale;
        }
    }

    /**
     * Deposits lost on expired or cancelled auctions of these items.
     *
     * @param  list<int>  $items
     * @return \Generator<int, array{item: int, ts: int, lost: int, qty: int, house: string}>
     */
    public static function deposits(User $user, string $game, array $items): \Generator
    {
        foreach (DB::table('ah_deposits')->ownedBy($user)->inGame($game)->whereIn('item_id', $items)
            ->select('item_id', 'lost_copper', 'at', 'qty', 'house')->cursor() as $r) {
            yield ['item' => (int) $r->item_id, 'ts' => Utc::ts($r->at), 'lost' => (int) $r->lost_copper, 'qty' => (int) $r->qty, 'house' => $r->house];
        }
    }

    /**
     * Recipe purchases (a loss on the item each makes, see LedgerService).
     *
     * @return list<array{item: int, ts: int, cost: int}>
     */
    public static function recipes(User $user, string $game, ?int $itemId = null): array
    {
        return DB::table('recipes')->ownedBy($user)->inGame($game)->when($itemId !== null, fn ($q) => $q->where('item_id', $itemId))
            ->get(['item_id', 'bought_at', 'cost_copper'])
            ->map(fn ($r): array => ['item' => (int) $r->item_id, 'ts' => Utc::ts($r->bought_at), 'cost' => (int) $r->cost_copper])->all();
    }

    /**
     * One item's expiries and cancels (item page only).
     *
     * @return \Generator<int, array{ts: int, qty: int, kind: 'expired'|'cancelled', house: string}>
     */
    public static function listings(User $user, string $game, int $itemId): \Generator
    {
        foreach (['expired' => 'tsm_expired', 'cancelled' => 'tsm_cancelled'] as $kind => $table) {
            foreach (DB::table($table)->ownedBy($user)->inGame($game)->where('item_id', $itemId)->select('at', 'qty', 'house')->cursor() as $r) {
                yield ['ts' => Utc::ts($r->at), 'qty' => (int) $r->qty, 'kind' => $kind, 'house' => $r->house];
            }
        }
    }
}
