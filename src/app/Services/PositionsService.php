<?php

namespace App\Services;

use App\Models\User;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\LedgerCache;
use App\Support\LedgerInput;
use App\Support\LedgerResult;
use App\Support\MarketStats;
use App\Support\Money;
use App\Support\Num;
use Illuminate\Support\Facades\DB;
use SplMinHeap;

/**
 * Builds a user's portfolio: the weighted-average ledger (their trades plus their TSM sales)
 * joined with the shared market numbers in item_stats.
 *
 * Exact numbers (floor, cost, P/L) are always shown. Derived ones (recent, typical, 60d hist,
 * sold/day, and the chips and days-to-sell built on them) only appear once an item has
 * `ledger.prices.min_days` days of snapshot history; before that the row says "collecting data".
 *
 * Item ids stay ints here; the ledger only uses them as array keys.
 */
class PositionsService
{
    public function __construct(private LedgerService $ledger) {}

    /** $events false leaves Portfolio::$realizedEvents empty (the same cached replay, events dropped from the copy). */
    public function forUser(User $user, string $game, bool $events = true): Portfolio
    {
        $replay = $this->replay($user, $game, $events);

        if ($replay === null) {
            return new Portfolio([], $this->summary([], $game), null, []);
        }

        $result = new LedgerResult(...$replay['result']);
        $ids = array_keys($result->items);

        $names = $this->names($user, $game, $ids);
        $inventory = DB::table('inventory')->ownedBy($user)->inGame($game)->pluck('qty', 'item_id')->all();
        $hasSnapshot = $inventory !== [];
        $stats = MarketStats::forItems($user, $game, $ids);

        $rows = [];

        foreach ($result->items as $id => $a) {
            $rows[] = $this->row($id, $a, $names[$id], $stats[$id] ?? null, $user, $hasSnapshot ? (int) ($inventory[$id] ?? 0) : null);
        }

        usort($rows, fn (PositionRow $a, PositionRow $b) => [$a->closed(), $b->costBasis, $b->realized, $a->name]
            <=> [$b->closed(), $a->costBasis, $a->realized, $b->name]);

        $summary = $this->summary($rows, $game);
        $summary['deposits_lost'] = $result->depositsLost;

        return new Portfolio($rows, $summary, $this->concentration($rows, $summary['stock_cost']), $this->recent($replay['buys'], $replay['sales'], $names), $result->pnlEvents);
    }

    /**
     * forUser()'s realizedEvents ([ts, pnl, is a sale, house]) without the market join,
     * inventory and rows: the same ledger replay, nothing else.
     *
     * @return list<array{0: int, 1: int, 2: bool, 3: string}>
     */
    public function realizedEvents(User $user, string $game): array
    {
        return $this->replay($user, $game, true)['result']['pnlEvents'] ?? [];
    }

    /**
     * The whole ledger's replay (one cache entry, always built with P/L events; without $events
     * they are dropped from the copy returned, so plain and P/L callers share one replay), with the
     * newest buys and ledger-counted sales for recent activity; null without a buy. Cached until
     * the user's next write (LedgerCache), as arrays only so the cache never unserializes an object.
     *
     * @return ?array{result: array<string, mixed>, buys: list<array{ts: int, item: int, qty: int, cost: int, house: string}>, sales: list<array{0: int, 1: int, 2: int, 3: int}>}
     */
    private function replay(User $user, string $game, bool $events): ?array
    {
        $replay = LedgerCache::remember($user, $game, function () use ($user, $game): array {
            $newest = new SplMinHeap;
            $input = LedgerEvents::forUser($user, $game, pnlEvents: true, newest: $newest);
            $buys = self::buys($input);

            if ($buys === []) {
                return [];
            }

            // Fills $newest while the sales stream through.
            $result = get_object_vars($this->ledger->run($input));

            // recent() keeps the newest N events, so the newest N buys are enough (the sort is stable, ties keep their order).
            usort($buys, fn (array $a, array $b) => $b['ts'] <=> $a['ts']);

            return [
                'result' => $result,
                'buys' => array_slice($buys, 0, (int) config('ledger.positions.recent_activity')),
                'sales' => iterator_to_array($newest, false),
            ];
        });

        if ($replay === []) {
            return null;
        }

        if (! $events) {
            $replay['result']['pnlEvents'] = [];
        }

        return $replay;
    }

