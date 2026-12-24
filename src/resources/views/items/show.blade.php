<x-app-layout :title="$d['name']" :game="$pinned">
    <x-slot name="heading">{{ $d['name'] }} <span class="text-sm font-normal text-ink-muted">#{{ $d['id'] }}</span>@if (auth()->user()->playsSeveral()) <x-game-badge :game="$game" class="align-middle" />@endif</x-slot>
    <x-slot name="actions"><a href="{{ route('positions.index') }}" class="link text-sm">{{ __('All positions') }}</a></x-slot>

    @php($m = $d['market'])
    @php($p = $d['position'])

    <div class="card p-4 sm:p-6">
        <dl class="grid grid-cols-1 xs:grid-cols-2 gap-4 sm:grid-cols-4 lg:grid-cols-8 text-sm">
            <div><dt class="dl-label">{{ __('Held') }}</dt><dd class="font-medium">{{ number_format($p['held']) }}</dd></div>
            <div><dt class="dl-label">{{ __('Avg cost') }}</dt><dd><x-money :copper="$p['avg'] === null ? null : (int) round($p['avg'])" /></dd></div>
            <div><dt class="dl-label">{{ __('Realized') }}</dt><dd><x-money :copper="$p['realized']" pnl /></dd></div>
            <div><dt class="dl-label">{{ __('Floor') }}</dt><dd><x-money :copper="$m['floor'] ?? null" /></dd></div>
            @if ($m && $m['ready'])
                <div><dt class="dl-label">{{ __('Recent') }}</dt><dd><x-money :copper="$m['recent']" /></dd></div>
                <div><dt class="dl-label">{{ __('Typical') }}</dt><dd><x-money :copper="$m['typical']" /></dd></div>
                <div><dt class="dl-label">{{ __('60d avg') }}</dt><dd><x-money :copper="$m['hist60']" /></dd></div>
                <div><dt class="dl-label">{{ __('Sold / day') }}</dt><dd><x-num :value="$m['sold']" /></dd></div>
            @elseif ($m)
                <div class="col-span-2 sm:col-span-4"><dt class="dl-label">{{ __('Estimates') }}</dt><dd><x-collecting :days="$m['days']" /></dd></div>
            @else
                <div class="col-span-2 sm:col-span-4"><dt class="dl-label">{{ __('Market') }}</dt><dd class="text-ink-secondary">{{ __('No price yet.') }}</dd></div>
            @endif
        </dl>
        @if ($d['sale_range'])
            @php($r = $d['sale_range'])
            <dl class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3 text-sm" aria-label="{{ __('Sale prices per unit, after the AH cut') }}">
                <div><dt class="dl-label">{{ __('Highest sale') }}</dt><dd><x-money :copper="$r['high']" /></dd></div>
                <div><dt class="dl-label">{{ __('Lowest sale') }}</dt><dd><x-money :copper="$r['low']" /></dd></div>
                <div><dt class="dl-label">{{ __('Avg sale') }}</dt><dd><x-money :copper="$r['avg']" /></dd></div>
            </dl>
            <p class="note mt-2">{{ __('Sale prices are per unit, after the AH cut.') }}</p>
        @endif
        @if ($d['expired_after_sale']['count'] > 0)
            <p class="mt-3 text-sm">{{ $d['expired_after_sale']['sold'] ? __('Expired since last sale') : __('Expired, never sold') }}: <span class="num font-medium">{{ number_format($d['expired_after_sale']['count']) }}</span></p>
        @endif
        @if ($p['own_qty'] > 0)
            <p class="mt-3 note">{{ __(':n sold units were not covered by your tracked buys (own stock) and are left out of realized profit.', ['n' => number_format($p['own_qty'])]) }}</p>
        @endif
    </div>

    @includeWhen(collect($d['markets'])->contains(fn ($row) => $row['market']->known()), 'items.markets', ['markets' => $d['markets']])

    <div class="card p-4 sm:p-6">
        <h3 class="card-title">{{ __('Price history') }}</h3>
        @if ($d['daily'] === [] && $d['markets'] === [] && $d['buys'] === [] && $d['sales'] === [])
            <p class="empty">{{ __('Nothing to chart yet.') }}</p>
        @else
            {{-- Colour is inherited by the script for axis text, so it follows the theme. --}}
            <div x-data="itemChart(@js($chart))" class="text-ink-label">
                <div class="mt-3 flex gap-1" role="group" aria-label="{{ __('Chart range') }}">
                    <template x-for="r in ranges" :key="r">
                        <button type="button" @click="setRange(r)" :aria-pressed="range === r"
                                class="seg py-1 text-xs" x-text="r + 'd'"></button>
                    </template>
                    <span x-show="endLabel" x-cloak class="note self-center ms-2">{{ __('ending') }} <span x-text="endLabel"></span></span>
                </div>
                <x-chart class="mt-3 h-80 sm:h-[28rem]" :label="__('Chart of daily floor prices with your buys and sales')" />
            </div>
            <p class="mt-2 note">{{ __('Dot and triangle size follow quantity; hover for details. Sales are plotted after the AH cut. Click a legend entry to hide a line.') }}@if (count($chart['markets']) > 0) {{ __('The other auction houses are the dashed lines with markers.') }}@endif</p>
        @endif
    </div>

    <div class="card p-4 sm:p-6">
        <h3 class="card-title">{{ __('Timeline') }}</h3>
        @if ($d['timeline'] === [])
            <p class="empty">{{ __('You have no buys, sales or listings for this item.') }}</p>
        @else
            <x-table class="mt-3" :label="__('Timeline')" :caption="__('Your buys, sales, expired and cancelled auctions, newest first.')">
                <thead>
                    <tr>
                        <th scope="col">{{ __('When') }}</th>
                        <th scope="col">{{ __('Event') }}</th>
                        <th scope="col" class="num">{{ __('Qty') }}</th>
                        <th scope="col" class="num">{{ __('Per unit') }}</th>
                        <th scope="col" class="num">{{ __('Profit') }}</th>
                        <th scope="col" class="num">{{ __('Held after') }}</th>
                        <th scope="col" class="num">{{ __('Avg after') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($d['timeline'] as $e)
                        <tr>
                            <td><x-time :at="$e['ts']" /></td>
                            <td>
                                {{ match ($e['kind']) { 'buy' => __('Bought'), 'sale' => __('Sold'), 'expired' => __('Expired'), 'cancelled' => __('Cancelled'), 'deposit' => __('Deposit lost'), 'recipe' => __('Recipe bought'), default => \App\Models\Trade::correctionLabel($e['kind']) } }}
                                <x-house-chip :house="$e['house']" />
                                @if (! $e['tracked'])<span class="text-xs text-ink-muted" title="{{ __('Profit tracking starts with your first recorded buy or craft for this item.') }}">({{ __('untracked') }})</span>@endif
                            </td>
                            <td class="num">{{ $e['kind'] === 'recipe' ? '' : number_format($e['qty']) }}</td>
                            <td class="num"><x-money :copper="$e['unit']" /></td>
                            <td class="num"><x-money :copper="$e['pnl']" pnl /></td>
                            <td class="num">{{ isset($e['held']) ? number_format($e['held']) : '' }}</td>
                            <td class="num">@if (isset($e['held']))<x-money :copper="$e['avg'] === null ? null : (int) round($e['avg'])" />@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <p class="mt-3 note">{{ __('Lost deposits are counted from addon 0.3.0 on, matched to the post they came from. TradeSkillMaster does not record them.') }}</p>
            @if ($d['timeline_total'] > count($d['timeline']))
                <p class="mt-3 note">{{ __('Showing the newest :n of :total events.', ['n' => count($d['timeline']), 'total' => number_format($d['timeline_total'])]) }}</p>
            @endif
        @endif
    </div>

    <livewire:correct-holdings :item-id="$d['id']" :ledger-held="$p['held']" :page-game="$pinned" />
</x-app-layout>
