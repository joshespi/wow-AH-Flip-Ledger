<x-guest-layout :title="__('Connect a PC')">
    <h1 class="text-lg font-medium text-ink">{{ __('Connect :pc to your ledger?', ['pc' => $pc]) }}</h1>
    <p class="mt-3 text-sm text-ink-secondary">{{ __('Signed in as :email.', ['email' => auth()->user()->email]) }}</p>
    <p class="mt-3 text-sm text-ink-secondary">{{ __('Code') }} <span class="num font-semibold text-ink">{{ $code }}</span></p>
    <p class="mt-3 text-sm text-warning">{{ __('Continue only if you just clicked Connect in the WoW Flip Ledger app on this PC and it shows the same code. If someone sent you this link, choose Cancel.') }}</p>
    <p class="mt-3 text-sm text-ink-secondary">{{ __('The PC will be able to upload your game data to this account, and to read your positions, prices and profit to show them in the game. You can disconnect it in Settings.') }}</p>
    <x-input-error class="mt-3" :messages="$errors->get('link')" />

    <div class="mt-6 flex gap-3">
        <form method="post" action="{{ route('link.approve', $code) }}">
            @csrf
            <x-primary-button>{{ __('Connect') }}</x-primary-button>
        </form>
        <form method="post" action="{{ route('link.cancel', $code) }}">
            @csrf
            @method('delete')
            <x-secondary-button type="submit">{{ __('Cancel') }}</x-secondary-button>
        </form>
    </div>
</x-guest-layout>