    /** @return list<array{ts: int, item: int, qty: int, cost: int, house: string}> the input's buys, corrections left out */
    private static function buys(LedgerInput $input): array
    {
        return array_values(array_filter($input->trades, fn (array $t): bool => ! isset($t['correction'])));
    }

    /**
     * Per recipe id: units of its crafts sold and the profit on them before the recipe's cost, from the whole ledger's replay.
     *
     * @return array<int, array{sold: int, profit: int}>
     */
    public function recipeStats(User $user, string $game): array
    {
        $replay = $this->replay($user, $game, false);

        if ($replay !== null) {
            return $replay['result']['recipeStats'];
        }

        // No buy: the cache holds no replay, so run it here (crafts without a buy are rare).
        $input = LedgerEvents::forUser($user, $game);

        return array_filter($input->crafts, fn (array $c): bool => ! empty($c['recipe'])) ? $this->ledger->run($input)->recipeStats : [];
    }

    /**
     * What each of the user's crafts cost (craft id => copper), from the whole ledger's replay.
     *
     * @return array<int, int>
     */
    public function craftCosts(User $user, string $game): array
    {
        $replay = $this->replay($user, $game, false);

        if ($replay !== null) {
            return $replay['result']['craftCosts'];
        }

        $input = LedgerEvents::forUser($user, $game);

        return $input->crafts === [] ? [] : $this->ledger->run($input)->craftCosts;
    }

    /** Units of one item the ledger says the user holds, by the same rule as forUser(). */
    public function held(User $user, int $itemId, string $game): int
    {
        return $this->ledger->run(LedgerEvents::forUser($user, $game, $itemId))->items[$itemId]['inv'] ?? 0;
    }

    /** Stock available for ingredient use, after buys and existing ingredient uses at that second. */
    public function heldForCraft(User $user, int $itemId, int $ts, string $game): int
    {
        return $this->stockForCraft($user, $ts, $game, [$itemId])[$itemId] ?? 0;
    }

    /**
     * Estimates the cost the ledger will transfer to the product. Incomplete rows keep their
     * known unit price or vendor spend until they have an item and quantity to replay.
     *
     * @param  ?CraftSnapshot  $snapshot  for the form's current craft time; null while it does not read
     * @param  list<array{item: ?int, qty: ?int, vendor: ?int}>  $ingredients
     * @param  array<int, bool>  $vendorRows
     * @param  array{form: ?string, rows: array<int, string>}  $problems  TradesService::craftProblems()
     * @return array{rows: array<int, array{each: ?int, total: ?int}>, total: ?int, missing: int, per: ?int, problem: ?string}
     */
    public function estimateCraft(User $user, ?CraftSnapshot $snapshot, array $ingredients, array $vendorRows, array $problems, ?int $made): array
    {
        $holdings = $snapshot === null ? [] : $snapshot->holdings;
        $rows = [];
        $uses = [];

        foreach ($ingredients as $n => ['item' => $item, 'qty' => $qty, 'vendor' => $price]) {
            $vendor = $vendorRows[$n] ?? false;
            $holding = $holdings[$item] ?? null;
            $rows[$n] = ['each' => $vendor ? $price : ($holding === null ? null : Money::unit($holding['cost'], $holding['inv'])), 'total' => null];

            if ($qty === null || isset($problems['rows'][$n])) {
                continue;
            }

            $spend = $qty * ($price ?? 0);
            if ($item === null) {
                $rows[$n]['total'] = $vendor ? $spend : null;
            } elseif ($snapshot !== null && ($vendor || $qty <= ($holding['inv'] ?? 0))) {
                $uses[$n] = ['item' => $item, 'qty' => $qty, 'vendor' => $vendor, 'spend' => $spend];
            }
        }

        foreach ($uses === [] ? [] : $this->projectCraftUses($user, $snapshot, $uses) as $n => $cost) {
            $rows[$n] = ['each' => Money::unit($cost, $uses[$n]['qty']), 'total' => $cost];
        }

        $known = array_filter(array_column($rows, 'total'), static fn (?int $cost): bool => $cost !== null);
        $total = $known === [] ? null : array_sum($known);
        $missing = count($rows) - count($known);

        return [
            'rows' => $rows, 'total' => $total, 'missing' => $missing,
            // A form the save would refuse has no per-unit cost.
            'per' => $total !== null && $missing === 0 && $made > 0 && $problems['form'] === null ? Money::unit($total, $made) : null,
            'problem' => $problems['form'],
        ];
    }

