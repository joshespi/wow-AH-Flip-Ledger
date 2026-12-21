<?php

namespace App\Livewire\Concerns;

use InvalidArgumentException;
use Livewire\Attributes\Locked;

/**
 * The game a page was drawn for. Reads and writes use $game, never the session's active game:
 * switching the game in another tab must not make "Add" land in a ledger this page isn't showing.
 * Call lockGame() first thing in mount().
 */
trait LocksGame
{
    #[Locked]
    public string $game = '';

    protected function lockGame(): void
    {
        $this->game = auth()->user()->activeGame();
    }

    /** $game for a write; refused once the session shows another game (inside attempt(), it becomes a form error). */
    protected function writeGame(): string
    {
        if (auth()->user()->activeGame() !== $this->game) {
            throw new InvalidArgumentException(__('The game changed in another tab. Reload this page.'));
        }

        return $this->game;
    }
}
