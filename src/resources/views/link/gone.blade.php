<x-guest-layout :title="__('Connect a PC')">
    <h1 class="text-lg font-medium text-ink">{{ __('This code no longer works') }}</h1>
    <p class="mt-3 text-sm text-ink-secondary">{{ __('It was already used or is older than :n minutes. Go back to the app and click Connect again.', ['n' => intdiv(\App\Services\DeviceLinkService::TTL, 60)]) }}</p>
    <x-secondary-button :href="route('settings.edit')" class="mt-4">{{ __('Open Settings') }}</x-secondary-button>
</x-guest-layout>