    /**
     * Prices independent stock uses directly. Same-second uses of an item go in order of
     * quantity, so project those, repeated items and vendor buys with the cached replay inputs.
     *
     * @param  array<int, array{item: int, qty: int, vendor: bool, spend: int}>  $uses  by form row
     * @return array<int, int> form row => cost, for the rows the replay holds in full
     */
    private function projectCraftUses(User $user, CraftSnapshot $snapshot, array $uses): array
    {
        $ts = $snapshot->ts;
        $buys = $snapshot->buys;
        $crafts = $snapshot->crafts;
        $itemCounts = array_count_values(array_column($uses, 'item'));
        $booked = [];
        $projected = [];

        // Each row its own craft, numbered after every recorded one, so costs and shortages read apart.
        foreach ($uses as $n => ['item' => $item, 'qty' => $qty, 'vendor' => $vendor, 'spend' => $spend]) {
            if (! $vendor && $itemCounts[$item] === 1 && ! isset($snapshot->sameSecondUses[$item])) {
                $booked[$n] = Num::mulDiv($snapshot->holdings[$item]['cost'], $qty, $snapshot->holdings[$item]['inv']);

                continue;
            }

            $projected[] = $n;
            if ($vendor) {
                $buys[] = ['ts' => $ts, 'item' => $item, 'qty' => $qty, 'cost' => $spend];
            }
            $crafts[] = ['ts' => $ts, 'item' => $item, 'qty' => $qty, 'craft' => PHP_INT_MAX - $n, 'kind' => 'out'];
        }

        if ($projected === []) {
            return $booked;
        }

        // A projected vendor buy first opens stock at $ts, after the recorded first buys' sale window.
        $result = $this->ledger->run(LedgerEvents::input($user, $snapshot->game, $buys, $snapshot->adjustments, $crafts, $ts, $snapshot->firstBuys));
        $costs = $result->craftCosts;
        $shortages = $result->shortages;

        foreach ($projected as $n) {
            if (! isset($shortages[PHP_INT_MAX - $n])) {
                $booked[$n] = $costs[PHP_INT_MAX - $n];
            }
        }

        return $booked;
    }

    /**
     * The stock and replay inputs at the draft's craft time. Replays every item because
     * another item's craft can feed the cost.
     */
    public function craftSnapshot(User $user, int $ts, string $game): CraftSnapshot
    {
        [$buys, $adjustments, $crafts, $first, $held] = $this->replayAt($user, $ts, $game, null);
        $sameSecondUses = [];

        foreach ($crafts as $craft) {
            if ($craft['ts'] === $ts) {
                $sameSecondUses[$craft['item']] = true;
            }
        }

        return new CraftSnapshot(
            $game, $ts,
            array_map(fn (array $row): array => ['inv' => $row['inv'], 'cost' => $row['cost']], $held),
            $buys, $adjustments, $crafts, $first, $sameSecondUses,
        );
    }

    /**
     * Units of these items held at the craft time. A unit count depends only on its own item's
     * events, so replaying just these items is exact.
     *
     * @param  list<int>  $items
     * @return array<int, int> item id => units, held items only
     */
    public function stockForCraft(User $user, int $ts, string $game, array $items): array
    {
        return array_map(fn (array $row): int => $row['inv'], $this->replayAt($user, $ts, $game, $items)[4]);
    }

    /**
     * The replay inputs at $ts and the ledger rows with stock.
     *
     * @param  list<int>|null  $items  null for every item
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>, 3: array<int, int>, 4: array<int, array<string, mixed>>} buys, adjustments, crafts, first buys, held rows
     */
    private function replayAt(User $user, int $ts, string $game, ?array $items): array
    {
        [$buys, $adjustments, $crafts] = $this->craftInputs($user, $ts, $game, $items);
        $first = LedgerEvents::firstBuys($buys, $crafts);
        $ledger = $this->ledger->run(LedgerEvents::input($user, $game, $buys, $adjustments, $crafts, $ts, $first))->items;

        return [$buys, $adjustments, $crafts, $first, array_filter($ledger, fn (array $row): bool => $row['inv'] > 0)];
    }

