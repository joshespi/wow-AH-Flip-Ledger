{{-- Gold over time: $gold is GoldService::chart(). --}}
@php($latest = $gold['latest'])
<div class="card p-4 sm:p-6">
    <h3 class="card-title">{{ __('Gold over time') }}</h3>
    @if ($latest === null)
        <p class="empty">{{ __('Upload a file from addon 1.2.0 or later to start tracking your gold. Each character counts from the first time you log into it with that version.') }}</p>
    @else
        <dl class="mt-3 flex flex-wrap gap-x-8 gap-y-2">
            <div>
                <dt class="dl-label">{{ __('Gold') }}</dt>
                <dd class="font-mono text-lg font-semibold text-ink"><x-money :copper="$latest['copper']" /></dd>
                <dd class="note">{{ __('As of') }} <x-time :at="$latest['at']" /></dd>
            </div>
            <div>
                <dt class="dl-label">{{ __('Net worth') }}</dt>
                <dd class="font-mono text-lg font-semibold text-ink"><x-money :copper="$latest['net_worth']" /></dd>
                <dd class="note">{{ __('Gold plus stock at floor (at cost where unpriced)') }}</dd>
            </div>
        </dl>
        <div x-data="goldChart(@js($gold['chart']))">
            <x-range-buttons :ranges="$gold['buttons']" :label="__('Gold chart range')" />
            <x-chart class="mt-4 h-64 sm:h-72" :label="__('Chart of your total gold per day over the selected range')" />
        </div>
        <p class="mt-2 note">{{ __('Your characters\' gold plus the warband bank, as the addon last saw each one, one total per day (UTC). With several WoW accounts, a day shows the sample recorded latest, whichever account it came from. The buttons show the change over each range.') }}</p>
    @endif
</div>
