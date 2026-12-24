<?php

namespace App\Livewire;

use App\Livewire\Concerns\LocksGame;
use App\Livewire\Concerns\PicksItems;
use App\Livewire\Concerns\ReportsErrors;
use App\Models\Trade;
use App\Services\TradesService;
use App\Support\Bounds;
use App\Support\Game;
use App\Support\Money;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The trades page: add a buy, paste chat lines, and the list with its row actions (crafts
 * included). The "Record a craft" form is Crafts, embedded in the view.
 */
class Trades extends Component
{
    use LocksGame;
    use PicksItems;
    use ReportsErrors;
    use WithPagination;

    private const PER_PAGE = 25;

    // Add / edit form. `editing` is a trade id while editing a row, null while adding.
    public ?int $editing = null;

    public string $item = '';

    public string $qty = '';

    public string $cost = '';

    public string $time = '';

    public string $note = '';

    /** AuctionHouse code, '' for unknown; only shown for games with houses. */
    public string $house = '';

    public string $pasted = '';

    public ?int $editingCraft = null;

    public string $craftEditTime = '';

    public ?int $repeatingCraft = null;

    public string $repeatQty = '';

    public string $repeatTime = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(): void
    {
        $this->lockGame();
        $this->time = auth()->user()->inputTime();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    /** Per-unit price of the lot being typed, or null until qty and cost both read. */
    #[Computed]
    public function unitCopper(): ?int
    {
        $qty = Bounds::wholeNumber($this->qty);
        $cost = Money::tryParseGold($this->cost);

        return $qty > 0 && $cost !== null ? intdiv($cost * 2 + $qty, $qty * 2) : null;
    }

    public function save(TradesService $trades): void
    {
        $user = auth()->user();

        $saved = $this->attempt('form', function () use ($trades, $user) {
            $itemId = $trades->resolveItem($this->item, $user, $this->game);
            $qty = Bounds::quantityInput($this->qty);
            $cost = Money::parseGold($this->cost);
            $ts = $user->parseInputTime($this->time);

            if ($this->editing === null) {
                $trades->add($user, $itemId, $qty, $cost, $ts, $this->note, game: $this->writeGame(), house: $this->house);
                $this->message = __('Buy added.');
            } else {
                $this->writeRowGame(Trade::ownedBy($user)->whereKey($this->editing));
                $trades->update($user, $this->editing, $itemId, $qty, $cost, $ts, $this->note, $this->house);
                $this->message = __('Buy updated.');
            }
        });

        if ($saved) {
            $this->resetForm();
        }
    }

    public function edit(int $id): void
    {
        $t = Trade::ownedBy(auth()->id())->where('side', Trade::SIDE_BUY)->whereNull('craft_id')->findOrFail($id);

        $this->resetErrorBag();
        $this->message = null;
        $this->editing = $t->id;
        $this->item = 'i:'.$t->item_id;
        $this->qty = (string) $t->qty;
        $this->cost = Money::fmt($t->cost_copper);
        $this->time = auth()->user()->inputTime($t->traded_at);
        $this->note = (string) $t->note;
        $this->house = $t->house;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function delete(int $id, TradesService $trades): void
    {
        if (! $this->attempt('form', function () use ($trades, $id) {
            $this->writeRowGame(Trade::ownedBy(auth()->user())->whereKey($id));
            $trades->delete(auth()->user(), $id);
        })) {
            return;
        }

        if ($this->editing === $id) {
            $this->resetForm();
        }

        $this->message = __('Deleted.');
    }

    public function addPasted(TradesService $trades): void
    {
        $added = 0;

        if (! $this->attempt('pasted', function () use ($trades, &$added) {
            $added = $trades->addPasted(auth()->user(), $this->pasted, time(), $this->writeGame());
        })) {
            return;
        }

        $this->pasted = '';
        $this->message = trans_choice(':n buy added from your paste.|:n buys added from your paste.', $added, ['n' => $added]);
    }

    public function startRepeatCraft(int $craftId): void
    {
        $user = auth()->user();
        $qty = Trade::ownedBy($user)->inGame($this->game)->where('side', Trade::SIDE_CRAFTIN)->whereKey($craftId)->valueOrFail('qty');
        $this->resetErrorBag('repeat');
        $this->repeatingCraft = $craftId;
        $this->repeatQty = (string) $qty;
        $this->repeatTime = $user->inputTime(seconds: true);
    }

    public function cancelRepeatCraft(): void
    {
        $this->reset('repeatingCraft', 'repeatQty', 'repeatTime');
        $this->resetErrorBag('repeat');
    }

    public function saveRepeatCraft(TradesService $trades): void
    {
        $user = auth()->user();
        $this->resetErrorBag('repeat');
        if ($this->repeatingCraft !== null && $this->attempt('repeat', fn () => $trades->repeatCraft(
            $user, $this->repeatingCraft, Bounds::quantityInput($this->repeatQty), $user->parseInputTime($this->repeatTime), $this->writeGame()
        ))) {
            $this->message = __('Craft recorded.');
            $this->cancelRepeatCraft();
            $this->resetPage();
        }
    }

    public function editCraftTime(int $craftId): void
    {
        $user = auth()->user();
        $t = Trade::ownedBy($user)->where('craft_id', $craftId)->firstOrFail();

        $this->editingCraft = $craftId;
        $this->craftEditTime = $user->inputTime($t->traded_at, seconds: true);
    }

    public function cancelCraftTime(): void
    {
        $this->reset('editingCraft', 'craftEditTime');
    }

    public function saveCraftTime(TradesService $trades): void
    {
        $user = auth()->user();

        if ($this->editingCraft !== null && $this->attempt('form', function () use ($trades, $user) {
            $this->writeRowGame(Trade::ownedBy(auth()->user())->where('craft_id', $this->editingCraft));
            $trades->updateCraftTime($user, $this->editingCraft, $user->parseInputTime($this->craftEditTime));
        })) {
            $this->message = __('Craft time updated.');
            $this->reset('editingCraft', 'craftEditTime');
        }
    }

    public function deleteCraft(int $craftId, TradesService $trades): void
    {
        if ($this->attempt('form', function () use ($trades, $craftId) {
            $this->writeRowGame(Trade::ownedBy(auth()->user())->where('craft_id', $craftId));
            $trades->deleteCraft(auth()->user(), $craftId);
        })) {
            $this->message = __('Craft deleted.');
        }
    }

    /** Crafts recorded one: show it at the top of the list. */
    #[On('craft-recorded')]
    public function craftRecorded(): void
    {
        $this->message = null;
        $this->resetPage();
    }

    /** A write here may change the stock the craft form keeps. */
    protected function afterAttempt(bool $ok): void
    {
        if ($ok) {
            $this->dispatch('stock-changed')->to(Crafts::class);
        }
    }

    public function render(TradesService $trades): View
    {
        $query = $trades->list(auth()->user(), $this->game, $this->search);
        $rows = $query->paginate(self::PER_PAGE);

        // A delete emptied the last page: show the new last page instead of "no buys".
        if ($rows->isEmpty() && $rows->currentPage() > 1) {
            $this->setPage($rows->lastPage());
            $rows = $query->paginate(self::PER_PAGE);
        }

        return view('livewire.trades', ['rows' => $rows, 'user' => auth()->user(), 'houses' => Game::market($this->game)->hasHouses()]);
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->reset('editing', 'item', 'qty', 'cost', 'note', 'house');
        $this->time = auth()->user()->inputTime();
    }
}
