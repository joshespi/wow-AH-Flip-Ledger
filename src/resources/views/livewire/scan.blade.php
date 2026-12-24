<div class="space-y-6">
    @if ($message)
        <x-success>{{ $message }}</x-success>
    @endif

    <x-market-switch :game="$game" />

    <x-section :title="__('Scan the market')" width="max-w-none"
               :description="\App\Support\Game::market($game)->sharedCatalog() ? __('Finds items that look cheap right now compared with their own recent prices, so you can decide what to buy and relist. Pick a ranking, narrow it with the filters if you like, then click an item to see its price history, or Watch it to keep an eye on it.') : __('Compare prices from your :game addon scans of one auction house. Click an item to see its price history.', ['game' => \App\Support\Game::label($game)])">
        <div class="mt-4 flex flex-wrap gap-1" role="group" aria-label="{{ __('Ranking') }}">
            @foreach ($modes as $key => $label)
                <button type="button" wire:click="$set('mode', '{{ $key }}')" aria-pressed="{{ $activeMode === $key ? 'true' : 'false' }}"
                        class="seg py-1 text-xs">{{ $label }}</button>
            @endforeach
        </div>
        <p class="mt-2 note">
            @switch($activeMode)
                @case('margin') {{ __('Typical price after the AH cut, minus the floor, per unit. Biggest first.') }} @break
                @case('volume') {{ __('Items at or under typical that sell the most units per day.') }} @break
                @case('winners') {{ __('Items you have already made money on (sales after the cut beat your buys) that are at or under typical now.') }} @break
                @default {{ __('Floor versus typical, cheapest first.') }}
            @endswitch
        </p>
        <div class="mt-4 flex flex-wrap items-end gap-4">
            <x-field class="w-32" id="s-disc" :label="__('Min % under typical')" inputmode="decimal" wire:model.live.debounce.400ms="minDiscount" placeholder="e.g. 25">
                <p class="mt-1 note">{{ __('Floor at least this far below typical') }}</p>
            </x-field>
            @if ($volume)
            <x-field class="w-32" id="s-sold" :label="__('Min sold / day')" inputmode="numeric" wire:model.live.debounce.400ms="minSold" placeholder="e.g. 20">
                <p class="mt-1 note">{{ __('Skip slow sellers') }}</p>
            </x-field>
            @endif
            <x-field class="w-32" id="s-id" :label="__('Min item ID')" inputmode="numeric" wire:model.live.debounce.400ms="minItemId">
                <p class="mt-1 note">{{ __('Higher IDs are newer items') }}</p>
            </x-field>
            <x-field class="w-24" id="s-top" :label="__('Show top')" inputmode="numeric" wire:model.live.debounce.400ms="top" :placeholder="config('ledger.market.scan_default_top')" />
        </div>
        <x-input-error class="mt-2" :messages="$errors->get('add')" />
    </x-section>

    <div class="card p-4 sm:p-6">
        <x-loading-status target="minDiscount,minSold,minItemId,top,mode,sortBy">{{ __('Updating scan results…') }}</x-loading-status>
        @if ($rows === [])
            @if ($days < \App\Support\MarketStats::minDays())
                <p class="text-sm font-medium text-ink">{{ __('Still collecting price history.') }}</p>
                <p class="mt-1 text-sm text-ink-secondary">{{ __(':have of :need days collected. Scan compares today\'s price with each item\'s own history, so it starts ranking items once they have :need days of data. Until then, the item pages still show the price chart so far.', ['have' => $days, 'need' => \App\Support\MarketStats::minDays()]) }}@if (\App\Support\Game::market($game)->hasHouses()) {{ __('Each auction house collects its own history.') }}@endif</p>
            @else
                <p class="empty">{{ __('Nothing matches. Try clearing the filters above, or pick a different ranking.') }}</p>
            @endif
        @else
            <x-table :label="__('Scan results')" :caption="__('Items cheapest against their typical price.')">
                <thead>
                    <tr>
                        @foreach (['name' => __('Item'), 'floor' => __('Floor'), 'recent' => __('Recent'), 'typical' => __('Typical'), 'ratio' => __('Floor / typical'), 'margin' => __('Margin / unit'), 'roi' => __('ROI'), 'sold' => __('Sold / day')] as $col => $label)
                            @continue($col === 'sold' && ! $volume)
                            <th scope="col" @class(['num' => $col !== 'name']) aria-sort="{{ $sort === $col ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                <button type="button" wire:click="sortBy('{{ $col }}')">{{ $label }}@if ($sort === $col)<span aria-hidden="true">{{ $dir === 'asc' ? ' ▲' : ' ▼' }}</span>@endif</button>
                            </th>
                        @endforeach
                        <th scope="col">{{ __(':n days', ['n' => \App\Services\ScanService::SPARK_DAYS]) }}</th>
                        <th scope="col">{{ __('Signal') }}</th>
                        @if ($watchable)<th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $r)
                        <tr wire:key="s{{ $r['item_id'] }}">
                            <td><x-item-link :id="$r['item_id']" :name="$r['name']" /> <span class="text-xs text-ink-muted">#{{ $r['item_id'] }}</span></td>
                            <td class="num"><x-money :copper="$r['floor']" /></td>
                            <td class="num"><x-money :copper="$r['recent']" /></td>
                            <td class="num"><x-money :copper="$r['typical']" /></td>
                            <td class="num">{{ number_format($r['ratio'], 2) }}</td>
                            <td class="num"><x-money :copper="$r['margin']" pnl /></td>
                            <td class="num"><x-pct :value="$r['roi']" /></td>
                            @if ($volume)<td class="num"><x-num :value="$r['sold']" /></td>@endif
                            <td><x-sparkline :values="$r['spark']" /></td>
                            <td>@if ($r['knife'])<x-chip type="Falling knife" title="{{ __('Cheap versus typical, and still dropping.') }}" tone="red" />@endif</td>
                            @if ($watchable)
                            <td class="text-end text-sm whitespace-nowrap">
                                @if ($r['watched'])
                                    <span class="text-ink-secondary">{{ __('Watching') }}</span>
                                @else
                                    <button type="button" wire:click="add({{ $r['item_id'] }})" class="link">{{ __('Watch') }}</button>
                                @endif
                            </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </div>
</div>
