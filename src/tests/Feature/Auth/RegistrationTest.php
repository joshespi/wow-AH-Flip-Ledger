<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\RegisteredUserController;
use App\Mail\RegistrationAttemptMail;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $extra = []): array
    {
        return $extra + [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'Good-password1',
            'password_confirmation' => 'Good-password1',
        ];
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_registration_screen_shows_the_password_hint(): void
    {
        $this->get('/register')->assertSee('At least 10 characters, with upper and lower case letters and a number.');
    }

    public function test_new_users_get_a_verification_email_and_sign_in_themselves(): void
    {
        Notification::fake();
        Mail::fake();

        $this->post('/register', $this->form())
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', RegisteredUserController::SENT);

        $this->assertGuest();
        $user = User::firstWhere('email', 'test@example.com');
        Notification::assertSentTo($user, VerifyEmail::class);
        Mail::assertNothingSent();

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'Good-password1'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_taken_email_answers_exactly_like_a_new_one(): void
    {
        Notification::fake();
        Mail::fake();
        $owner = User::factory()->create(['email' => 'taken@example.com']);
        $ownerHash = $owner->password;

        $new = $this->post('/register', $this->form(['email' => 'fresh@example.com']));
        $this->flushSession();
        $taken = $this->post('/register', $this->form(['email' => 'taken@example.com', 'name' => 'Intruder']));

        $this->assertSame($new->headers->get('Location'), $taken->headers->get('Location'));
        $this->assertSame($new->getStatusCode(), $taken->getStatusCode());
        $taken->assertSessionHas('status', RegisteredUserController::SENT)->assertSessionHasNoErrors();

        // No account made, nobody signed in, the owner's account untouched, the owner told.
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'taken@example.com')->count());
        $this->assertSame($ownerHash, $owner->fresh()->password);
        $this->assertSame($owner->name, $owner->fresh()->name);
        Mail::assertSent(RegistrationAttemptMail::class, fn ($mail) => $mail->hasTo('taken@example.com'));
        Notification::assertNotSentTo($owner, VerifyEmail::class);
    }

    public function test_the_owner_notice_is_sent_once_an_hour(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post('/register', $this->form(['email' => 'taken@example.com']));
        $this->post('/register', $this->form(['email' => 'taken@example.com']))->assertSessionHas('status', RegisteredUserController::SENT);

        Mail::assertSent(RegistrationAttemptMail::class, 1);
    }

    public function test_the_owner_notice_is_sent_again_after_the_hour(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post('/register', $this->form(['email' => 'taken@example.com']));
        $this->travel(61)->minutes();
        $this->post('/register', $this->form(['email' => 'taken@example.com']));

        Mail::assertSent(RegistrationAttemptMail::class, 2);
    }

    public function test_the_demo_address_gets_no_notice_and_no_new_account(): void
    {
        Notification::fake();
        Mail::fake();
        User::factory()->create(['email' => 'demo@example.com', 'is_demo' => true]);

        $this->post('/register', $this->form(['email' => 'demo@example.com']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', RegisteredUserController::SENT);

        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'demo@example.com')->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    /** Inserts the owner just before the sign-up's own insert, so the unique index fires. */
    private function raceWith(string $email, bool $demo = false): void
    {
        User::creating(function () use ($email, $demo) {
            static $done = false;
            if (! $done) {
                $done = true;
                User::factory()->make(['email' => $email, 'is_demo' => $demo])->saveQuietly();
            }
        });
    }

    public function test_a_lost_signup_race_answers_like_a_taken_email(): void
    {
        Notification::fake();
        Mail::fake();

        try {
            $this->raceWith('race@example.com');
            $response = $this->post('/register', $this->form(['email' => 'race@example.com']));
        } finally {
            User::flushEventListeners();
        }

        $response->assertRedirect(route('login'))
            ->assertSessionHas('status', RegisteredUserController::SENT)
            ->assertSessionHasNoErrors();
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'race@example.com')->count());
        Mail::assertSent(RegistrationAttemptMail::class, 1);
        Mail::assertSent(RegistrationAttemptMail::class, fn ($mail) => $mail->hasTo('race@example.com'));
        Notification::assertNothingSent();
    }

    public function test_a_lost_signup_race_for_the_demo_address_sends_nothing(): void
    {
        Notification::fake();
        Mail::fake();

        try {
            $this->raceWith('demo@example.com', demo: true);
            $response = $this->post('/register', $this->form(['email' => 'demo@example.com']));
        } finally {
            User::flushEventListeners();
        }

        $response->assertRedirect(route('login'))->assertSessionHas('status', RegisteredUserController::SENT);
        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'demo@example.com')->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_the_owner_notice_names_sign_in_and_reset(): void
    {
        $text = (new RegistrationAttemptMail)->render();

        $this->assertStringContainsString(route('login'), $text);
        $this->assertStringContainsString(route('password.request'), $text);
    }

    public function test_weak_passwords_are_refused(): void
    {
        foreach (['Short1a', 'alllowercase1', 'ALLUPPERCASE1', 'No-digits-here'] as $i => $weak) {
            $this->post('/register', $this->form(['email' => "u{$i}@example.com", 'password' => $weak, 'password_confirmation' => $weak]))
                ->assertSessionHasErrors('password');
        }

        $this->assertSame(0, User::count());
    }

    public function test_password_change_and_reset_use_the_same_rule(): void
    {
        $user = User::factory()->create();

        $this->post('/reset-password', [
            'token' => PasswordBroker::createToken($user),
            'email' => $user->email,
            'password' => 'weakpassword',
            'password_confirmation' => 'weakpassword',
        ])->assertSessionHasErrors('password');

        $this->actingAs($user)->from('/profile')->put('/password', [
            'current_password' => 'password',
            'password' => 'weakpassword',
            'password_confirmation' => 'weakpassword',
        ])->assertSessionHasErrorsIn('updatePassword', 'password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }
}
