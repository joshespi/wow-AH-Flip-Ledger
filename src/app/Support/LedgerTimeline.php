<?php

namespace App\Support;

/**
 * One item's events as LedgerService replays them, for the item page: the newest `limit` rows
 * (oldest first), the running position after each stock move, the buy and sale points for the
 * chart and the final position. Rows the ledger does not count are kept, marked untracked.
 */
final class LedgerTimeline
{
    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public int $total = 0;

    /** @var list<array{ts: int, held: int, avg: ?float}> */
    public array $steps = [];

    /** @var list<array{ts: int, unit: int, qty: int}> */
    public array $buys = [];

    /** @var list<array{ts: int, unit: int, qty: int}> */
    public array $sales = [];

    /** @var array{held: int, avg: ?float, realized: int, own_qty: int} */
    public array $position = ['held' => 0, 'avg' => null, 'realized' => 0, 'own_qty' => 0];

    public function __construct(public readonly int|string $item, public readonly int $limit) {}

    /**
     * @param  ?Holding  $h  the item's stock after the event, when the event moved it and counted
     */
    public function add(string $kind, int $ts, int $order, int $qty, ?int $total, ?int $pnl, bool $tracked, ?Holding $h = null, string $house = ''): void
    {
        $pnlOnly = $kind === 'deposit' || $kind === 'recipe';
        // A deposit's total is the loss, not a price: no per-unit figure.
        $row = ['ts' => $ts, 'order' => $order, 'kind' => $kind, 'qty' => $qty, 'total' => $total,
            'unit' => $total === null || $pnlOnly ? null : Money::unit($total, $qty), 'pnl' => $pnl, 'tracked' => $tracked, 'house' => $house];

        if ($h !== null) {
            $row['held'] = $h->held;
            $row['avg'] = $h->avg();
            $this->steps[] = ['ts' => $ts, 'held' => $h->held, 'avg' => $row['avg']];
        }

        if ($kind === 'buy' || $kind === 'sale') {
            $this->{$kind === 'buy' ? 'buys' : 'sales'}[] = ['ts' => $ts, 'unit' => $row['unit'], 'qty' => $qty];
        }

        $this->rows[] = $row;
        $this->total++;

        if (count($this->rows) > 2 * $this->limit) {
            $this->rows = array_slice($this->rows, -$this->limit);
        }
    }

    public function finish(?Holding $h, int $realized, int $ownQty): void
    {
        $this->rows = array_slice($this->rows, -$this->limit);
        $this->position = ['held' => $h->held ?? 0, 'avg' => $h?->avg(), 'realized' => $realized, 'own_qty' => $ownQty];
    }
}
