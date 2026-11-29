{{--
    A .data-table in its scroll region (keyboard-focusable, named for screen readers), with a screen-reader caption. `sticky`
    keeps the header row and first column in view (give the region a max-h-*). Other attributes
    (class, x-data, @click) go on the region. The slot is the table's thead and tbody.
--}}
@props(['label', 'caption', 'sticky' => false])

<div {{ $attributes->class('table-scroll') }} tabindex="0" role="region" aria-label="{{ $label }}">
    <table @class(['data-table', 'data-table-sticky' => $sticky])>
        <caption class="sr-only">{{ $caption }}</caption>
        {{ $slot }}
    </table>
</div>
