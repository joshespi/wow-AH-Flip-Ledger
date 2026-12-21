<?php

namespace App\Livewire\Concerns;

use Illuminate\Database\Eloquent\Builder;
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

    /** The page named its game (item page ?game=), so the session's switch does not apply. */
    #[Locked]
    public bool $pinnedGame = false;

    /** $game: the page's own game, used when it is one of the user's enabled games; else the active game. */
    protected function lockGame(?string $game = null): void
    {
        $user = auth()->user();
        $pinned = $user->enabledGame($game);
        $this->pinnedGame = $pinned !== null;
        $this->game = $pinned ?? $user->activeGame();
    }

    /**
     * $game for a write; refused once the session shows another game, or for a pinned game once
     * it is no longer enabled (inside attempt(), it becomes a form error).
     */
    protected function writeGame(): string
    {
        $user = auth()->user();

        if ($this->pinnedGame ? ! in_array($this->game, $user->enabledGames(), true) : $user->activeGame() !== $this->game) {
            throw new InvalidArgumentException(__('The game changed in another tab. Reload this page.'));
        }

        return $this->game;
    }

    /**
     * writeGame() for a write on an existing row ($rows: the user's row or rows, already scoped by
     * ownedBy(); they share one game); also refused when it is another game's. No such row is left
     * to the service.
     */
    protected function writeRowGame(Builder $rows): void
    {
        $game = $this->writeGame();
        $rowGame = $rows->value('game');

        if ($rowGame !== null && $rowGame !== $game) {
            throw new InvalidArgumentException(__('That entry belongs to another game.'));
        }
    }
}
