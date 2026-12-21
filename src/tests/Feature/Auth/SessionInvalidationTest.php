<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** A password change signs out every other session and remember-me cookie of the account. */
class SessionInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private function changePassword(): void
    {
        $this->from('/profile')->put('/password', [
            'current_password' => 'password',
            'password' => 'New-password1',
            'password_confirmation' => 'New-password1',
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');
    }

    /** Another device: a fresh session or a bare remember cookie, nothing shared with this one. */
    private function otherDevice(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    public function test_the_current_session_stays_signed_in_after_a_password_change(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/profile')->assertOk();
        $this->changePassword();

        $this->get('/profile')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_another_session_is_signed_out_after_a_password_change(): void
    {
        $user = User::factory()->create();
        $oldSessionHash = Auth::guard('web')->hashPasswordForCookie($user->password);

        $this->actingAs($user)->get('/profile')->assertOk();
        $this->changePassword();

        $this->otherDevice();
        $this->actingAs($user->fresh())->withSession(['password_hash_web' => $oldSessionHash])
            ->get('/profile')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_a_session_changed_under_it_is_signed_out_on_its_next_request(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/profile')->assertOk();

        // Changed from somewhere else.
        $user->forceFill(['password' => Hash::make('Elsewhere-pass1')])->save();

        $this->get('/profile')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_an_old_remember_cookie_is_refused_after_a_password_change(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        $guard = Auth::guard('web');
        $oldCookie = $user->id.'|old-remember-token|'.$guard->hashPasswordForCookie($user->password);

        // The cookie works before the change.
        $this->withCookie($guard->getRecallerName(), $oldCookie)->get('/profile')->assertOk();
        $this->assertAuthenticatedAs($user);

        $this->otherDevice();
        $this->actingAs($user->fresh())->get('/profile')->assertOk();
        $this->changePassword();
        $this->assertNotSame('old-remember-token', $user->fresh()->remember_token);

        $this->otherDevice();
        $this->withCookie($guard->getRecallerName(), $oldCookie)->get('/profile')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_this_devices_remember_cookie_is_reissued_with_the_new_token_and_hash(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        $guard = Auth::guard('web');
        $cookie = $user->id.'|old-remember-token|'.$guard->hashPasswordForCookie($user->password);

        $this->withCookie($guard->getRecallerName(), $cookie)->get('/profile')->assertOk();
        $response = $this->withCookie($guard->getRecallerName(), $cookie)->from('/profile')->put('/password', [
            'current_password' => 'password',
            'password' => 'New-password1',
            'password_confirmation' => 'New-password1',
        ])->assertSessionHasNoErrors();

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('New-password1', $fresh->password));
        $this->assertSame($fresh->id.'|'.$fresh->remember_token.'|'.$guard->hashPasswordForCookie($fresh->password),
            $response->getCookie($guard->getRecallerName())->getValue());
    }

    public function test_a_session_from_before_the_hash_check_keeps_working(): void
    {
        // Sessions made before auth.session was on carry no stored hash: it is stored, not refused.
        $user = User::factory()->create();

        $this->actingAs($user)->get('/profile')->assertOk()->assertSessionHas('password_hash_web');
        $this->get('/profile')->assertOk();
    }

    public function test_impersonation_starts_and_stops_without_signing_the_admin_out(): void
    {
        $admin = User::factory()->admin()->create();
        $alice = User::factory()->create();

        $this->actingAs($admin)->get('/admin/users')->assertOk();
        $this->post(route('admin.impersonate', $alice->id))->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();
        $this->assertAuthenticatedAs($alice);

        $this->post(route('impersonate.stop'))->assertRedirect(route('admin.users'));
        $this->get('/admin/users')->assertOk();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_livewire_updates_go_through_the_session_check(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => str_ends_with((string) $r->getName(), 'livewire.update'));

        $this->assertNotNull($route);
        $this->assertContains(AuthenticateSession::class, app('router')->gatherRouteMiddleware($route));
    }
}
