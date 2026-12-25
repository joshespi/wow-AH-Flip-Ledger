<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DeviceLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** Connecting a PC: the app's API calls and the page the user decides on. */
class DeviceLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ledger.desktop.enabled' => true]);
        $this->user = User::factory()->create(['name' => 'Josh']);
    }

    /** @return array{device_code: string, user_code: string, url: string} */
    private function start(mixed $name = 'MY-PC'): array
    {
        return $this->postJson('/api/v1/link', ['name' => $name])->assertOk()->json();
    }

    private function poll(string $device): TestResponse
    {
        return $this->postJson('/api/v1/link/token', ['device_code' => $device]);
    }

    public function test_connecting_a_pc_from_start_to_first_call(): void
    {
        $link = $this->start();
        $this->assertMatchesRegularExpression('/^[2-9B-Z]{4}-[2-9B-Z]{4}$/', $link['user_code']);
        $this->assertStringEndsWith('/link/'.$link['user_code'], $link['url']);
        $this->poll($link['device_code'])->assertStatus(202)->assertExactJson(['status' => 'pending']);

        $this->actingAs($this->user)->get($link['url'])->assertOk()
            ->assertSee('Connect MY-PC to your ledger?')->assertSee($link['user_code'])->assertSee($this->user->email)
            ->assertSee('Continue only if you just clicked Connect');
        $this->assertSame(0, PersonalAccessToken::count(), 'looking at the page connects nothing');

        $this->post($link['url'])->assertRedirect('/settings')->assertSessionHas('status', 'pc-approved');
        $this->assertSame(0, PersonalAccessToken::count(), 'the token is made when the app claims it');

        $claimed = $this->poll($link['device_code'])->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('user', 'Josh')
            ->assertHeader('Cache-Control', 'no-store, private');
        $token = $claimed->json('token');
        $this->assertStringContainsString('wfl_', $token);
        $this->poll($link['device_code'])->assertStatus(410)->assertExactJson(['status' => 'expired']);
        $this->assertSame(1, PersonalAccessToken::count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/ping')->assertOk()->assertJsonPath('user', 'Josh')->assertJsonPath('last_upload', null);
        // auth:sanctum made its guard the default; a real browser request is a new process.
        $this->app['auth']->shouldUse('web');
        $this->actingAs($this->user)->get('/settings')->assertSee('Connected PCs')->assertSee('MY-PC');
    }

    public function test_a_guest_signs_in_first(): void
    {
        $this->get($this->start()['url'])->assertRedirect('/login');
    }

    public function test_an_unverified_account_cannot_connect(): void
    {
        $url = $this->start()['url'];
        $this->actingAs(User::factory()->unverified()->create())->post($url)->assertRedirect('/verify-email');
        $this->assertNotNull(app(DeviceLinkService::class)->pendingName(basename($url)));
    }

    public function test_cancelling_tells_the_app_once(): void
    {
        $link = $this->start();
        $this->actingAs($this->user)->delete($link['url'])->assertRedirect('/settings');

        $this->poll($link['device_code'])->assertForbidden()->assertExactJson(['status' => 'cancelled']);
        $this->poll($link['device_code'])->assertStatus(410);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_decided_code_cannot_be_decided_again(): void
    {
        $link = $this->start();
        $this->actingAs($this->user)->post($link['url']);

        $this->actingAs(User::factory()->create())->get($link['url'])->assertNotFound()->assertSee('This code no longer works');
        $this->post($link['url'])->assertNotFound();
        $this->delete($link['url'])->assertNotFound();

        $this->poll($link['device_code'])->assertOk();
        $this->assertSame($this->user->id, (int) PersonalAccessToken::sole()->tokenable_id);
    }

    public function test_codes_expire(): void
    {
        $waiting = $this->start();
        $approved = $this->start();
        $this->actingAs($this->user);
        $this->travel(9)->minutes();
        $this->post($approved['url'])->assertRedirect('/settings');

        // Approving does not extend the ten minutes.
        $this->travel(61)->seconds();
        $this->get($waiting['url'])->assertNotFound();
        $this->post($waiting['url'])->assertNotFound();
        $this->poll($waiting['device_code'])->assertStatus(410);
        $this->poll($approved['device_code'])->assertStatus(410);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_link_that_is_no_code_is_not_found(): void
    {
        $this->actingAs($this->user);

        foreach (['x', str_repeat('A', 300), 'AAAA-AAAAA'] as $code) {
            $this->get('/link/'.$code)->assertNotFound();
            $this->post('/link/'.$code)->assertNotFound();
        }
    }

    public function test_unknown_device_codes_are_expired(): void
    {
        $this->poll('nope')->assertStatus(410);
        $this->postJson('/api/v1/link/token', ['device_code' => ['x']])->assertStatus(410);
        $this->postJson('/api/v1/link/token')->assertStatus(410);
        // The public code is not the secret one.
        $this->poll($this->start()['user_code'])->assertStatus(410);
    }

    public function test_the_device_code_is_not_stored_as_sent(): void
    {
        config(['cache.default' => 'database']);
        $link = $this->start();

        $this->assertGreaterThan(0, DB::table('cache')->count());
        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%'.$link['device_code'].'%')->orWhere('value', 'like', '%'.$link['device_code'].'%')->count());
        $this->actingAs($this->user)->post($link['url']);
        $this->poll($link['device_code'])->assertOk();
    }

    public function test_the_pc_name_is_cleaned(): void
    {
        $names = fn (mixed $name) => app(DeviceLinkService::class)->pendingName($this->start($name)['user_code']);

        $this->assertSame('b Call 555 now b', $names('<b>Call 555, now!</b>'));
        $this->assertSame('Jörgs-PC_2.0', $names("Jörgs-PC_2.0\n"));
        $this->assertSame(30, strlen($names(str_repeat('A', 500))));
        $this->assertSame('Windows PC', $names(''));
        $this->assertSame('Windows PC', $names(['x']));
        $this->assertSame('Windows PC', $names("\xff"));
    }

    public function test_the_demo_and_an_impersonating_admin_cannot_connect(): void
    {
        $url = $this->start()['url'];
        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();
        $this->actingAs($demo)->post($url)->assertSessionHas('read_only_blocked');

        $this->actingAs($this->user)->withSession(['impersonator_id' => 999])->post($url)->assertSessionHas('read_only_blocked');
        $this->assertSame('MY-PC', app(DeviceLinkService::class)->pendingName(basename($url)));
    }

    public function test_the_number_of_pcs_is_limited(): void
    {
        foreach (range(1, DeviceLinkService::MAX_DEVICES) as $i) {
            $this->user->createToken("PC {$i}", ['ingest']);
        }

        $this->actingAs($this->user)->post($this->start()['url'])->assertSessionHasErrors('link');
    }

    public function test_disconnecting_stops_that_pc_only(): void
    {
        $gone = $this->user->createToken('Old', ['ingest']);
        $kept = $this->user->createToken('New', ['ingest']);
        $theirs = User::factory()->create()->createToken('Theirs', ['ingest']);

        $this->actingAs($this->user)->delete('/settings/pcs/'.$theirs->accessToken->id)->assertNotFound();
        // Still possible with the app switched off.
        config(['ledger.desktop.enabled' => false]);
        $this->get('/settings')->assertSee('Connected PCs');
        $this->delete('/settings/pcs/'.$gone->accessToken->id)->assertRedirect('/settings');
        config(['ledger.desktop.enabled' => true]);

        foreach ([[$gone, 401], [$kept, 200], [$theirs, 200]] as [$token, $status]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token->plainTextToken)->getJson('/api/v1/ping')->assertStatus($status);
        }
    }

    public function test_the_app_can_disconnect_itself(): void
    {
        $gone = $this->user->createToken('Old', ['ingest'])->plainTextToken;
        $kept = $this->user->createToken('New', ['ingest'])->plainTextToken;
        config(['ledger.desktop.min_client_version' => '9.0.0']);

        $this->withToken($gone)->deleteJson('/api/v1/link')->assertOk();
        $this->assertSame(['New'], $this->user->tokens()->pluck('name')->all());

        $this->app['auth']->forgetGuards();
        $this->withToken($gone)->deleteJson('/api/v1/link')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        config(['ledger.desktop.min_client_version' => '0.0.0']);
        $this->withToken($kept)->getJson('/api/v1/ping')->assertOk();
    }

    public function test_changing_the_password_disconnects_every_pc(): void
    {
        $this->user->createToken('PC', ['ingest']);
        $other = User::factory()->create();
        $other->createToken('Theirs', ['ingest']);
        $link = $this->start();
        $this->actingAs($this->user)->post($link['url']);

        $this->put('/password', ['current_password' => 'password', 'password' => 'New-Password-1', 'password_confirmation' => 'New-Password-1'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $this->user->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->poll($link['device_code'])->assertStatus(410);
        $this->assertSame(0, $this->user->tokens()->count(), 'an approval from before the change is void');
    }

    public function test_resetting_the_password_disconnects_every_pc(): void
    {
        $this->user->createToken('PC', ['ingest']);

        $this->post('/reset-password', ['token' => Password::createToken($this->user), 'email' => $this->user->email,
            'password' => 'New-Password-1', 'password_confirmation' => 'New-Password-1'])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->user->tokens()->count());
    }

    public function test_deleting_the_account_deletes_its_tokens(): void
    {
        $this->user->createToken('PC', ['ingest']);
        $this->actingAs($this->user)->delete('/profile', ['password' => 'password'])->assertRedirect('/');

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_starting_links_is_limited_per_ip(): void
    {
        config(['ledger.desktop.links_per_ip_per_hour' => 2]);
        $this->start();
        $this->start();
        $this->postJson('/api/v1/link')->assertStatus(429);
    }
}
