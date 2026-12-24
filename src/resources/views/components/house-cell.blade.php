{{-- A House column's cell: the chip, or "Unknown" in words. --}}
@props(['house'])

<td>
    @if ($house === \App\Support\AuctionHouse::UNKNOWN)
        <span class="text-ink-muted">{{ \App\Support\AuctionHouse::label($house) }}</span>
    @else
        <x-house-chip :house="$house" />
    @endif
</td>
