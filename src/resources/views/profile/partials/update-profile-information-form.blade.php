<x-section :title="__('Profile Information')" :description="__('Update your account\'s profile information and email address.')">
    <form id="send-verification" method="post" action="{{ route('verification.send') }}">
        @csrf
    </form>

    <form method="post" action="{{ route('profile.update') }}" class="mt-6 space-y-6">
        @csrf
        @method('patch')

        <x-field id="name" :label="__('Name')" type="text" name="name" :value="old('name', $user->name)" :error="$errors->get('name')" required autofocus autocomplete="name" />

        <div>
            <x-field id="email" :label="__('Email')" type="email" name="email" :value="old('email', $user->email)" :error="$errors->get('email')" required autocomplete="username" />

            @if ($user instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! $user->hasVerifiedEmail())
                <div>
                    <p class="text-sm mt-2 text-ink-label">
                        {{ __('Your email address is unverified.') }}

                        <button form="send-verification" class="link text-sm">
                            {{ __('Click here to re-send the verification email.') }}
                        </button>
                    </p>

                    @if (session('status') === 'verification-link-sent')
                        <p class="mt-2 font-medium text-sm text-success">
                            {{ __('A new verification link has been sent to your email address.') }}
                        </p>
                    @endif
                </div>
            @endif
        </div>

        <x-field id="profile_current_password" :label="__('Current password')" type="password" name="current_password" :error="$errors->get('current_password')" autocomplete="current-password">
            <p class="mt-1 text-sm text-ink-secondary">{{ __('Only needed when you change your email address.') }}</p>
        </x-field>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>
            <x-saved :when="session('status') === 'profile-updated'" />
        </div>
    </form>
</x-section>
