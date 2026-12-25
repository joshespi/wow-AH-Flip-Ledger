<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\DeviceLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password. Every other session and remember-me cookie of the account is
     * signed out (new remember token here, AuthenticateSession for sessions); this one stays.
     * Connected PCs are disconnected.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();
        DeviceLinkService::disconnectAll($user);

        // Hashed once: Auth::logoutOtherDevices() would check and hash it again. Other sessions fail
        // AuthenticateSession's hash check, and this one stores the new hash after the request.
        // This device's remember cookie (if it has one) is re-issued with the new token and hash.
        if ($request->cookies->has(Auth::getRecallerName())) {
            Auth::login($user, remember: true);
        }

        return back()->with('status', 'password-updated');
    }
}
