<x-app-layout :title="__('Dashboard')" games="any">
    @php
        $s = $portfolio->summary;
        $open = $portfolio->open();
    @endphp

    @if ($portfolio->isEmpty())
        <div class="card p-6 sm:p-8">
            <h3 class="card-title">{{ __('Your ledger is empty') }}</h3>
            <p class="mt-2 max-w-2xl text-sm text-ink-secondary">
                {{ __('To track profit and loss, add your buys and upload your sales from the WoW Ledger addon or TradeSkillMaster. You can also accept recorded buys in Reconcile.') }}
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <x-primary-button :href="route('trades.import.create')">{{ __('Import your trades') }}</x-primary-button>
                <x-secondary-button :href="route('uploads.index')">{{ __('Upload saved data') }}</x-secondary-button>
                <x-secondary-button :href="route('setup.show')">{{ __('View setup steps') }}</x-secondary-button>
            </div>
        </div>
    @else
        <div @class(['metric-grid sm:grid-cols-3', 'xl:grid-cols-5' => $s['deposits_lost'] <= 0, '2xl:grid-cols-6' => $s['deposits_lost'] > 0])>
            <x-stat-tile :label="__('Realized P/L')" :hint="__('Net of the :cut% AH cut', ['cut' => \App\Support\Money::AH_CUT * 100])" featured>
                <x-money :copper="$s['realized']" pnl wrap />
            </x-stat-tile>
            <x-stat-tile :label="__('Unrealized P/L')" :hint="__('At the current floor')">
                <x-money :copper="$s['unrealized']" pnl wrap />
            </x-stat-tile>
            <x-stat-tile :label="__('Stock at cost')">
                <x-money :copper="$s['stock_cost']" wrap />
            </x-stat-tile>
            <x-stat-tile :label="__('Stock at floor')"
                         :hint="$s['unpriced_items'] > 0 ? trans_choice(':n item has no price yet|:n items have no price yet', $s['unpriced_items'], ['n' => $s['unpriced_items']]) : __('Net of the AH cut')">
                <x-money :copper="$s['stock_at_floor']" wrap />
            </x-stat-tile>
            <x-stat-tile :label="__('Own-stock sales')" :hint="__('Not counted in flip P/L')">
                <x-money :copper="$s['own_stock_sales']" wrap />
            </x-stat-tile>
            @if ($s['deposits_lost'] > 0)
                <x-stat-tile :label="__('Deposits lost')" :hint="__('Expired or cancelled; already in realized P/L')">
                    <x-money :copper="-$s['deposits_lost']" pnl wrap />
                </x-stat-tile>
            @endif
        </div>

        @if ($portfolio->concentration)
            <div class="rounded-md border border-warning-border bg-warning-surface px-4 py-3 text-sm text-warning">
                <span class="font-medium">{{ __('Concentrated:') }}</span>
                {{ __(':name is :pct% of your stock at cost.', ['name' => $portfolio->concentration['name'], 'pct' => number_format($portfolio->concentration['pct'], 0)]) }}
            </div>
        @endif

        <div class="card p-4 sm:p-6 text-ink-label"
             x-data="realizedChart(@js(['ranges' => $ranges, 'labels' => ['bucket' => __('Realized P/L'), 'total' => __('Running total')]]))">
            <h3 class="card-title">{{ __('Realized over time') }}</h3>
            <div class="range-grid mt-4" role="group" aria-label="{{ __('Chart range') }}">
                @foreach (\App\Services\RealizedRangesService::labels() as $key => [$name, $prevName])
                    <button type="button" @click="select('{{ $key }}')" :aria-pressed="range === '{{ $key }}'"
                            class="seg seg-stack">
                        <span class="eyebrow block">{{ $name }}</span>
                        <span class="mt-1 block font-mono text-base font-semibold"><x-money :copper="$ranges[$key]['pnl']" pnl wrap /></span>
                        @if ($ranges[$key]['prev'] !== null)
                            <span class="mt-0.5 block note">{{ $prevName }}: <x-money :copper="$ranges[$key]['prev']" pnl wrap /></span>
                        @endif
                    </button>
                @endforeach
            </div>
            @if ((int) $ranges['all']['pnl'] === 0)
                <p class="empty">{{ __('No realized profit yet. The chart fills in as your sales are matched against your buys.') }}</p>
            @endif
            <div class="mt-4 h-72 sm:h-80" role="img" aria-label="{{ __('Chart of realized profit and loss over the selected range') }}">
                <canvas x-ref="canvas"></canvas>
            </div>
            <p class="mt-2 note">{{ __('Profit is booked when a sale is recorded, net of the AH cut, in your timezone. Weeks start on Monday.') }}</p>
        </div>

        <div class="card p-4 sm:p-6">
            <div class="card-head">
                <h3 class="card-title">{{ __('Positions') }}</h3>
                <a href="{{ route('positions.index') }}" class="link text-sm">{{ __('All positions') }}</a>
            </div>

            @if ($open === [])
                <p class="empty">{{ __('Nothing held right now.') }}</p>
            @else
                @php
                    $posCols = [
                        [__('Item'), 'text', null], [__('Held'), 'num', null], [__('Avg cost'), 'num', null],
                        [__('Break-even'), 'num', null], [__('Floor'), 'num', null],
                        [__('Value'), 'num', __('Held x floor, after the AH cut.')],
                        [__('vs break-even'), 'num', null], [__('Status'), 'text', null],
                    ];
                @endphp
                <x-table-scroll class="mt-3" :label="__('Positions')" x-data="sortableTable">
                    <table class="data-table">
                        <caption class="sr-only">{{ __('Largest open positions. Use the column buttons to sort.') }}</caption>
                        <thead>
                            <tr>
                                <x-sort-headers :cols="$posCols" />
                            </tr>
                        </thead>
                        <tbody x-ref="body">
                            @foreach (array_slice($open, 0, $rows) as $p)
                                <tr>
                                    <td data-v="{{ $p->name }}"><x-item-link :id="$p->itemId" :name="$p->name" /></td>
                                    <td data-v="{{ $p->held }}" class="num">{{ number_format($p->held) }}</td>
                                    <td data-v="{{ $p->avgCost }}" class="num"><x-money :copper="$p->avgCost" /></td>
                                    <td data-v="{{ $p->breakEven }}" class="num"><x-money :copper="$p->breakEven" /></td>
                                    <td data-v="{{ $p->floor }}" class="num"><x-money :copper="$p->floor" /></td>
                                    <td data-v="{{ $p->valueAtFloor }}" class="num"><x-money :copper="$p->valueAtFloor" /></td>
                                    <td data-v="{{ $p->floorVsBreakEven }}" class="num"><x-pct :value="$p->floorVsBreakEven" /></td>
                                    <td data-v="{{ $p->status }}"><x-position-status :position="$p" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-table-scroll>
                @if (count($open) > $rows)
                    <p class="mt-3 note">{{ __('Showing the :n largest of :total.', ['n' => $rows, 'total' => count($open)]) }}</p>
                @endif
            @endif
        </div>

        <div class="card p-4 sm:p-6">
            <h3 class="card-title">{{ __('Recent activity') }}</h3>

            @if ($portfolio->recent === [])
                <p class="empty">{{ __('No buys or sales yet.') }}</p>
            @else
                <x-table-scroll class="mt-3" :label="__('Recent activity')">
                    <table class="data-table">
                        <caption class="sr-only">{{ __('Your latest buys and sales, newest first') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('When') }}</th>
                                <th scope="col">{{ __('Type') }}</th>
                                <th scope="col">{{ __('Item') }}</th>
                                <th scope="col" class="num">{{ __('Qty') }}</th>
                                <th scope="col" class="num">{{ __('Unit') }}</th>
                                <th scope="col" class="num">{{ __('Total') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($portfolio->recent as $e)
                                <tr>
                                    <td class="text-ink-secondary"><x-time :at="$e['ts']" format="M j H:i" /></td>
                                    <td>
                                        @if ($e['type'] === 'sale')
                                            <span class="text-success">{{ __('Sale') }}</span>
                                        @else
                                            <span class="text-ink-label">{{ __('Buy') }}</span>
                                        @endif
                                    </td>
                                    <td><x-item-link :id="$e['item_id']" :name="$e['name']" /></td>
                                    <td class="num">{{ number_format($e['qty']) }}</td>
                                    <td class="num"><x-money :copper="$e['unit']" /></td>
                                    <td class="num"><x-money :copper="$e['total']" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-table-scroll>
            @endif
        </div>
    @endif
</x-app-layout>
