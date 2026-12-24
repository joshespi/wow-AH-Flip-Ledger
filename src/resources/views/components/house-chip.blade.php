{{-- The auction house a row belongs to; nothing at all when it is unknown (Retail, TSM and older rows). --}}
@props(['house' => null])

@if (\App\Support\AuctionHouse::valid($house))
    <x-chip :type="\App\Support\AuctionHouse::label($house)" tone="gray" {{ $attributes }} />
@endif
