{{-- A signed ratio as a percentage, green above zero and red below (0.042 -> +4.2%). --}}
@props(['value' => null])

@if ($value === null)
    <span class="text-ink-muted">—</span>
@else
    <span {{ $attributes->class(['tabular-nums', $value >= 0 ? 'text-success' : 'text-loss']) }}>{{ ($value >= 0 ? '+' : '−').number_format(abs($value) * 100, 1) }}%</span>
@endif
