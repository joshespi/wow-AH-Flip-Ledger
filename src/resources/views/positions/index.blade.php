<x-app-layout :title="__('Positions')">
    <x-slot name="actions">
            @if ($closedCount > 0 || $showClosed)
                <a href="{{ $showClosed ? route('positions.index') : route('positions.index', ['closed' => 1]) }}"
                   class="link text-sm">
                    {{ $showClosed ? __('Hide closed positions') : trans_choice('Show :n closed position|Show :n closed positions', $closedCount, ['n' => $closedCount]) }}
                </a>
            @endif
    </x-slot>

    <x-market-switch :game="$game" />

    @php
        $houses = \App\Support\Game::market($game)->hasHouses();
        $cut = \App\Support\Money::AH_CUT;
        $below = config('ledger.positions.below_ratio');
        $above = config('ledger.positions.above_ratio');
        // [label, sort type, tooltip]; numbers in the tooltips come from the same config the service uses
        $cols = [
            [__('Item'), 'text', null],
            [__('Held'), 'num', null],
            [__('Avg cost'), 'num', __('Weighted average cost of what you still hold.')],
            [__('Break-even'), 'num', __('Average cost / :net: the sell price that covers the :cut% AH cut.', ['net' => 1 - $cut, 'cut' => $cut * 100])],
            [__('Target sell'), 'num', __('Average cost with your :margin% target margin and the AH cut (change it in Settings).', ['margin' => $user->target_margin_pct])],
            [__('Floor'), 'num', $houses ? __('Lowest unit price in your last in-game scan of your home auction house.') : __('Lowest unit price on the auction house: the last Blizzard snapshot.')],
            [__('vs break-even'), 'num', __('Floor relative to break-even.')],
            [__('Recent'), 'num', __('Estimate: median floor over the last 24 hours.')],
            [__('Typical'), 'num', __('Estimate: median of daily median floors over 30 days.')],
            [__('60d avg'), 'num', __('Estimate: mean of daily median floors over 60 days.')],
            [__('Floor / typical'), 'num', __(':below or less is cheap, :above or more is rich.', ['below' => $below, 'above' => $above])],
            [__('Sold / day'), 'num', __('Estimate from hourly supply drops. Cancels and expiries also reduce supply, so treat it as a rough ceiling.')],
            [__('Days to sell'), 'num', __('Held / (sold per day x your market share, :share%).', ['share' => $user->market_share_pct])],
            [__('Value at floor'), 'num', __('Held x floor, after the AH cut.')],
            [__('Unrealized'), 'num', __('Value at floor minus cost.')],
            [__('Realized'), 'num', __('Profit or loss on what has sold, after the AH cut.')],
            [__('Status'), 'text', null],
        ];
    @endphp

    @if ($portfolio->isEmpty())
        <div class="card p-6 sm:p-8">
            <p class="empty">{{ __('No positions yet. Import your trades to start the ledger.') }}</p>
            <x-primary-button :href="route('trades.import.create')" class="mt-4">{{ __('Import your trades') }}</x-primary-button>
        </div>
    @else
        <div class="card p-4 sm:p-6">
            {{-- Scrolls both ways inside the card; the heading row and Item column stay in view. --}}
            <x-table class="max-h-[75vh]" :label="__('Positions')" x-data="sortableTable" :caption="__('Your positions. Use the column buttons to sort.')" sticky>
                <thead>
                    <tr>
                        <x-sort-headers :cols="$cols" />
                        <th scope="col"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody x-ref="body">
                    @foreach ($rows as $p)
                        <tr>
                            <td data-v="{{ $p->name }}" class="text-ink">
                                <x-item-link :id="$p->itemId" :name="$p->name" />
                                @if ($p->unaccounted)
                                    <span class="block text-xs text-warning"
                                          title="{{ __('Your latest TSM file shows fewer of these than the ledger holds. TSM logs a sale when you collect the mail, so collect it, /reload and upload again.') }}">{{ __(':n more than your TSM stock', ['n' => number_format($p->unaccounted)]) }}</span>
                                @endif
                                @if ($p->closed())
                                    <span class="ms-1 text-xs text-ink-muted">{{ __('closed') }}</span>
                                @elseif ($p->floor === null)
                                    <span class="block text-xs italic text-ink-muted">{{ __('no price yet') }}</span>
                                @elseif (! $p->statsReady)
                                    <span class="block"><x-collecting :days="$p->daysOfData" /></span>
                                @endif
                            </td>
                            <td data-v="{{ $p->held }}" class="num">{{ number_format($p->held) }}</td>
                            <td data-v="{{ $p->avgCost }}" class="num"><x-money :copper="$p->avgCost" /></td>
                            <td data-v="{{ $p->breakEven }}" class="num"><x-money :copper="$p->breakEven" /></td>
                            <td data-v="{{ $p->targetSell }}" class="num"><x-money :copper="$p->targetSell" /></td>
                            <td data-v="{{ $p->floor }}" class="num"><x-money :copper="$p->floor" /></td>
                            <td data-v="{{ $p->floorVsBreakEven }}" class="num"><x-pct :value="$p->floorVsBreakEven" /></td>
                            <td data-v="{{ $p->recent }}" class="num"><x-money :copper="$p->recent" /></td>
                            <td data-v="{{ $p->typical }}" class="num"><x-money :copper="$p->typical" /></td>
                            <td data-v="{{ $p->hist60 }}" class="num"><x-money :copper="$p->hist60" /></td>
                            <td data-v="{{ $p->floorVsTypical }}" class="num"><x-num :value="$p->floorVsTypical" :decimals="2" /></td>
                            <td data-v="{{ $p->soldPerDay }}" class="num"><x-num :value="$p->soldPerDay" /></td>
                            <td data-v="{{ $p->daysToSell }}" class="num"><x-num :value="$p->daysToSell" :decimals="1" /></td>
                            <td data-v="{{ $p->valueAtFloor }}" class="num"><x-money :copper="$p->valueAtFloor" /></td>
                            <td data-v="{{ $p->unrealized }}" class="num"><x-money :copper="$p->unrealized" pnl /></td>
                            <td data-v="{{ $p->hasRealized() ? $p->realized : '' }}" class="num"><x-money :copper="$p->hasRealized() ? $p->realized : null" pnl /></td>
                            <td data-v="{{ $p->status }}"><x-position-status :position="$p" /></td>
                            <td class="whitespace-nowrap text-end">
                                @if ($p->held > 0)
                                    <a href="{{ route('items.show', $p->itemId) }}#correct" class="link text-sm"
                                       title="{{ __('Set what you hold, for stock the ledger counts but you no longer have.') }}">{{ __('Correct') }}</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>

            <p class="mt-4 note">
                @if ($houses)
                    {{ __('Cost and profit are exact, and the floor is from your last scan. Recent, typical, 60-day average and what is built on them are our own estimates from your scans of this auction house, and appear once an item has :days days of history there.', ['days' => \App\Support\MarketStats::minDays()]) }}
                @else
                    {{ __('Floor, cost and profit are exact. Recent, typical, 60-day average, sold per day and what is built on them are our own estimates from hourly snapshots of the Blizzard auction house, and appear once an item has :days days of history.', ['days' => \App\Support\MarketStats::minDays()]) }}
                @endif
                {{ __('Click a column heading to sort.') }}
            </p>
        </div>
    @endif
</x-app-layout>
