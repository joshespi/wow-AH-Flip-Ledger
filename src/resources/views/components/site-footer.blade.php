@props(['privacy' => false])
<p {{ $attributes->class(['flex flex-wrap items-center gap-x-4 gap-y-1 note']) }}>
    <span class="font-mono">{{ __('Version :version', ['version' => config('app.version')]) }}</span>
    @if ($privacy)
        <a class="underline" href="{{ route('privacy') }}">{{ __('Privacy') }}</a>
    @endif
    @if (\App\Support\TipJar::enabled())
        <a class="underline" href="{{ route('donate') }}">{{ __('Tip jar') }}</a>
    @endif
    @if ($discordUrl = config('ledger.discord_url'))
        <a class="underline" href="{{ $discordUrl }}" rel="noopener noreferrer" target="_blank">{{ __('Discord') }}</a>
    @endif
    <a class="underline" href="{{ config('ledger.issues_url') }}" rel="noopener noreferrer" target="_blank">{{ __('Report an issue') }}</a>
</p>
