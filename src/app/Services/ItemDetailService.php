<?php

namespace App\Services;

use App\Models\Trade;
use App\Models\User;
use App\Support\Game;
use App\Support\Holding;
use App\Support\ItemName;
use App\Support\MarketStats;
use App\Support\Money;
use App\Support\Stats;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;

/**
 * Everything the item page shows for one commodity: the user's own timeline (buys, sales,
 * expiries, cancellations, lost deposits), the running position after each buy and sale, the market numbers
 * and the daily price series. The position replay is the ledger's own rule (weighted average
 * cost, buys before sells at the same instant, sales before the first buy ignored), kept in
 * step by a test against LedgerService.
 */
class ItemDetailService
{
    public const TIMELINE_ROWS = 100;

    public const CHART_DAYS = 90;

    /** Per-table cap on rows read, so a pathological history cannot exhaust memory. */
    private const MAX_EVENTS = 5000;

    public function __construct(private PositionsService $positions) {}

    /**
     * Null when the user has no history with the item and no prices exist for it either.
     *
     * @return ?array{
     *     id: int, name: string,
     *     timeline: list<array<string, mixed>>, timeline_total: int,
     *     position: array{held: int, avg: ?float, realized: int, own_qty: int},
     *     steps: list<array{ts: int, held: int, avg: ?float}>,
     *     buys: list<array{ts: int, unit: int, qty: int}>, sales: list<array{ts: int, unit: int, qty: int}>,
     *     market: ?array<string, mixed>, daily: list<array{ts: int, median: int, min: int}>
     * }
     */
    public function forUser(User $user, int $itemId, string $game = Game::RETAIL): ?array
    {
        $trades = DB::table('trades')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->where('side', Trade::SIDE_BUY)
            ->orderBy('traded_at')->orderBy('id')->limit(self::MAX_EVENTS)->get(['traded_at', 'qty', 'cost_copper']);
        $corrections = DB::table('trades')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->whereIn('side', Trade::CORRECTIONS)
            ->orderBy('traded_at')->orderBy('id')->limit(self::MAX_EVENTS)->get(['side', 'traded_at', 'qty', 'cost_copper']);
        $sales = DB::table('tsm_sales')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->where('source', TsmData::SOURCE_AUCTION)
            ->orderBy('sold_at')->orderBy('id')->limit(self::MAX_EVENTS)->get(['sold_at', 'qty', 'unit_price_copper']);
        $expired = DB::table('tsm_expired')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->orderBy('at')->limit(self::MAX_EVENTS)->get(['at', 'qty']);
        $cancelled = DB::table('tsm_cancelled')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->orderBy('at')->limit(self::MAX_EVENTS)->get(['at', 'qty']);

        $crafts = DB::table('trades')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->whereIn('side', Trade::CRAFT_SIDES)
            ->orderBy('traded_at')->orderBy('id')->limit(self::MAX_EVENTS)->get(['side', 'traded_at', 'qty', 'craft_id']);

        $deposits = DB::table('ah_deposits')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->orderBy('at')->limit(self::MAX_EVENTS)->get(['at', 'qty', 'lost_copper']);

        $recipes = DB::table('recipes')->ownedBy($user)->inGame($game)->where('item_id', $itemId)->orderBy('bought_at')->limit(self::MAX_EVENTS)->get(['bought_at', 'cost_copper']);

        $stat = MarketStats::forItems($user, $game, [$itemId])[$itemId] ?? null;
        $daily = $this->daily($user, $game, $itemId, $stat);
        $name = ItemName::forUser($user, $game, [$itemId])[$itemId] ?? null;

        if ($trades->isEmpty() && $crafts->isEmpty() && $sales->isEmpty() && $expired->isEmpty() && $cancelled->isEmpty() && $deposits->isEmpty() && $stat === null && $daily === [] && $name === null) {
            return null;
        }

        $events = [];

        foreach ($trades as $t) {
            $events[] = ['ts' => Utc::ts($t->traded_at), 'order' => 0, 'kind' => 'buy', 'qty' => (int) $t->qty, 'total' => (int) $t->cost_copper];
        }

        // Kind is the side; same order as the ledger's. Only a vendor sale has a total: the gold received.
        foreach ($corrections as $t) {
            $events[] = ['ts' => Utc::ts($t->traded_at), 'order' => 5 + Trade::correctionRank($t->side), 'kind' => $t->side, 'qty' => (int) $t->qty, 'total' => Trade::proceeds($t->side, (int) $t->cost_copper)];
        }

        // After the buys, before the sales at the same time, like the ledger. A craft's cost comes from the whole ledger.
        $costs = $crafts->isEmpty() ? [] : $this->positions->craftCosts($user, $game);

        foreach ($crafts as $t) {
            $made = $t->side === Trade::SIDE_CRAFTIN;
            $events[] = ['ts' => Utc::ts($t->traded_at), 'order' => $made ? 2 : 1, 'kind' => $t->side, 'qty' => (int) $t->qty, 'total' => $made ? ($costs[(int) $t->craft_id] ?? 0) : null];
        }

        foreach ($sales as $s) {
            $events[] = ['ts' => Utc::ts($s->sold_at), 'order' => 3, 'kind' => 'sale', 'qty' => (int) $s->qty, 'total' => (int) $s->qty * (int) $s->unit_price_copper];
        }

        foreach ([['expired', $expired], ['cancelled', $cancelled]] as [$kind, $rows]) {
            foreach ($rows as $r) {
                $events[] = ['ts' => Utc::ts($r->at), 'order' => 4, 'kind' => $kind, 'qty' => (int) $r->qty, 'total' => null];
            }
        }

        // Last at its time, like the ledger's: a loss, no stock change. 'total' is the copper lost.
        foreach ($deposits as $r) {
            $events[] = ['ts' => Utc::ts($r->at), 'order' => LedgerService::DEPOSIT, 'kind' => 'deposit', 'qty' => (int) $r->qty, 'total' => (int) $r->lost_copper];
        }

        // A recipe's cost is a loss on its product, booked once the item is tracked at all (even if bought before the first craft).
        foreach ($recipes as $r) {
            $events[] = ['ts' => Utc::ts($r->bought_at), 'order' => LedgerService::DEPOSIT, 'kind' => 'recipe', 'qty' => 0, 'total' => (int) $r->cost_copper];
        }

        usort($events, fn ($a, $b) => [$a['ts'], $a['order']] <=> [$b['ts'], $b['order']]);

        [$timeline, $steps, $position] = $this->replay($events);

        return [
            'id' => $itemId,
            'name' => ItemName::display($name, $itemId),
            'timeline' => array_slice(array_reverse($timeline), 0, self::TIMELINE_ROWS),
            'timeline_total' => count($timeline),
            'position' => $position,
            'steps' => $steps,
            'buys' => $this->fills($events, 'buy'),
            'sales' => $this->fills($events, 'sale'),
            'market' => $this->market($stat),
            'daily' => $daily,
            'sale_range' => $this->saleRange($sales),
            'expired_after_sale' => $this->expiredAfterSale($sales, $expired),
        ];
    }