    private function craftInputs(User $user, int $ts, string $game, int|array|null $items = null): array
    {
        [$buys, $adjustments, $crafts] = LedgerEvents::trades($user, $game, $items, through: $ts);

        return [
            $buys,
            array_filter($adjustments, fn (array $t): bool => $t['ts'] < $ts),
            array_filter($crafts, fn (array $c): bool => $c['ts'] < $ts || ($c['ts'] === $ts && $c['kind'] === 'out')),
        ];
    }

    /**
     * Craft id => ingredient => units each recorded craft uses but the whole replay (sales
     * included) does not hold. A unit count depends only on its own item's events, so
     * replaying just these items is exact.
     *
     * @param  list<int>  $items
     * @return array<int, array<int, int>>
     */
    public function craftShortages(User $user, string $game, array $items): array
    {
        [$buys, $adjustments, $crafts] = LedgerEvents::trades($user, $game, $items);

        if ($crafts === []) {
            return [];
        }

        return $this->ledger->run(LedgerEvents::input($user, $game, $buys, $adjustments, $crafts))->shortages;
    }

    /**
     * One item's count in the latest TSM inventory snapshot, by the same rule as forUser(): an
     * item missing from a snapshot that exists is 0; null when no upload carried a snapshot.
     */
    public function tsmStock(User $user, int $itemId, string $game): ?int
    {
        $qty = DB::table('inventory')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->value('qty');

        return $qty !== null ? (int) $qty : (DB::table('inventory')->ownedBy($user)->inGame($game)->exists() ? 0 : null);
    }

    /**
     * @param  array{bq: int, bc: int, sq: int, sr: int, pnl: int, oq: int, orev: int, inv: int, cost: int}  $a
     */
    private function row(int $id, array $a, string $name, ?object $stat, User $user, ?int $inStock): PositionRow
    {
        $cut = Money::NET;
        $held = $a['inv'];

        $avg = $held > 0 ? $a['cost'] / $held : null;
        $breakEven = $avg === null ? null : Money::sellPrice($avg);
        $targetSell = $avg === null ? null : Money::sellPrice($avg, $user->target_margin_pct);

        // The floor (and everything valued at it) only means something for stock still held.
        $floor = $held > 0 && $stat !== null ? (int) $stat->floor : null;
        $days = $stat !== null ? (int) $stat->days_of_data : 0;
        $ready = MarketStats::ready($stat);
        ['recent' => $recent, 'typical' => $typical, 'hist60' => $hist60, 'sold' => $sold] = MarketStats::numbers($stat);

        $priced = $floor > 0;
        $value = $priced ? Money::round($held * $floor * $cut) : null;
        $vsTypical = $priced && $typical > 0 ? $floor / $typical : null;
        $share = $user->market_share_pct / 100;

        return new PositionRow(
            itemId: $id,
            name: $name,
            held: $held,
            avgCost: $avg,
            breakEven: $breakEven,
            targetSell: $targetSell,
            soldQty: $a['sq'],
            realized: $a['pnl'],
            ownRevenue: $a['orev'],
            costBasis: $a['cost'],
            floor: $floor,
            recent: $recent,
            typical: $typical,
            hist60: $hist60,
            soldPerDay: $sold,
            daysOfData: $days,
            statsReady: $ready,
            // A free lot (cost 0) has no break-even to compare against.
            floorVsBreakEven: $priced && $breakEven > 0 ? $floor / $breakEven - 1 : null,
            floorVsTypical: $vsTypical,
            valueAtFloor: $value,
            unrealized: $value === null ? null : $value - $a['cost'],
            daysToSell: $held > 0 && $sold > 0 && $share > 0 ? $held / ($sold * $share) : null,
            status: $priced ? ($floor * $cut > $avg ? 'profit' : 'underwater') : null,
            market: match (true) {
                $vsTypical === null => null,
                $vsTypical <= config('ledger.positions.below_ratio') => 'below',
                $vsTypical >= config('ledger.positions.above_ratio') => 'above',
                default => null,
            },
            unaccounted: $inStock !== null && $held > $inStock ? $held - $inStock : null,
        );
    }

