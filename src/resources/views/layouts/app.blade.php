<x-shell :title="$title" body-class="ledger-body font-sans antialiased">
    <a href="#main-content" class="btn-primary sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-[60]">{{ __('Skip to content') }}</a>
    <div class="min-h-screen">
        @include('layouts.navigation')

        <div class="flex min-h-screen flex-col lg:ps-64" @auth @if ($game !== null || ! auth()->user()->viewsAll()) data-game="{{ $game ?? auth()->user()->activeGame() }}" @endif @endauth>
            @if (auth()->user()?->isBeingImpersonated())
                <x-session-banner tone="red" :action="route('impersonate.stop')" :button="__('Stop viewing as this user')">
                    {{ __('Viewing as :name (:email), read-only. This is logged.', ['name' => auth()->user()->name, 'email' => auth()->user()->email]) }}
                    @if (session('read_only_blocked'))<strong class="ms-2">{{ __('Changes are not allowed in this view.') }}</strong>@endif
                </x-session-banner>
            @elseif (auth()->user()?->is_demo)
                <x-session-banner :action="route('logout')" :button="__('Leave the demo')">
                    @if (session('read_only_blocked'))
                        <strong>{{ __('The demo is read-only.') }}</strong>
                    @else
                        {{ __('You are viewing the demo: sample data, read-only.') }}
                    @endif
                </x-session-banner>
            @endif

            @auth
                <livewire:freshness-strip :game="$game" />
                <x-game-banner :games="$games" :game="$game" />
            @endauth

            {{-- Page heading: the header slot, else the title (or a `heading` slot) with an optional `actions` slot --}}
            @if (isset($header) || filled($title))
                <header class="mx-auto w-full max-w-[100rem] px-4 pt-6 sm:px-6 sm:pt-8 lg:px-8">
                    @isset($header)
                        {{ $header }}
                    @else
                        <div class="card-head page-heading">
                            <h1 class="page-title">{{ $heading ?? $title }}</h1>
                            {{ $actions ?? '' }}
                        </div>
                    @endisset
                </header>
            @endif

            {{-- Page Content: every page sits in the same container --}}
            <main id="main-content" tabindex="-1" class="min-w-0 grow scroll-mt-16 py-5 sm:py-6">
                <div class="mx-auto max-w-[100rem] space-y-5 px-4 sm:space-y-6 sm:px-6 lg:px-8">
                    {{ $slot }}
                </div>
            </main>

            <footer class="mx-auto w-full max-w-[100rem] px-4 pb-6 sm:px-6 lg:px-8">
                <x-site-footer privacy />
            </footer>
        </div>
    </div>
</x-shell>
