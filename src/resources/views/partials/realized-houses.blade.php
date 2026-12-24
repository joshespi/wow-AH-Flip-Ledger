{{-- Realized P/L per auction house (RealizedHousesService::split()). --}}
<div class="card p-4 sm:p-6">
    <h3 class="card-title">{{ __('Realized by auction house') }}</h3>
    <x-table class="mt-3" :label="__('Realized by auction house')" :caption="__('All-time realized profit and loss for each auction house')">
        <thead>
            <tr>
                <th scope="col">{{ __('Auction house') }}</th>
                <th scope="col" class="num">{{ __('Sales') }}</th>
                <th scope="col" class="num">{{ __('Realized P/L') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($houses as $h)
                <tr>
                    <td>{{ $h['house'] === \App\Support\AuctionHouse::UNKNOWN ? __('Unknown or not an auction') : \App\Support\AuctionHouse::label($h['house']) }}</td>
                    <td class="num">{{ number_format($h['sales']) }}</td>
                    <td class="num"><x-money :copper="$h['pnl']" pnl /></td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
    <p class="mt-3 note">{{ __('All time, lost deposits included. Counts sales that booked profit or loss.') }}@if (end($houses)['house'] === \App\Support\AuctionHouse::UNKNOWN) {{ __('The last row holds auctions with no recorded house, plus write-offs, vendor sales and recipes.') }}@endif</p>
</div>
