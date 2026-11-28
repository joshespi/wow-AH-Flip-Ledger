{{-- Copper as colored gold / silver / copper, from the same Money::segments() rules as Money::fmt()
     (the title carries the plain text). `pnl` adds an explicit + / - so profit and loss read
     at a glance without relying on color alone. `wrap` lets a long amount break in a narrow tile. --}}
@props(['copper' => null, 'pnl' => false, 'wrap' => false])

@if ($copper === null)
    <span class="text-ink-muted" title="{{ __('No data yet') }}">—</span>
@else
    @php
        ['sign' => $sign, 'units' => $units] = \App\Support\Money::segments($copper);
        $colors = ['g' => 'text-accent-text', 's' => 'text-gray-500 dark:text-gray-300', 'c' => 'text-orange-700 dark:text-orange-400'];
        $mark = match (true) {
            $sign === '-' => ['−', 'text-loss'],
            $pnl && \App\Support\Money::round($copper) !== 0 => ['+', 'text-success'],
            default => null,
        };
        $digits = implode(' ', array_map(fn (array $u) => '<span class="'.$colors[$u[0]].'">'.e($u[1].$u[0]).'</span>', $units));
    @endphp
    <span {{ $attributes->class(['money font-mono tabular-nums', $wrap ? 'money-wrap' : 'whitespace-nowrap']) }} title="{{ \App\Support\Money::fmt($copper) }}">@if ($mark)<span class="{{ $mark[1] }}">{{ $mark[0] }}</span>@endif{!! $digits !!}</span>
@endif
