{{-- The <option>s of a home market select: automatic (''), then `markets` (MarketHome::options()).
     `selected` is a key; leave it out where wire:model sets it. --}}
@props(['markets', 'selected' => null])

<option value="">{{ __('Automatic (the one scanned last)') }}</option>
@foreach ($markets as $market)
    <option value="{{ $market->key() }}" @selected($selected === $market->key())><x-market-name :market="$market" /></option>
@endforeach