    /**
     * Highest, lowest and units-weighted average gross unit price of every sale, plus the average net of the AH cut.
     *
     * @param  iterable<object>  $sales
     * @return ?array{high: int, low: int, avg: int}
     */
    private function saleRange(iterable $sales): ?array
    {
        $high = $low = null;
        $total = $qty = 0;

        foreach ($sales as $s) {
            $unit = (int) $s->unit_price_copper;
            $high = max($high ?? $unit, $unit);
            $low = min($low ?? $unit, $unit);
            $total += (int) $s->qty * $unit;
            $qty += (int) $s->qty;
        }

        if ($high === null || $qty <= 0) {
            return null;
        }

        return ['high' => $high, 'low' => $low, 'avg' => Money::unit($total, $qty)];
    }

    /**
     * Expired auctions (rows, not units) after the newest sale; all of them when never sold.
     *
     * @param  iterable<object>  $sales
     * @param  iterable<object>  $expired
     * @return array{count: int, sold: bool}
     */
    private function expiredAfterSale(iterable $sales, iterable $expired): array
    {
        $last = null;

        foreach ($sales as $s) {
            $last = max($last ?? 0, Utc::ts($s->sold_at));
        }

        $n = 0;

        foreach ($expired as $e) {
            if ($last === null || Utc::ts($e->at) > $last) {
                $n++;
            }
        }

        return ['count' => $n, 'sold' => $last !== null];
    }

    /**
     * The chart points of one kind of event: when, per-unit price, quantity.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array{ts: int, unit: int, qty: int}>
     */
    private function fills(array $events, string $kind): array
    {
        $points = [];

        foreach ($events as $e) {
            if ($e['kind'] === $kind) {
                $points[] = ['ts' => $e['ts'], 'unit' => Money::unit($e['total'], $e['qty']), 'qty' => $e['qty']];
            }
        }

        return $points;
    }

