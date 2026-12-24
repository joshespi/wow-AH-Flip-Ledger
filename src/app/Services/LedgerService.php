<?php

namespace App\Services;

use App\Models\Trade;
use App\Support\Bounds;
use App\Support\Holding;
use App\Support\ItemName;
use App\Support\LedgerInput;
use App\Support\LedgerResult;

/**
 * Weighted-average cost ledger. Port of the legacy build_ledger, same integer math.
 *
 * Buys come from the user's own trades. Sales come from TSM csvSales and only count from an
 * item's first tracked buy onward. A sale larger than the tracked held quantity is "own
 * stock" (gathered or pre-existing) and is reported apart from flip P/L.
 *
 * Buys sort before sells at the same timestamp. All operands are non-negative, so intdiv
 * matches Python's floor division.
 *
 * @phpstan-type Position array{bq: int, bc: int, sq: int, sr: int, pnl: int, oq: int, orev: int, inv: int, cost: int}
 */
class LedgerService
{
    // Replay order of events at one time: buys, then craft use and output, sales, corrections, deposits.
    // A LedgerTimeline (the item page) gets its rows in this order.
    public const BUY = 0;

    public const CRAFT_OUT = 1;

    public const CRAFT_IN = 2;

    public const SALE = 3;

    /** Item page only: an expiry or cancel, no stock or P/L move. */
    public const EXPIRY = 4;

    /** Plus Trade::correctionRank(). */
    public const CORRECTION = 5;

    /** Event side of a lost deposit: moves realized P/L only, after every sale and correction at its time. */
    public const DEPOSIT = 99;

    /**
     * From TSM csvSales rows, as parsed (string fields). Malformed rows are skipped.
     *
     * @param  list<array{ts: int, item: string, qty: int, cost: int}>  $trades  cost is the lot total in copper
     * @param  list<array<string, string>>  $sales  csvSales rows; price is per unit after the AH cut
     * @return array<string, array{bq: int, bc: int, sq: int, sr: int, pnl: int, oq: int, orev: int, inv: int, cost: int}>
     *                                                                                                                     keyed by base item id. bq/bc bought qty/cost, sq/sr sold qty/net revenue, pnl realized,
     *                                                                                                                     oq/orev own-stock qty/revenue, inv/cost still held qty/cost basis.
     */
    public function build(array $trades, array $sales): array
    {
        $normalized = [];

        foreach ($sales as $r) {
            // Same limits as ingest, so qty x price stays an int.
            if (($r['source'] ?? null) !== TsmData::SOURCE_AUCTION || Bounds::count($r['quantity'] ?? null, Bounds::MAX_QTY) === null
                || Bounds::count($r['price'] ?? null, Bounds::MAX_PRICE) === null || Bounds::count($r['time'] ?? null) === null) {
                continue;
            }

            $normalized[] = [
                'item' => ItemName::baseId($r['itemString'] ?? ''),
                'ts' => (int) $r['time'],
                'qty' => (int) $r['quantity'],
                'unit_price' => (int) $r['price'],
            ];
        }

        return $this->buildFromSales($trades, $normalized);
    }

    /**
     * From already-validated auction sales, as stored in tsm_sales: the item positions only.
     *
     * @param  list<array{ts: int, item: int|string, qty: int, cost: int, correction?: string}>  $trades
     * @param  iterable<array{item: int|string, ts: int, qty: int, unit_price: int}>  $sales  unit_price after the AH cut; may be a generator
     * @return array<int|string, array{bq: int, bc: int, sq: int, sr: int, pnl: int, oq: int, orev: int, inv: int, cost: int}>
     */
    public function buildFromSales(array $trades, iterable $sales): array
    {
        return $this->run(new LedgerInput($trades, $sales))->items;
    }

