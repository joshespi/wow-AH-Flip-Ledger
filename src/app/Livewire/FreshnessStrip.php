<?php

namespace App\Livewire;

use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The header freshness strip, re-rendered every few minutes while the tab is visible. */
class FreshnessStrip extends Component
{
    /** The page's own game (AppLayout $game), null for the active game. */
    #[Locked]
    public ?string $game = null;

    public function render(): View
    {
        return view('livewire.freshness-strip');
    }
}
