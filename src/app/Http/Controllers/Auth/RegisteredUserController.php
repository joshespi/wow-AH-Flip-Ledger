<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\RegistrationAttemptMail;
use App\Models\User;
use App\Support\Utc;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

use function Illuminate\Support\defer;

class RegisteredUserController extends Controller
{
    /** The one answer to every accepted sign-up, new address or taken, so the form cannot tell who has an account. */
    public const SENT = 'Check your email to finish signing up. If you already have an account, the email says how to sign in.';

    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request. Nobody is signed in here: a new account gets the
     * verification email, a taken address gets a notice to its owner, and both see SENT on the
     * login page.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // Detected in the browser; an unknown or missing zone just means UTC until they set one.
            'timezone' => ['nullable', 'string', 'timezone:all'],
        ]);

        // Hashed either way, so a taken address answers no faster than a new one.
        $password = Hash::make($request->password);
        $existing = User::where('email', $request->email)->first();

        if ($existing === null) {
            try {
                $user = User::create([
                    'name' => $request->name,
                    'email' => $request->email,
                    'password' => $password,
                    'timezone' => $request->input('timezone') ?: 'UTC',
                ]);

                // After the response, like the owner's notice: sending takes time a taken address must not save.
                defer(fn () => event(new Registered($user)));
            } catch (UniqueConstraintViolationException) {
                // Another sign-up with this address won the race.
                $existing = User::where('email', $request->email)->first();
            }
        }

        if ($existing !== null) {
            $this->notifyOwner($existing);
        }

        return redirect()->route('login')->with('status', __(self::SENT));
    }

    /** One notice per address an hour, so the form cannot be used to flood someone's inbox. Sent after the response. */
    private function notifyOwner(User $owner): void
    {
        if ($owner->is_demo) {
            return;
        }

        defer(fn () => RateLimiter::attempt('register-notice:'.sha1($owner->email), 1, function () use ($owner) {
            Mail::to($owner->email)->send(new RegistrationAttemptMail);
        }, Utc::HOUR));
    }
}