    /**
     * The whole replay (see LedgerInput for the rows).
     *
     * A trade with `correction` set removes qty units at the average cost with no revenue: with no
     * P/L for `adjust` (stock the log counted but the user never held), or as a realized loss for
     * `writeoff` (stock used or lost). `vendor` also carries the gold received in `cost` and books
     * proceeds minus the removed cost. Sales, corrections and deposits count only from the item's
     * first buy onward (a craft's product counts from its first `in` row, like a first buy; an
     * ingredient used before its first buy is ignored and reported as a shortage). A recipe's cost
     * is a loss on its product from its `ts` once the item is tracked at all; a craft row's `recipe`
     * credits the units it made, and the P/L when they sell (oldest stock first), to that recipe.
     */
    public function run(LedgerInput $in): LedgerResult
    {
        $shortages = [];
        $flat = [];
        $first = [];
        $corrections = [];
        $tl = $in->timeline;
        $focus = $tl?->item;
        // Timeline item only: the event's timeline seq => [kind, tracked, units a deposit row shows].
        $meta = [];
        $note = static function (int|string $item, string $kind, bool $tracked, int $qty = 0) use ($focus, &$meta): int {
            if ($focus === null || $item !== $focus) {
                return 0;
            }

            $meta[count($meta) + 1] = [$kind, $tracked, $qty];

            return count($meta);
        };

        foreach ($in->trades as $t) {
            if (isset($t['correction'])) {
                $corrections[] = $t;

                continue;
            }

            $flat[] = [$t['ts'], self::BUY, $t['qty'], $t['cost'], 0, $t['item'], $note($t['item'], 'buy', true), $t['house'] ?? ''];
            $first[$t['item']] = min($first[$t['item']] ?? PHP_INT_MAX, $t['ts']);
        }

        // What a craft makes counts as the product's first buy: its later sales are tracked.
        foreach ($in->crafts as $c) {
            if ($c['kind'] === 'in') {
                $first[$c['item']] = min($first[$c['item']] ?? PHP_INT_MAX, $c['ts']);
            }
        }

        foreach ($in->crafts as $c) {
            $counts = isset($first[$c['item']]) && $c['ts'] >= $first[$c['item']];
            $kind = $c['kind'] === 'in' ? Trade::SIDE_CRAFTIN : Trade::SIDE_CRAFTOUT;

            if (! $counts && $c['kind'] === 'out') {
                $shortages[$c['craft']][$c['item']] = ($shortages[$c['craft']][$c['item']] ?? 0) + $c['qty'];
            }

            if ($counts || $c['item'] === $focus) {
                $flat[] = [$c['ts'], $c['kind'] === 'in' ? self::CRAFT_IN : self::CRAFT_OUT, $c['qty'], 0, $c['craft'], $c['item'], $note($c['item'], $kind, $counts), ''];
            }
        }

        foreach ($corrections as $t) {
            $counts = isset($first[$t['item']]) && $t['ts'] >= $first[$t['item']];

            if ($counts || $t['item'] === $focus) {
                $flat[] = [$t['ts'], self::CORRECTION + Trade::correctionRank($t['correction']), $t['qty'], Trade::proceeds($t['correction'], $t['cost']) ?? 0, 0, $t['item'], $note($t['item'], $t['correction'], $counts), ''];
            }
        }

        foreach ($in->deposits as $d) {
            $counts = $d['lost'] > 0 && isset($first[$d['item']]) && $d['ts'] >= $first[$d['item']];

            if ($counts || $d['item'] === $focus) {
                $flat[] = [$d['ts'], self::DEPOSIT, 0, $d['lost'], 0, $d['item'], $note($d['item'], 'deposit', $counts, $d['qty'] ?? 0), $d['house'] ?? ''];
            }
        }

        // A recipe's cost is a loss on its product from the day it was bought, even before the first
        // craft; it counts once the item is tracked at all. Craft field 1 tells it from a deposit.
        foreach ($in->recipes as $r) {
            $counts = isset($first[$r['item']]);

            if ($counts || $r['item'] === $focus) {
                $flat[] = [$r['ts'], self::DEPOSIT, 0, $r['cost'], 1, $r['item'], $note($r['item'], 'recipe', $counts), ''];
            }
        }

        if ($focus !== null) {
            foreach ($in->listings as $l) {
                $flat[] = [$l['ts'], self::EXPIRY, $l['qty'], 0, 0, $focus, $note($focus, $l['kind'], true), $l['house'] ?? ''];
            }
        }

        $sales = (function () use ($in, $first, $focus, $note): \Generator {
            foreach ($in->sales as $s) {
                $k = $s['item'];
                $counts = $s['qty'] > 0 && isset($first[$k]) && $s['ts'] >= $first[$k];

                if ($counts || $k === $focus) {
                    yield [$s['ts'], self::SALE, $s['qty'], $s['qty'] * $s['unit_price'], 0, $k, $note($k, 'sale', $counts), $s['house'] ?? ''];
                }
            }
        })();

        if ($in->salesOrdered) {
            usort($flat, static fn (array $a, array $b): int => $a <=> $b);
            $events = self::merge($flat, $sales);
        } else {
            array_push($flat, ...iterator_to_array($sales, false));
            usort($flat, static fn (array $a, array $b): int => $a <=> $b);
            $events = $flat;
        }

        $recipeOf = [];

        foreach ($in->crafts as $c) {
            if ($c['kind'] === 'in' && ! empty($c['recipe'])) {
                $recipeOf[$c['craft']] = $c['recipe'];
            }
        }

        // One pass over every item's events by time, so a craft sees its ingredients' cost at that moment.
        return $this->replay($events, $first, $in, $recipeOf, $shortages, $meta);
    }

