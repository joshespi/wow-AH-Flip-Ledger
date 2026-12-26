{{-- How old the data is: the game only writes its files on /reload or logout, so a stale warning
     is the reminder to do that and send it. --}}
@php($f = $freshness)

<div class="border-b border-line bg-surface text-xs text-ink-secondary">
    <div class="mx-auto flex max-w-[100rem] flex-wrap items-center gap-x-6 gap-y-1 px-4 py-2.5 sm:px-6 lg:px-8">
        <span>
            <span class="font-medium text-ink-label">{{ __('Game saved') }}</span>
            @if ($f->tsmSavedAt === null)
                <span>{{ __('never') }}</span>
                <a href="{{ route('uploads.index') }}" class="underline">{{ __('Upload your data') }}</a>
            @else
                <span class="tabular-nums">{{ $when($f->tsmSavedAt) }}</span>
                <span>({{ $f->ago($f->tsmSavedAt) }})</span>
                @if ($f->tsmStale())
                    <x-chip :type="__('Stale: /reload in game, then upload')" tone="amber" class="ms-1 !text-[11px]" title="{{ __('The game writes this file only on /reload or logout. Do that in game, then upload again.') }}" />
                @endif
            @endif
        </span>

        <span>
            <span class="font-medium text-ink-label">{{ __('Prices') }}</span>
            @if ($f->marketLabel() !== null)
                <span>{{ $f->marketLabel() }}</span>
            @endif
            @if ($f->pricesAt === null)
                <span>{{ $f->scans ? __('none scanned yet: open the auction house in game') : __('not fetched yet') }}</span>
            @else
                <span class="tabular-nums">{{ $when($f->pricesAt) }}</span>
                <span>({{ $f->ago($f->pricesAt) }})</span>
            @endif
            @if ($f->pricesStale())
                <x-chip :type="$f->lastFetchFailed ? __('Price fetch failing') : __('Prices stale')" tone="amber" class="ms-1 !text-[11px]" title="{{ __('Blizzard updates auction house prices about once an hour. Until Blizzard publishes a new snapshot, the numbers shown are the last good ones.') }}" />
            @endif
        </span>

        <a href="{{ route('uploads.index') }}" class="ms-auto underline hover:text-ink">{{ __('Upload') }}</a>
    </div>
</div>
