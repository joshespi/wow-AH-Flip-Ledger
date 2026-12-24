{{-- One item's prices in each market the user scanned (ItemDetailService `markets`), home first. --}}
<div class="card p-4 sm:p-6">
    <h3 class="card-title">{{ __('By auction house') }}</h3>
    <x-table class="mt-3" :label="__('By auction house')" :caption="__('This item\'s prices in each auction house you scanned, your home market first')">
        <thead>
            <tr>
                <th scope="col">{{ __('Market') }}</th>
                <th scope="col" class="num">{{ __('Floor') }}</th>
                <th scope="col" class="num">{{ __('Recent') }}</th>
                <th scope="col" class="num">{{ __('Typical') }}</th>
                <th scope="col" class="num">{{ __('60d avg') }}</th>
                <th scope="col">{{ __('Last scan') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($markets as $row)
                @php($s = $row['stats'])
                <tr>
                    <td><x-market-name :market="$row['market']" /> @if ($row['home'])<x-chip :type="__('Home')" tone="gray" />@endif</td>
                    <td class="num"><x-money :copper="$s['floor'] ?? null" /></td>
                    @if ($s !== null && ! $s['ready'])
                        <td colspan="3" class="num"><x-collecting :days="$s['days']" /></td>
                    @else
                        <td class="num"><x-money :copper="$s['recent'] ?? null" /></td>
                        <td class="num"><x-money :copper="$s['typical'] ?? null" /></td>
                        <td class="num"><x-money :copper="$s['hist60'] ?? null" /></td>
                    @endif
                    {{-- Without stats only the day of the last scan is known. --}}
                    <td>@if ($s !== null)<x-time :at="$s['taken_at']" />@else<x-time :at="end($row['daily'])['ts']" format="Y-m-d" />@endif</td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
    <p class="mt-3 note">{{ __('Prices come from your own scans. A dash means no recent scan in that auction house saw the item.') }}</p>
</div>
