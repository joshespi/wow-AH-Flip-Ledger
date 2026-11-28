@use('App\Support\Game')
<x-app-layout :title="__('Send to addon')">
    <div class="max-w-3xl space-y-6">
        <x-section :title="__('Your :game ledger for the addon', ['game' => Game::label($game)])" width="max-w-none"
                   :description="__('Addons cannot reach the internet, so the ledger travels as text you paste in game. It holds your open positions, their prices and your P/L, as of your last upload.')">
            <div class="mt-4 space-y-3" x-data="{ copied: false }">
                <label for="addon-import" class="dl-label">{{ __(':count positions', ['count' => count($feed['positions'])]) }}</label>
                <textarea id="addon-import" x-ref="text" readonly rows="5"
                          class="field code-block w-full break-all font-mono"
                          @focus="$el.select()">{{ $string }}</textarea>
                <div class="flex flex-wrap items-center gap-3">
                    <x-primary-button type="button"
                                      @click="$refs.text.select(); navigator.clipboard.writeText($refs.text.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                        {{ __('Copy') }}
                    </x-primary-button>
                    <span x-show="copied" x-cloak class="text-sm text-ink-secondary" role="status">{{ __('Copied.') }}</span>
                </div>
                @if ($feed['truncated'])
                    <p class="note">{{ __('Only your first :n positions fit.', ['n' => count($feed['positions'])]) }}</p>
                @endif
                @unless ($hasMarket)
                    <p class="note">{{ __(':game prices come from your own auction house scans.', ['game' => Game::label($game)]) }}</p>
                @endunless
            </div>
        </x-section>

        <x-section :title="__('In game')" width="max-w-none">
            <ol class="mt-4 list-decimal space-y-1 ps-5 text-sm text-ink-secondary">
                <li>{{ __('Type /wfl import in chat.') }}</li>
                <li>{{ __('Paste the text into the box (Ctrl+V) and press Import.') }}</li>
                <li>{{ __('Item tooltips and the /wfl panel now show your positions. Buys and sales you make after your last upload are added on top, marked "since import".') }}</li>
            </ol>
            <p class="note mt-3">{{ __('The text is made for :game and the addon refuses it in another game. Upload again and paste a new copy to bring it up to date.', ['game' => Game::label($game)]) }}</p>
        </x-section>
    </div>
</x-app-layout>
