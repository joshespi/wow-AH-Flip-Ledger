<div class="space-y-6">
    <x-section :title="__('Buy calculator')" width="max-w-none"
               :description="__('Enter what you would pay per item to see what to list it at. Prices include the :cut% AH cut.', ['cut' => \App\Support\Money::AH_CUT * 100])">
        <div class="mt-4 flex flex-wrap items-end gap-4">
            <x-field class="w-44" id="c-cost" :label="__('Cost per item')" inputmode="text" autofocus wire:model.live.debounce.250ms="cost" placeholder="5g25s55c" />
            <x-field class="w-36" id="c-qty" :label="__('Quantity (optional)')" inputmode="numeric" wire:model.live.debounce.250ms="quantity" />
        </div>
        @if ($error)
            <p class="mt-2 text-sm text-loss">{{ $error }}</p>
        @endif
        @if ($outlay !== null)
            <p class="mt-3 text-sm text-ink-secondary">{{ __('Total outlay') }}: <x-money :copper="$outlay" /></p>
        @endif
    </x-section>

    @if ($rows !== [])
        <div class="card p-4 sm:p-6">
            <x-table :label="__('Calculator results')" :caption="__('Listing price needed for each margin.')">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Margin') }}</th>
                        <th scope="col" class="num">{{ __('List at') }}</th>
                        <th scope="col" class="num">{{ __('Profit / item') }}</th>
                        @if ($outlay !== null)
                            <th scope="col" class="num">{{ __('Profit total') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $r)
                        <tr wire:key="m{{ $r['margin'] }}" @class(['font-semibold' => $r['target']])>
                            <td>
                                @if ($r['margin'] == 0)
                                    {{ __('Break-even') }}
                                @else
                                    {{ rtrim(rtrim(number_format($r['margin'], 2), '0'), '.') }}%
                                @endif
                                @if ($r['target'])<x-chip type="Your target" tone="indigo" />@endif
                            </td>
                            <td class="num"><x-money :copper="$r['sell']" /></td>
                            <td class="num"><x-money :copper="$r['profit']" pnl /></td>
                            @if ($outlay !== null)
                                <td class="num"><x-money :copper="$r['stack']" pnl /></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </div>
    @endif
</div>
