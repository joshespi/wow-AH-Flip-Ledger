{{-- Under the freshness strip: says which game the page shows when that is not plainly Retail, and
     where a page cannot follow the switch. Nothing at all for a user who plays one game. `games`
     is how the page uses the switch (AppLayout::GAMES_*); `game` the game a page names itself
     (AppLayout $game), which it then shows instead of the switch's. --}}
@use('App\Support\Game')
@use('App\View\Components\AppLayout')
@props(['games' => AppLayout::GAMES_ONE, 'game' => null])

@php
    $user = auth()->user();
    $view = $user->gameView();
    $active = $game ?? $user->activeGame();
    $note = match (true) {
        $game === null && $view === Game::ALL && $games !== AppLayout::GAMES_ANY => __('This page works on one game at a time and is showing :game. Pick a game to work in another ledger.', ['game' => Game::label($active)]),
        $games === AppLayout::GAMES_MARKET && ! Game::market($active)->sharedCatalog() => __(':game has no price feed yet, so market numbers here are Retail only.', ['game' => Game::label($active)]),
        default => null,
    };
@endphp

{{-- A page naming its game shows it in its own heading. --}}
@if ($note || ($game === null && $view !== $user->enabledGames()[0]))
    <div class="px-4 pt-4 sm:px-6 lg:px-8">
        <div class="flex flex-wrap items-center gap-2 text-sm text-ink-secondary">
            @if ($view === Game::ALL)
                @foreach ($user->enabledGames() as $g)<x-game-badge :game="$g" />@endforeach
            @else
                <x-game-badge :game="$view" />
            @endif
            @if ($note)<span>{{ $note }}</span>@endif
        </div>
    </div>
@endif
