<?php

namespace App\Livewire;

use App\Livewire\Concerns\LocksGame;
use App\Livewire\Concerns\ReportsErrors;
use App\Services\HomeMarketService;
use App\Support\MarketHome;
use Illuminate\View\View;
use Livewire\Component;

/** Names the market a page's prices come from and changes the home market (<x-market-switch>). */
class MarketSwitch extends Component
{
    use LocksGame;
    use ReportsErrors;

    /** An AuctionMarket::key(), '' for automatic. */
    public string $market = '';

    public function mount(): void
    {
        $this->lockGame();
        $this->market = (string) MarketHome::stored(auth()->user(), $this->game)?->key();
    }

    public function save(HomeMarketService $homes): void
    {
        if ($this->attempt('market', fn () => $homes->set(auth()->user(), $this->writeGame(), $this->market === '' ? null : $this->market))) {
            // The page around it and the header show the old market's prices; the URL keeps their filters.
            $this->js('window.location.reload()');
        }
    }

    public function render(): View
    {
        $choices = MarketHome::choices(auth()->user(), $this->game);

        return view('livewire.market-switch', ['markets' => $choices['options'], 'current' => $choices['home']]);
    }
}
