{{-- Which auction house the page's prices come from, and the way to change it (Livewire\MarketSwitch).
     Nothing for a game without houses. For pages that follow the game switch. --}}
@props(['game'])

@if (\App\Support\Game::market($game)->hasHouses())
    <livewire:market-switch />
@endif