    /**
     * Floor value and unrealized P/L are null for a game with no Blizzard feed until a scan has priced something.
     *
     * @param  list<PositionRow>  $rows
     * @return array{realized: int, stock_cost: int, stock_at_floor: ?int, unrealized: ?int, own_stock_sales: int, unpriced_items: int, deposits_lost: int, net_worth_stock: int}
     */
    private function summary(array $rows, string $game): array
    {
        $s = ['realized' => 0, 'stock_cost' => 0, 'stock_at_floor' => 0, 'unrealized' => 0, 'own_stock_sales' => 0, 'unpriced_items' => 0, 'deposits_lost' => 0, 'net_worth_stock' => 0];

        foreach ($rows as $r) {
            $s['realized'] += $r->realized;
            $s['stock_cost'] += $r->costBasis;
            $s['own_stock_sales'] += $r->ownRevenue;
            $s['net_worth_stock'] += $r->valueAtFloor ?? $r->costBasis;

            if ($r->valueAtFloor !== null) {
                $s['stock_at_floor'] += $r->valueAtFloor;
                $s['unrealized'] += $r->unrealized;
            } elseif ($r->held > 0) {
                $s['unpriced_items']++;
            }
        }

        if (! Game::market($game)->sharedCatalog() && ! array_filter($rows, fn (PositionRow $r): bool => $r->valueAtFloor !== null)) {
            $s['stock_at_floor'] = $s['unrealized'] = null;
        }

        return $s;
    }

    /**
     * @param  list<PositionRow>  $rows
     * @return array{name: string, pct: float}|null
     */
    private function concentration(array $rows, int $stockCost): ?array
    {
        if ($stockCost <= 0) {
            return null;
        }

        $top = array_reduce($rows, fn (?PositionRow $top, PositionRow $r) => $top === null || $r->costBasis > $top->costBasis ? $r : $top);
        $pct = $top->costBasis / $stockCost * 100;

        return $pct > config('ledger.positions.concentration_pct') ? ['name' => $top->name, 'pct' => $pct] : null;
    }

    /**
     * Last buys and ledger-counted sales, newest first.
     *
     * @param  list<array{ts: int, item: int, qty: int, cost: int}>  $trades
     * @param  list<array{int, int, int, int}>  $newestSales  [ts, item, qty, unit], the heap LedgerEvents::forUser(... newest:) filled (replay()'s `sales`)
     * @param  array<int, string>  $names
     * @return list<array{type: string, ts: int, item_id: int, name: string, qty: int, unit: int, total: int}>
     */
    private function recent(array $trades, array $newestSales, array $names): array
    {
        $events = [];

        foreach ($trades as $t) {
            $events[] = ['type' => 'buy', 'ts' => $t['ts'], 'item_id' => $t['item'], 'name' => $names[$t['item']],
                'qty' => $t['qty'], 'unit' => Money::unit($t['cost'], $t['qty']), 'total' => $t['cost']];
        }

        foreach ($newestSales as [$ts, $id, $qty, $unit]) {
            $events[] = ['type' => 'sale', 'ts' => $ts, 'item_id' => $id, 'name' => $names[$id], 'qty' => $qty, 'unit' => $unit, 'total' => $qty * $unit];
        }

        usort($events, fn (array $a, array $b) => $b['ts'] <=> $a['ts']);

        return array_slice($events, 0, (int) config('ledger.positions.recent_activity'));
    }

    /**
     * Display names; two items sharing a name (rank variants) get their id appended so the rows
     * stay distinguishable.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function names(User $user, string $game, array $ids): array
    {
        $raw = ItemName::forUser($user, $game, $ids);
        $names = [];

        foreach ($ids as $id) {
            $names[$id] = ItemName::display($raw[$id] ?? null, $id);
        }

        $dupes = array_filter(array_count_values($names), fn (int $n) => $n > 1);

        foreach ($names as $id => $name) {
            if (isset($dupes[$name])) {
                $names[$id] = $name.' #'.$id;
            }
        }

        return $names;
    }
}
