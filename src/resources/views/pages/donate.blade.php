<x-public-layout :title="__('Tip jar')">
    <article class="legal">
        <h1 class="page-title">{{ __('Tip jar') }}</h1>

        <p>{{ config('app.name') }} is free, with no ads and no paid tier. It is run by one person, who pays for the server out of pocket. If the ledger has made you some gold and you'd like to say thanks, a tip helps keep it running.</p>

        @if ($venmo = config('ledger.venmo'))
            @php($venmoUrl = 'https://venmo.com/u/'.rawurlencode($venmo))
            <h2>{{ __('Venmo') }}</h2>
            <p>Scan the code with the Venmo app, or open <a class="underline" href="{{ $venmoUrl }}" rel="noopener noreferrer" target="_blank">{{ '@'.$venmo }}</a>. Any amount is welcome.</p>

            {{-- Fixed white behind the QR code in both themes, so scanners read it. --}}
            <a href="{{ $venmoUrl }}" rel="noopener noreferrer" target="_blank" class="inline-block rounded-lg bg-white p-4 shadow">
                <img src="{{ asset('venmo-qr.png') }}" alt="{{ __('Venmo QR code for @:handle', ['handle' => $venmo]) }}" width="220" height="252" class="h-auto w-56">
            </a>
        @endif

        @if ($sponsors = config('ledger.github_sponsors'))
            <h2>{{ __('GitHub Sponsors') }}</h2>
            <p>One-off or monthly, through <a class="underline" href="https://github.com/sponsors/{{ rawurlencode($sponsors) }}" rel="noopener noreferrer" target="_blank">github.com/sponsors/{{ $sponsors }}</a>.</p>
        @endif

        @if ($bitcoinAddress = config('ledger.bitcoin_address'))
            <h2>{{ __('Bitcoin') }}</h2>
            <p>Open your Bitcoin wallet or copy this address.</p>
            <p><a class="break-all font-mono underline" href="bitcoin:{{ rawurlencode($bitcoinAddress) }}">{{ $bitcoinAddress }}</a></p>
        @endif

        <p>Tips are optional gifts. Payments happen outside WoW Flip Ledger.</p>
    </article>
</x-public-layout>
