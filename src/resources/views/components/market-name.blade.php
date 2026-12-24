{{-- An auction house by name; the unknown one says what it is. --}}
@props(['market'])
{{ $market->known() ? $market->label() : __('Unknown (older scans)') }}
