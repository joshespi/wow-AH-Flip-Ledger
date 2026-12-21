<x-guest-layout :title="__('Reset password')">
    <form method="POST" action="{{ route('password.store') }}">
        @csrf

        {{-- Password Reset Token --}}
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        {{-- Email Address --}}
        <x-field id="email" :label="__('Email')" type="email" name="email" :value="old('email', $request->email)" :error="$errors->get('email')" required autofocus autocomplete="username" />

        {{-- Password --}}
        <x-field class="mt-4" id="password" :label="__('Password')" type="password" name="password" :error="$errors->get('password')" required autocomplete="new-password">
            <x-password-hint />
        </x-field>

        {{-- Confirm Password --}}
        <x-field class="mt-4" id="password_confirmation" :label="__('Confirm Password')" type="password" name="password_confirmation" :error="$errors->get('password_confirmation')" required autocomplete="new-password" />

        <div class="flex items-center justify-end mt-4">
            <x-primary-button>
                {{ __('Reset Password') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