    /**
     * @param  list<array<string, mixed>>  $events  sorted
     * @return array{0: list<array<string, mixed>>, 1: list<array{ts: int, held: int, avg: ?float}>, 2: array{held: int, avg: ?float, realized: int, own_qty: int}}
     */
    private function replay(array $events): array
    {
        $first = null;

        foreach ($events as $e) {
            if (in_array($e['kind'], ['buy', Trade::SIDE_CRAFTIN], true)) {
                $first = $e['ts'];
                break;
            }
        }

        $h = new Holding;
        $realized = $own = 0;
        $timeline = $steps = [];

        foreach ($events as $e) {
            $deposit = in_array($e['kind'], ['deposit', 'recipe'], true);
            // A deposit's total is the loss, not a price: no per-unit figure.
            $row = $e + ['unit' => $e['total'] === null || $deposit ? null : Money::unit($e['total'], $e['qty']), 'pnl' => null, 'tracked' => true];
            $moves = in_array($e['kind'], ['buy', 'sale', ...Trade::CORRECTIONS, ...Trade::CRAFT_SIDES], true);

            if ($e['kind'] === 'buy' || $e['kind'] === Trade::SIDE_CRAFTIN) {
                $h->buy($e['qty'], $e['total']);
            } elseif ($deposit) {
                // Counts from the first buy, like a sale; before it the row is shown but not booked.
                $row['tracked'] = $first !== null && ($e['kind'] === 'recipe' || $e['ts'] >= $first);
                $row['pnl'] = $row['tracked'] ? -$e['total'] : null;
            } elseif ($moves && ($first === null || $e['ts'] < $first)) {
                $row['tracked'] = false;
            } elseif ($e['kind'] === Trade::SIDE_CRAFTOUT) {
                $h->take($e['qty']);
            } elseif ($e['kind'] === 'sale') {
                [$m, $rev, $cogs] = $h->sell($e['qty'], $e['total']);

                $row['pnl'] = $rev - $cogs;
                $own += $e['qty'] - $m;
            } elseif ($moves) {
                $row['pnl'] = $h->correct($e['kind'], $e['qty'], $e['total'] ?? 0);
            }

            $realized += $row['pnl'] ?? 0;

            if ($moves && $row['tracked']) {
                $steps[] = ['ts' => $e['ts'], 'held' => $h->held, 'avg' => $h->avg()];
                $row['held'] = $h->held;
                $row['avg'] = $h->avg();
            }

            $timeline[] = $row;
        }

        return [$timeline, $steps, ['held' => $h->held, 'avg' => $h->avg(), 'realized' => $realized, 'own_qty' => $own]];
    }

    /** Market numbers; derived ones are null until the item has enough history. */
    private function market(?object $s): ?array
    {
        if ($s === null) {
            return null;
        }

        return [
            'floor' => (int) $s->floor,
            'quantity' => (int) $s->quantity,
            ...MarketStats::numbers($s),
            'days' => (int) $s->days_of_data,
            'ready' => MarketStats::ready($s),
            'taken_at' => Utc::ts($s->taken_at),
        ];
    }

    /**
     * Daily floors for the last CHART_DAYS days (anchored at the newest day we hold, not the
     * clock), then the latest snapshot as a final point.
     *
     * @return list<array{ts: int, median: int, min: int}>
     */
    private function daily(User $user, string $game, int $itemId, ?object $stat): array
    {
        if (! Game::hasMarket($game)) {
            return $this->scanDaily($user, $game, $itemId, $stat);
        }

        $region = $user->region;

        $newest = DB::table('price_daily')->where('region', $region)->where('item_id', $itemId)->max('day');
        $out = [];

        if ($newest !== null) {
            $from = Utc::day(Utc::daysAgo(self::CHART_DAYS - 1, Utc::ts($newest)));

            foreach (DB::table('price_daily')->where('region', $region)->where('item_id', $itemId)->where('day', '>=', $from)
                ->orderBy('day')->get(['day', 'floor_median', 'floor_min']) as $d) {
                // Midday UTC, so the point sits inside its day.
                $out[] = ['ts' => Utc::ts($d->day.' 12:00:00'), 'median' => (int) $d->floor_median, 'min' => (int) $d->floor_min];
            }
        }

        if ($stat !== null) {
            $out[] = ['ts' => Utc::ts($stat->taken_at), 'median' => (int) $stat->floor, 'min' => (int) $stat->floor, 'live' => true];
        }

        return $out;
    }

    /**
     * The same chart points from the user's own addon scans: the median and lowest floor of each day with a
     * scan, and the latest scan as the final point.
     *
     * @return list<array{ts: int, median: int, min: int}>
     */
    private function scanDaily(User $user, string $game, int $itemId, ?object $stat): array
    {
        $window = ScanStatsService::window($user, $game, [$itemId], self::CHART_DAYS, ['taken_at', 'floor']);
        $out = [];

        foreach (ScanStatsService::byDay($window[1] ?? []) as $day => $floors) {
            $out[] = ['ts' => Utc::ts($day.' 12:00:00'), 'median' => Stats::median($floors), 'min' => min($floors)];
        }

        if ($stat !== null) {
            $out[] = ['ts' => Utc::ts($stat->taken_at), 'median' => (int) $stat->floor, 'min' => (int) $stat->floor, 'live' => true];
        }

        return $out;
    }
}