    /**
     * Merges sorted events with a stream of sale events already in tuple order.
     *
     * @param  list<array<int, mixed>>  $sorted
     * @param  iterable<array<int, mixed>>  $sales
     * @return \Generator<int, array<int, mixed>>
     */
    private static function merge(array $sorted, iterable $sales): \Generator
    {
        $i = 0;
        $n = count($sorted);

        foreach ($sales as $s) {
            while ($i < $n && $sorted[$i] < $s) {
                yield $sorted[$i++];
            }

            yield $s;
        }

        while ($i < $n) {
            yield $sorted[$i++];
        }
    }

    /**
     * @param  iterable<array<int, mixed>>  $events  sorted [ts, order, qty, total copper (a sale's net, a correction's proceeds, a deposit's loss), craft id (1 for a recipe), item, timeline seq, auction house (last, so it only orders rows alike in all else)]
     * @param  array<int|string, int>  $first  item => first buy, in the order the output lists them
     * @param  array<int, int>  $recipeOf  craft id => recipe id
     * @param  array<int, array<int|string, int>>  $shortages
     * @param  array<int, array{string, bool, int}>  $meta  timeline seq => [kind, tracked, shown qty]; sales still streaming add to it
     */
    private function replay(iterable $events, array $first, LedgerInput $in, array $recipeOf, array $shortages, array &$meta): LedgerResult
    {
        $acc = [];
        $hold = [];
        // Units in stock oldest first, each lot tagged with the recipe it was crafted with (0: none), so a sale's P/L can be credited to recipes.
        $lots = [];
        $track = $recipeOf !== [];
        $tl = $in->timeline;
        $collect = $in->pnlEvents;
        $pnlEvents = [];
        $lost = 0;

        foreach (array_keys($first) as $k) {
            $acc[$k] = ['bq' => 0, 'bc' => 0, 'sq' => 0, 'sr' => 0, 'pnl' => 0, 'oq' => 0, 'orev' => 0];
            $hold[$k] = new Holding;
            $lots[$k] = new \SplQueue;
        }

        $crafted = [];
        $recipeStats = [];

        // Takes $m units off the item's oldest lots; credits $pnl across the recipes they came from.
        $consume = static function (int|string $k, int $m, int $pnl, bool $sale) use (&$lots, &$recipeStats, $track): void {
            if (! $track) {
                return;
            }

            $left = $m;

            while ($left > 0 && ! $lots[$k]->isEmpty()) {
                [$recipe, $units] = $lots[$k]->dequeue();
                $use = min($units, $left);

                if ($use < $units) {
                    $lots[$k]->unshift([$recipe, $units - $use]);
                }

                if ($recipe !== 0) {
                    $recipeStats[$recipe] ??= ['sold' => 0, 'profit' => 0];
                    $recipeStats[$recipe]['profit'] += (int) round($pnl * $use / $m);
                    $sale && $recipeStats[$recipe]['sold'] += $use;
                }

                $left -= $use;
            }
        };

        foreach ($events as [$ts, $side, $q, $c, $craft, $k, $seq, $house]) {
            [$kind, $tracked, $shown] = $seq > 0 ? $meta[$seq] : ['', true, 0];

            if (! $tracked || $side === self::EXPIRY) {
                // Shown on the item page only: no stock or P/L move.
                $total = match (true) {
                    $side === self::EXPIRY, $side === self::CRAFT_OUT, $side === self::CRAFT_IN => null,
                    $side >= self::CORRECTION && $side < self::DEPOSIT => Trade::proceeds($kind, $c),
                    default => $c,
                };
                $tl->add($kind, $ts, $side, $side === self::DEPOSIT ? $shown : $q, $total, null, $side === self::EXPIRY, house: $house);

                continue;
            }

            $a = &$acc[$k];
            $h = $hold[$k];
            $pnl = null;
            $total = $c;
            $moved = true;

            if ($side === self::BUY) {
                $h->buy($q, $c);
                $track && $lots[$k]->enqueue([0, $q]);
                $a['bq'] += $q;
                $a['bc'] += $c;
            } elseif ($side === self::CRAFT_OUT) {
                [$m, $cost] = $h->take($q);
                $crafted[$craft] = ($crafted[$craft] ?? 0) + $cost;
                $m > 0 && $consume($k, $m, 0, false);
                $m < $q && $shortages[$craft][$k] = ($shortages[$craft][$k] ?? 0) + $q - $m;
                $total = null;
            } elseif ($side === self::CRAFT_IN) {
                $total = $crafted[$craft] ?? 0;
                $h->buy($q, $total);
                $track && $lots[$k]->enqueue([$recipeOf[$craft] ?? 0, $q]);
                $a['bq'] += $q;
                $a['bc'] += $total;
            } elseif ($side === self::DEPOSIT) {
                $pnl = -$c;
                $moved = false;
                $craft === 0 && $lost += $c;
            } elseif ($side >= self::CORRECTION) {
                $before = $h->held;
                $correction = Trade::CORRECTIONS[$side - self::CORRECTION];
                $pnl = $h->correct($correction, $q, $c);
                $total = Trade::proceeds($correction, $c);
                ($m = min($q, $before)) > 0 && $consume($k, $m, $pnl ?? 0, false);
            } else {
                [$m, $rev, $cogs] = $h->sell($q, $c);

                $pnl = $rev - $cogs;
                $m > 0 && $consume($k, $m, $pnl, true);

                $a['sq'] += $m;
                $a['sr'] += $rev;
                $a['oq'] += $q - $m;
                $a['orev'] += $c - $rev;
            }

            $a['pnl'] += $pnl ?? 0;

            // A deposit or recipe always is; a sale or correction only when it moved P/L. Third: is it a sale. Fourth: its house.
            if ($collect && ($side === self::DEPOSIT || $pnl)) {
                $pnlEvents[] = [$ts, $pnl, $side === self::SALE, $house];
            }

            unset($a);

            if ($seq > 0) {
                $tl->add($kind, $ts, $side, $side === self::DEPOSIT ? $shown : $q, $total, $pnl, true, $moved ? $h : null, $house);
            }
        }

        $items = [];

        foreach ($acc as $k => $a) {
            $items[$k] = $a + ['inv' => $hold[$k]->held, 'cost' => $hold[$k]->cost];
        }

        $tl?->finish($hold[$tl->item] ?? null, $acc[$tl->item]['pnl'] ?? 0, $acc[$tl->item]['oq'] ?? 0);

        return new LedgerResult($items, $crafted, $recipeStats, $shortages, $pnlEvents, $lost);
    }
}
