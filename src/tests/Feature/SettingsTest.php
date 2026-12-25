<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_renders_for_a_verified_user(): void
    {
        $this->actingAs(User::factory()->create())->get('/settings')->assertOk()->assertSee('Download my data')->assertDontSee('API tokens');
    }

    public function test_the_desktop_api_is_off_by_default(): void
    {
        $this->postJson('/api/v1/ingest')->assertNotFound();
        $this->getJson('/api/v1/ping')->assertNotFound();
        $this->postJson('/api/v1/link')->assertNotFound();
        $this->postJson('/api/v1/link/token')->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/link/AAAA-AAAA')->assertNotFound()->assertDontSee('This code no longer works');
        $this->get('/settings')->assertDontSee('Connected PCs');
        $this->get('/privacy')->assertDontSee('Connected PCs');
    }

    public function test_timezone_and_region_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/settings', ['timezone' => 'America/Denver', 'region' => 'us'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'settings-updated');

        $this->assertSame('America/Denver', $user->fresh()->timezone);
    }

    public function test_invalid_timezone_and_region_are_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/settings', ['timezone' => 'Mars/Phobos', 'region' => 'us'])->assertSessionHasErrors('timezone');
        $this->actingAs($user)->patch('/settings', ['timezone' => 'UTC', 'region' => 'eu'])->assertSessionHasErrors('region');
        $this->actingAs($user)->patch('/settings', ['timezone' => '', 'region' => ''])->assertSessionHasErrors(['timezone', 'region']);

        $this->assertSame('UTC', $user->fresh()->timezone);
    }
}
