<x-section :title="__('Update Password')" :description="__('Ensure your account is using a long, random password to stay secure.')">
    <form method="post" action="{{ route('password.update') }}" class="mt-6 space-y-6">
        @csrf
        @method('put')

        <x-field id="update_password_current_password" :label="__('Current Password')" type="password" name="current_password" :error="$errors->updatePassword->get('current_password')" autocomplete="current-password" />

        <x-field id="update_password_password" :label="__('New Password')" type="password" name="password" :error="$errors->updatePassword->get('password')" autocomplete="new-password">
            <x-password-hint />
        </x-field>

        <x-field id="update_password_password_confirmation" :label="__('Confirm Password')" type="password" name="password_confirmation" :error="$errors->updatePassword->get('password_confirmation')" autocomplete="new-password" />

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>
            <x-saved :when="session('status') === 'password-updated'" />
        </div>
    </form>
</x-section>
