<?php

namespace App\Livewire;

use App\Livewire\Concerns\LocksGame;
use App\Livewire\Concerns\ReportsErrors;
use App\Services\ReconcileService;
use App\Support\Bounds;
use App\Support\Game;
use App\Support\Money;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Component;

class Reconcile extends Component
{
    use LocksGame;
    use ReportsErrors;

    /** Candidate being corrected before it is accepted. */
    public ?int $editing = null;

    public string $qty = '';

    public string $cost = '';

    public string $time = '';

    /** Whether the candidate being edited is also sold to a vendor, at $vendorEach a unit. */
    public bool $vendoring = false;

    public string $vendorEach = '';

    /** @var list<int|string> Candidate ids ticked for a bulk action. */
    public array $selected = [];

    /** pending() once per request: selectAll() and render() share it; afterAttempt() drops it after a write. */
    private ?array $pendingRows = null;

    public function mount(): void
    {
        $this->lockGame();
    }

    public function accept(int $id, ReconcileService $reconcile): void
    {
        if ($this->attempt('row'.$id, function () use ($reconcile, $id) {
            $this->writeGame();
            $reconcile->accept(auth()->user(), $this->pendingHere($reconcile, $id));
        })) {
            $this->message = __('Buy added.');
        }
    }

    public function edit(int $id, ReconcileService $reconcile, bool $vendor = false): void
    {
        $user = auth()->user();
        $c = $reconcile->findPending($user, $id, $this->game);

        if ($c === null) {
            return;
        }

        $this->resetErrorBag();
        $this->editing = $id;
        $this->qty = (string) $c->qty;
        $this->cost = Money::fmt((int) $c->cost_copper);
        $this->time = $user->inputTime($c->at);
        $this->vendoring = $vendor;
        $this->vendorEach = '';

        // Start from what the vendor paid last time for this item, else Blizzard's sell price.
        if ($vendor && ($last = $reconcile->vendorUnit($user, (int) $c->item_id, $c->game)) !== null) {
            $this->vendorEach = Money::fmt($last);
        }
    }

    public function cancel(): void
    {
        $this->reset('editing', 'qty', 'cost', 'time', 'vendoring', 'vendorEach');
        $this->resetErrorBag();
    }

    public function saveEdited(ReconcileService $reconcile): void
    {
        $id = (int) $this->editing;
        $user = auth()->user();
        $vendoring = $this->vendoring;

        $saved = $this->attempt('row'.$id, function () use ($reconcile, $user, $id, $vendoring) {
            $this->writeGame();
            $this->pendingHere($reconcile, $id);
            $qty = Bounds::quantityInput($this->qty);
            $cost = Money::parseGold($this->cost);
            $ts = $user->parseInputTime($this->time);

            return $vendoring
                ? $reconcile->acceptVendored($user, $id, Money::parseGold($this->vendorEach), $qty, $cost, $ts)
                : $reconcile->accept($user, $id, $qty, $cost, $ts);
        });

        if ($saved) {
            $this->cancel();
            $this->message = $vendoring ? __('Buy added and vendored.') : __('Buy added.');
        }
    }

    public function ignore(int $id, ReconcileService $reconcile): void
    {
        if (! $this->attempt('row'.$id, function () use ($reconcile, $id) {
            $this->writeGame();
            $reconcile->ignore(auth()->user(), $this->pendingHere($reconcile, $id));
        })) {
            return;
        }

        if ($this->editing === $id) {
            $this->cancel();
        }

        $this->message = __('Suggestion ignored.');
    }

    public function acceptSelected(ReconcileService $reconcile): void
    {
        $this->bulk($reconcile, fn (array $ids) => $reconcile->acceptMany(auth()->user(), $ids),
            ':n buy added.|:n buys added.', ':n skipped (implausible values or already handled).');
    }

    public function vendorSelected(ReconcileService $reconcile): void
    {
        $this->bulk($reconcile, fn (array $ids) => $reconcile->acceptVendoredMany(auth()->user(), $ids),
            ':n buy added and vendored.|:n buys added and vendored.',
            ':n skipped (no vendor price known for the item, or already handled). Use Vendored on a row to set one.');
    }

    public function ignoreSelected(ReconcileService $reconcile): void
    {
        $this->bulk($reconcile, fn (array $ids) => $reconcile->ignoreMany(auth()->user(), $ids), ':n suggestion ignored.|:n suggestions ignored.');
    }

    /**
     * A bulk action on the ticked ids, through attempt(): $many does it, on those still pending in
     * this page's game, and returns how many it handled. Then the selection is cleared and the message says what was done and, given
     * $skippedText, what was skipped.
     *
     * @param  callable(list<int>): int  $many
     */
    private function bulk(ReconcileService $reconcile, callable $many, string $doneText, ?string $skippedText = null): void
    {
        $ids = $this->selectedIds();
        $done = 0;

        if ($ids === [] || ! $this->attempt('bulk', function () use ($reconcile, $many, $ids, &$done) {
            $done = $many($reconcile->pendingIds(auth()->user(), $this->writeGame(), $ids));
        })) {
            return;
        }

        $this->reset('selected', 'editing');
        $this->message = trans_choice($doneText, $done, ['n' => $done])
            .($skippedText !== null && count($ids) > $done ? ' '.__($skippedText, ['n' => count($ids) - $done]) : '');
    }

    /** $id when it is a pending candidate of this page's game; a candidate of another game reads as handled. */
    private function pendingHere(ReconcileService $reconcile, int $id): int
    {
        if ($reconcile->findPending(auth()->user(), $id, $this->game) === null) {
            throw new InvalidArgumentException(__('That suggestion was already handled.'));
        }

        return $id;
    }

    protected function afterAttempt(bool $ok): void
    {
        $this->pendingRows = null;
    }

    /** @return list<array<string, mixed>> */
    private function pendingRows(ReconcileService $reconcile): array
    {
        return $this->pendingRows ??= $reconcile->pending(auth()->user(), $this->game);
    }

    public function selectAll(ReconcileService $reconcile, bool $skipDoubles = false): void
    {
        $rows = $this->pendingRows($reconcile);
        $this->selected = array_column($skipDoubles ? array_filter($rows, fn (array $r): bool => ! $r['double']) : $rows, 'id');
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    /**
     * At most a page's worth: the list comes from the client.
     *
     * @return list<int>
     */
    private function selectedIds(): array
    {
        $ids = array_filter(array_map('intval', $this->selected), fn (int $id): bool => $id > 0);

        return array_slice(array_values(array_unique($ids)), 0, ReconcileService::LIMIT);
    }

    public function render(ReconcileService $reconcile): View
    {
        $user = auth()->user();
        $rows = $this->pendingRows($reconcile);
        $shown = array_column($rows, 'id');

        // Rows that were handled elsewhere drop out of the selection.
        $this->selected = array_values(array_intersect(array_map('intval', $this->selected), $shown));

        return view('livewire.reconcile', ['rows' => $rows, 'vendored' => $reconcile->vendoredTotals($user, $this->game), 'houses' => Game::market($this->game)->hasHouses()]);
    }
}
