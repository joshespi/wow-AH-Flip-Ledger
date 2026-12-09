<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_are_public_and_carry_the_disclaimer(): void
    {
        foreach (['/about', '/privacy', '/terms'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('Not affiliated with Blizzard Entertainment or TradeSkillMaster')
                ->assertSee(route('privacy'), false)
                ->assertSee(route('terms'), false)
                ->assertSee(route('about'), false);
        }
    }

    public function test_pages_have_titles(): void
    {
        $this->get('/privacy')->assertSee('<title>Privacy · '.config('app.name').'</title>', false);
        $this->get('/terms')->assertSee('<title>Terms · '.config('app.name').'</title>', false);
        $this->get('/about')->assertSee('<title>About · '.config('app.name').'</title>', false);
    }

    public function test_tip_jar_shows_venmo_when_configured(): void
    {
        config(['ledger.venmo' => 'Some-Handle']);
        $this->get('/donate')->assertOk()
            ->assertSee('<title>Tip jar · '.config('app.name').'</title>', false)
            ->assertSee('https://venmo.com/u/Some-Handle', false)
            ->assertSee('venmo-qr.png', false);
        $this->assertSame(1, substr_count($this->get('/about')->getContent(), 'href="'.route('donate').'"'), 'one tip jar link');

        config(['ledger.venmo' => '', 'ledger.github_sponsors' => 'someone']);
        $this->get('/donate')->assertOk()->assertDontSee('venmo.com', false)->assertDontSee('venmo-qr.png', false);
    }

    public function test_tip_jar_shows_github_sponsors_when_configured(): void
    {
        config(['ledger.github_sponsors' => 'someone']);
        $this->get('/donate')->assertOk()->assertSee('https://github.com/sponsors/someone', false);

        config(['ledger.github_sponsors' => '', 'ledger.venmo' => 'Some-Handle']);
        $this->get('/donate')->assertOk()->assertDontSee('github.com/sponsors', false);
    }

    public function test_footer_links_discord_only_when_set(): void
    {
        config(['ledger.discord_url' => 'https://discord.gg/example']);
        $this->get('/about')->assertSee('href="https://discord.gg/example"', false);

        config(['ledger.discord_url' => '']);
        $this->get('/about')->assertDontSee('discord.gg', false);
    }

    public function test_footer_hides_the_tip_jar_until_one_is_set_up(): void
    {
        config(['ledger.venmo' => '', 'ledger.github_sponsors' => '', 'ledger.bitcoin_address' => '']);
        $this->get('/about')->assertDontSee('href="'.route('donate').'"', false);
        $this->get('/donate')->assertNotFound();

        config(['ledger.bitcoin_address' => 'bc1qexampleaddress']);
        $this->get('/about')->assertSee('href="'.route('donate').'"', false);
        $this->get('/donate')->assertOk()->assertSee('href="bitcoin:bc1qexampleaddress"', false);
    }

    public function test_privacy_states_what_is_and_is_not_stored(): void
    {
        $this->get('/privacy')->assertSee('Buyer and seller names are not stored')->assertSee('not kept')->assertSee('Download my data');
    }

    public function test_contact_address_appears_only_when_configured(): void
    {
        $this->get('/privacy')->assertDontSee('mailto:');

        config(['ledger.contact_email' => 'hello@example.com']);

        foreach (['/about', '/privacy', '/terms'] as $url) {
            $this->get($url)->assertSee('mailto:hello@example.com', false);
        }
    }

    public function test_footer_shows_version_and_issue_link_on_every_layout(): void
    {
        config([
            'ledger.issues_url' => 'https://example.com/issues',
            'ledger.discord_url' => 'https://discord.gg/example',
        ]);
        $version = config('app.version');
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
        $this->assertSame(trim(file_get_contents(base_path('VERSION'))), $version);

        foreach (['/', '/privacy', '/login'] as $url) {
            $this->get($url)->assertOk()->assertSee("Version {$version}")
                ->assertSee('href="https://example.com/issues"', false)
                ->assertSee('href="https://discord.gg/example"', false);
        }

        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()
            ->assertSee("Version {$version}")
            ->assertSee('https://example.com/issues', false)
            ->assertSee('href="https://discord.gg/example"', false)
            ->assertSee(route('privacy'), false);
    }

    public function test_empty_footer_issue_url_falls_back_to_the_default(): void
    {
        $key = 'LEDGER_ISSUES_URL';
        $env = $_ENV[$key] ?? null;
        $server = $_SERVER[$key] ?? null;
        $put = getenv($key);

        try {
            $_ENV[$key] = $_SERVER[$key] = '';
            putenv("{$key}=");

            $config = require config_path('ledger.php');
            $this->assertStringStartsWith('https://', $config['issues_url']);
        } finally {
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
            putenv($put === false ? $key : "{$key}={$put}");
        }
    }

    public function test_footer_links_show_on_the_landing_and_auth_pages(): void
    {
        foreach (['/', '/login', '/register'] as $url) {
            $this->get($url)->assertOk()->assertSee(route('terms'), false);
        }
    }
}
