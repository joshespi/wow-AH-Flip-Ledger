<?php

namespace App\Livewire;

use App\Livewire\Concerns\LocksGame;
use App\Livewire\Concerns\ReportsErrors;
use App\Models\WatchlistItem;
use App\Services\TradesService;
use App\Services\WatchlistService;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Component;

class Market extends Component
{
    use LocksGame;
    use ReportsErrors;

    public string $item = '';

    public string $group = '';

    // Row being edited.
    public ?int $editing = null;

    public string $buy = '';

    public string $sell = '';

    public string $editGroup = '';

    public string $notes = '';

    public function mount(): void
    {
        $this->lockGame();
    }

    public function add(TradesService $items, WatchlistService $watchlist): void
    {
        $add = function () use ($items, $watchlist): void {
            $user = auth()->user();
            $game = $this->writeGame();
            $watchlist->add($user, $items->resolveItem($this->item, ItemName::watchlistNamer($user, $game), $game), $this->group, $game);
        };

        if ($this->attempt('add', $add)) {
            $this->reset('item');
            $this->message = __('Added to your watchlist.');
        }
    }

    public function edit(int $id): void
    {
        $row = $this->row($id)->inGame($this->game)->first();

        if ($row === null) {
            return;
        }

        $this->resetErrorBag();
        $this->editing = $id;
        $this->buy = Money::fmtOrEmpty($row->target_buy_copper);
        $this->sell = Money::fmtOrEmpty($row->target_sell_copper);
        $this->editGroup = (string) $row->group_name;
        $this->notes = (string) $row->notes;
    }

    public function cancel(): void
    {
        $this->reset('editing', 'buy', 'sell', 'editGroup', 'notes');
        $this->resetErrorBag();
    }

    public function save(WatchlistService $watchlist): void
    {
        $save = function () use ($watchlist): void {
            $this->writeRowGame($this->row((int) $this->editing));
            $watchlist->update(auth()->user(), (int) $this->editing, $this->buy, $this->sell, $this->editGroup, $this->notes);
        };

        if ($this->attempt('edit', $save)) {
            $this->cancel();
        }
    }

    public function remove(int $id, WatchlistService $watchlist): void
    {
        $remove = function () use ($id, $watchlist): void {
            $this->writeRowGame($this->row($id));
            $watchlist->remove(auth()->user(), $id);
        };

        if ($this->attempt('list', $remove) && $this->editing === $id) {
            $this->cancel();
        }
    }

    public function move(int $id, int $direction, WatchlistService $watchlist): void
    {
        $this->attempt('list', function () use ($id, $direction, $watchlist): void {
            $this->writeRowGame($this->row($id));
            $watchlist->move(auth()->user(), $id, $direction);
        });
    }

    public function render(WatchlistService $watchlist): View
    {
        return view('livewire.market', [
            'rows' => $watchlist->rows(auth()->user(), $this->game),
            'game' => $this->game,
            'volume' => Game::market($this->game)->hasVolume(),
        ]);
    }

    private function row(int $id): Builder
    {
        return WatchlistItem::ownedBy(auth()->id())->whereKey($id);
    }
}
