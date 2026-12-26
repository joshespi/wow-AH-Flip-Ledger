<x-app-layout :title="__('Settings')" games="any">
    @php
        // field => [label, hint]; the limits come from the controller, which validates against the same ones.
        $numbers = [
            'target_margin_pct' => [__('Target margin (%)'), __('Sets the target sell price: average cost with this margin on top, after the :cut% AH cut.', ['cut' => \App\Support\Money::AH_CUT * 100])],
            'market_share_pct' => [__('Market share (%)'), __('The share of the region\'s sales you expect to capture. Days to sell is your stock divided by estimated sold per day times this.')],
            'stale_minutes' => [__('Warn when saved data is older than (minutes)'), null],
        ];
    @endphp

    <x-section :title="__('Preferences')" :description="__('Times are stored in UTC and shown in your timezone.')">
        <form method="post" action="{{ route('settings.update') }}" class="mt-6 space-y-6">
            @csrf
            @method('patch')

            <div>
                <x-input-label for="timezone" :value="__('Timezone')" />
                <div class="mt-1 flex gap-2" x-data="{
                        browser: Intl.DateTimeFormat().resolvedOptions().timeZone,
                        use() { if ([...$refs.zone.options].some(o => o.value === this.browser)) $refs.zone.value = this.browser },
                    }">
                    <select id="timezone" name="timezone" x-ref="zone" class="block w-full field">
                        @foreach ($timezones as $zone)
                            <option value="{{ $zone }}" @selected(old('timezone', $user->timezone) === $zone)>{{ $zone }}</option>
                        @endforeach
                    </select>
                    <x-secondary-button type="button" class="shrink-0" @click="use()" title="{{ __('Set this to the timezone your browser reports') }}">{{ __('Use this browser\'s') }}</x-secondary-button>
                </div>
                <x-input-error class="mt-2" :messages="$errors->get('timezone')" />
            </div>

            <div>
                <x-input-label for="region" :value="__('Region')" />
                <select id="region" name="region" class="mt-1 block w-full field">
                    @foreach ($regions as $code => $label)
                        <option value="{{ $code }}" @selected(old('region', $user->region) === $code)>{{ $label }}</option>
                    @endforeach
                </select>
                <x-input-error class="mt-2" :messages="$errors->get('region')" />
            </div>

            <fieldset>
                <legend class="text-sm font-medium text-ink-label">{{ __('Games I play') }}</legend>
                <p class="mt-1 text-sm text-ink-secondary">{{ __('Only these show up in the game switcher, the upload form and the combined view. Turning one off hides it; nothing is deleted, and an upload from a game turns it back on.') }}</p>
                <input type="hidden" name="games_form" value="1">
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-2 text-sm text-ink-label">
                    @foreach (\App\Support\Game::GAMES as $game)
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="games[]" value="{{ $game }}" @checked(in_array($game, old('games', $user->enabledGames()), true))>
                            <x-game-badge :game="$game" />
                        </label>
                    @endforeach
                </div>
                <x-input-error class="mt-2" :messages="$errors->get('games')" />
            </fieldset>

            <div>
                <x-input-label for="default_game" :value="__('Default game')" />
                <input type="hidden" name="default_game_form" value="1">
                <select id="default_game" name="default_game" class="field mt-1 block w-full">
                    <option value="">{{ __('Last one I picked') }}</option>
                    @foreach ($user->enabledGames() as $game)
                        <option value="{{ $game }}" @selected(old('default_game', $user->default_game) === $game)>{{ \App\Support\Game::label($game) }}</option>
                    @endforeach
                    @if ($user->playsSeveral())
                        <option value="{{ \App\Support\Game::ALL }}" @selected(old('default_game', $user->default_game) === \App\Support\Game::ALL)>{{ __('All games') }}</option>
                    @endif
                </select>
                <p class="mt-1 note">{{ __('What every screen opens on when you sign in. The sidebar switch still changes it for the session.') }}</p>
                <x-input-error class="mt-2" :messages="$errors->get('default_game')" />
            </div>

            @foreach ($user->enabledGames() as $game)
                @continue(! \App\Support\Game::market($game)->hasHouses())
                @php($markets = \App\Support\MarketHome::options($user, $game))
                <div>
                    @if ($markets === [])
                        <p class="text-sm font-medium text-ink-label">{{ __(':game home auction house', ['game' => \App\Support\Game::label($game)]) }}</p>
                        <p class="mt-1 note">{{ __('Scan an auction house in game and upload first, then pick it here.') }}</p>
                    @else
                        <x-input-label for="home-{{ $game }}" :value="__(':game home auction house', ['game' => \App\Support\Game::label($game)])" />
                        <select id="home-{{ $game }}" name="home_markets[{{ $game }}]" class="mt-1 block w-full field">
                            <x-market-options :markets="$markets" :selected="old('home_markets.'.$game, \App\Support\MarketHome::stored($user, $game)?->key())" />
                        </select>
                        <p class="mt-1 note">{{ __('Prices across the site come from this auction house.') }}</p>
                    @endif
                    <x-input-error class="mt-2" :messages="$errors->get('home_markets.'.$game)" />
                </div>
            @endforeach

            @foreach ($numbers as $name => [$label, $hint])
                @php([, $min, $max, $step] = $limits[$name])
                <x-field :id="$name" :label="$label" type="number" :name="$name" :step="$step" :min="$min" :max="$max" :value="old($name, $user->{$name})" :error="$errors->get($name)">
                    @if ($hint)
                        <p class="mt-1 note">{{ $hint }}</p>
                    @endif
                </x-field>
            @endforeach

            <fieldset class="space-y-3">
                <legend class="text-sm font-medium text-ink">{{ __('Price alert emails') }}</legend>
                <p class="note">{{ __('Off by default. When on, you get one email after a price refresh (Retail) or after you upload a fresh scan (Forever, Classic) listing what changed, and never more than one email per item and rule in :h hours.', ['h' => config('ledger.alerts.cooldown_hours')]) }}</p>
                @foreach ([
                    'alerts_enabled' => [__('Send me price alerts'), null],
                    'alert_buy_target' => [__('A watchlist item reaches its buy target'), __('Floor at or under the target you set on the Market page.')],
                    'alert_sell_target' => [__('A watchlist item reaches its sell target'), __('Floor at or over the target you set on the Market page.')],
                    'alert_profit' => [__('A position moves into profit'), __('The floor clears break-even after the AH cut, for items you hold.')],
                ] as $field => [$label, $hint])
                    <div @class(['ms-6' => $field !== 'alerts_enabled'])>
                        <input type="hidden" name="{{ $field }}" value="0">
                        <label class="inline-flex items-center gap-2 text-sm text-ink-label">
                            <input type="checkbox" name="{{ $field }}" value="1" @checked(old($field, $user->{$field})) class="rounded border-line-control text-indigo-600 focus:ring-indigo-500">
                            {{ $label }}
                        </label>
                        @if ($hint)<p class="ms-6 note">{{ $hint }}</p>@endif
                    </div>
                @endforeach
            </fieldset>

            <div class="flex items-center gap-4">
                <x-primary-button>{{ __('Save') }}</x-primary-button>
                <x-saved :when="session('status') === 'settings-updated'" />
            </div>
        </form>
    </x-section>

    @if ($pcs->isNotEmpty() || config('ledger.desktop.enabled'))
        <x-section :title="__('Connected PCs')"
                   :description="__('PCs where the WoW Flip Ledger app uploads to this account. Changing your password disconnects all of them.')">
            @if (session('status') === 'pc-approved')
                <x-success class="mt-4">{{ __(':pc is connecting. You can go back to the app.', ['pc' => session('pc')]) }}</x-success>
            @elseif (session('status') === 'pc-cancelled')
                <x-success class="mt-4">{{ __('Cancelled. The PC was not connected.') }}</x-success>
            @elseif (session('status') === 'pc-disconnected')
                <x-success class="mt-4">{{ __('Disconnected. That PC can no longer upload.') }}</x-success>
            @endif

            @if ($pcs->isEmpty())
                <p class="empty">{{ __('None yet. Click Connect in the app.') }}</p>
            @else
                <ul class="mt-4 space-y-3">
                    @foreach ($pcs as $pc)
                        <li class="flex items-center justify-between gap-4">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-ink">{{ $pc->name }}</p>
                                <p class="note">
                                    {{ __('Connected') }} <x-time :at="$pc->created_at" /> ·
                                    @if ($pc->last_used_at) {{ __('last used') }} <x-time :at="$pc->last_used_at" /> @else {{ __('not used yet') }} @endif
                                </p>
                            </div>
                            <form method="post" action="{{ route('devices.destroy', $pc->id) }}">
                                @csrf
                                @method('delete')
                                <button type="submit" class="link-danger text-sm" aria-label="{{ __('Disconnect :pc', ['pc' => $pc->name]) }}">{{ __('Disconnect') }}</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-section>
    @endif

    <x-section :title="__('Your data')"
               :description="__('Download everything this site holds about you as a zip of CSV files: trades, sales, expirations, cancellations, watchlist, uploads and account settings. Passwords are not included.')">
        <div class="mt-4 flex flex-wrap items-center gap-4">
            <x-primary-button :href="route('settings.export')">{{ __('Download my data') }}</x-primary-button>
            <a href="{{ route('profile.edit') }}" class="link-danger text-sm">{{ __('Delete my account') }}</a>
        </div>
    </x-section>
</x-app-layout>
