{{-- `hidden` also drops the page's gap around it: with no scans there is nothing to name. --}}
<div @if ($markets === []) hidden @endif>
    @if ($markets !== [])
        <form wire:submit="save" class="card flex flex-wrap items-center gap-x-4 gap-y-2 p-4 text-sm sm:px-6">
            <p class="text-ink-secondary">
                {{ __('Prices from') }} <span class="font-medium text-ink"><x-market-name :market="$current" /></span>
            </p>
            @if (count($markets) > 1)
                <label for="home-market" class="sr-only">{{ __('Home auction house') }}</label>
                <select id="home-market" wire:model="market" aria-describedby="home-market-note" class="field text-sm">
                    <x-market-options :markets="$markets" />
                </select>
                <x-secondary-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('Switch') }}</x-secondary-button>
                <p id="home-market-note" class="note">{{ __('Saved as your home auction house for the whole site.') }}</p>
            @endif
            <x-input-error :messages="$errors->get('market')" />
        </form>
    @endif
</div>
