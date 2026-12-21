<x-guest-layout :title="__('Sign up')">
    <form method="POST" action="{{ route('register') }}">
        @csrf

        {{-- Browser timezone, so times show in local time from the first visit. --}}
        <input type="hidden" name="timezone" value="{{ old('timezone') }}"
               x-data x-init="$el.value = $el.value || Intl.DateTimeFormat().resolvedOptions().timeZone || ''">

        {{-- Name --}}
        <x-field id="name" :label="__('Name')" name="name" :value="old('name')" :error="$errors->get('name')" required autofocus autocomplete="name" />

        {{-- Email Address --}}
        <x-field class="mt-4" id="email" :label="__('Email')" type="email" name="email" :value="old('email')" :error="$errors->get('email')" required autocomplete="username" />

        {{-- Password --}}
        <x-field class="mt-4" id="password" :label="__('Password')" type="password" name="password" :error="$errors->get('password')" required autocomplete="new-password">
            <x-password-hint />
        </x-field>

        {{-- Confirm Password --}}
        <x-field class="mt-4" id="password_confirmation" :label="__('Confirm Password')" type="password" name="password_confirmation" :error="$errors->get('password_confirmation')" required autocomplete="new-password" />

        <div class="flex items-center justify-end mt-4">
            <a class="link text-sm" href="{{ route('login') }}">
                {{ __('Already registered?') }}
            </a>

            <x-primary-button class="ms-4">
                {{ __('Register') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
