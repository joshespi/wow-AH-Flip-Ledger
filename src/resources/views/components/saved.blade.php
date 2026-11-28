{{-- "Saved." that fades out after a moment; shown only when $when is true. --}}
@props(['when'])

@if ($when)
    <p x-data="{ show: true }" x-show="show" x-transition x-init="setTimeout(() => show = false, 2000)"
       {{ $attributes->class('text-sm text-ink-secondary') }}>{{ __('Saved.') }}</p>
@endif
