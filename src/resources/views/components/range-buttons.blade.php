{{--
    Chart range buttons with a figure each. Markup only: it must sit inside a rangeChart Alpine
    scope (select(), range). $ranges: key => {label, value: copper|null (the P/L-coloured figure),
    lines: list of [label, copper|null] notes under the figure}.
--}}
@props(['ranges', 'label' => null])

<div class="range-grid mt-4" role="group" aria-label="{{ $label ?? __('Chart range') }}">
    @foreach ($ranges as $key => $range)
        <button type="button" @click="select('{{ $key }}')" :aria-pressed="range === '{{ $key }}'" class="seg seg-stack">
            <span class="eyebrow block">{{ $range['label'] }}</span>
            <span class="mt-1 block font-mono text-base font-semibold"><x-money :copper="$range['value']" pnl wrap /></span>
            @foreach ($range['lines'] as [$note, $copper])
                <span @class(['block note', 'mt-0.5' => $loop->first])>{{ $note }} <x-money :copper="$copper" pnl wrap /></span>
            @endforeach
        </button>
    @endforeach
</div>
