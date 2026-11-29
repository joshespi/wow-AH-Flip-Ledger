{{-- A Chart.js canvas (x-ref "canvas", for the enclosing Alpine chart component) in a sized box named for screen readers. Size and margin come from the class. --}}
@props(['label'])

<div {{ $attributes }} role="img" aria-label="{{ $label }}">
    <canvas x-ref="canvas"></canvas>
</div>
