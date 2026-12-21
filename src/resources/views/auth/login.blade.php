<x-guest-layout :title="__('Log in')">
    {{-- Session Status --}}
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}">
        @csrf

        {{-- Email Address --}}
        <x-field id="email" :label="__('Email')" type="email" name="email" :value="old('email')" :error="$errors->get('email')" required autofocus autocomplete="username" />

        {{-- Password --}}
        <x-field class="mt-4" id="password" :label="__('Password')" type="password" name="password" :error="$errors->get('password')" required autocomplete="current-password" />

        {{-- Remember Me --}}
        <div class="block mt-4">
            <label for="remember_me" class="inline-flex items-center">
                <input id="remember_me" type="checkbox" class="rounded border-line-control text-indigo-600 shadow-sm focus:ring-indigo-500" name="remember">
                <span class="ms-2 text-sm text-ink-secondary">{{ __('Remember me') }}</span>
            </label>
        </div>

        <div class="flex items-center justify-end mt-4">
            @if (Route::has('password.request'))
                <a class="link text-sm" href="{{ route('password.request') }}">
                    {{ __('Forgot your password?') }}
                </a>
            @endif

            <x-primary-button class="ms-3">
                {{ __('Log in') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
