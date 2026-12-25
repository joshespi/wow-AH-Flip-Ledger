<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AddonFeedService;
use App\Services\DataExportService;
use App\Services\DeviceLinkService;
use App\Support\AddonImportString;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsUserRows;
use Tests\Support\TsmFile;
use Tests\TestCase;

/** The desktop app's authenticated calls: ingest and ping. */
class DesktopApiTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;
    use SeedsUserRows;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ledger.desktop.enabled' => true]);
        $this->user = User::factory()->create();
        $this->token = $this->connect($this->user);
    }

    private function connect(User $user): string
    {
        return $user->createToken('PC', ['ingest'])->plainTextToken;
    }

    /** @param  array<string, string>  $headers */
    private function send(string $body, ?string $token = null, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $server = $this->transformHeadersToServerVars($headers + ['X-Wow-Game' => 'retail', 'Accept' => 'application/json',
            'Authorization' => 'Bearer '.($token ?? $this->token)]);

        return $this->call('POST', '/api/v1/ingest', server: $server, content: $body);
    }

    private function file(int $item = 100): string
    {
        return TsmFile::make(sales: [["i:{$item}", 5, 200, TsmFile::T0, 'Auction']]);
    }

    public function test_an_upload_is_stored_for_the_token_owner_and_game(): void
    {
        $bob = User::factory()->create();

        $this->send($this->file(), headers: ['X-Wow-Game' => 'forever', 'X-Client-Version' => '1.2.3', 'X-File-Mtime' => (string) TsmFile::T0])
            ->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('counts.sales.new', 1);
        $this->send(gzencode($this->file(101)), $this->connect($bob))->assertOk();

        $this->assertDatabaseHas('uploads', ['user_id' => $this->user->id, 'source' => 'app', 'client_version' => '1.2.3',
            'game' => 'forever', 'file_mtime' => Utc::sql(TsmFile::T0)]);
        $this->assertSame(1, $this->rowsOf('tsm_sales'));
        $this->assertSame(1, $this->rowsOf('tsm_sales', game: Game::FOREVER));
        $this->assertSame(1, $this->rowsOf('tsm_sales', user: $bob));
        $this->assertSame(1, $this->rowsOf('uploads', user: $bob));
    }

    public function test_sending_a_file_again_adds_nothing(): void
    {
        $this->send($this->file())->assertJsonPath('counts.sales.new', 1);
        $this->send($this->file())->assertOk()->assertJsonPath('counts.sales.new', 0);
    }

    public function test_only_an_upload_counts_as_activity(): void
    {
        $days = fn () => DB::table('user_activity_days')->where('user_id', $this->user->id)->count();

        $this->withToken($this->token)->getJson('/api/v1/ping')->assertOk();
        $this->assertSame(0, $days());
        $this->send('not lua')->assertStatus(422);
        $this->assertSame(0, $days());
        $this->send($this->file())->assertOk();
        $this->assertSame(1, $days());
    }

    public function test_bad_uploads_are_422(): void
    {
        $this->send('not lua')->assertStatus(422)->assertJsonPath('status', 'failed');
        $this->send('')->assertStatus(422);
        $this->send("\x1f\x8bnot gzip")->assertStatus(422);
        $this->send($this->file(), headers: ['X-Wow-Game' => 'diablo'])->assertStatus(422);
        $this->send($this->file(), headers: ['X-Wow-Game' => ''])->assertStatus(422);
        $this->assertSame(0, $this->rowsOf('tsm_sales'));
    }

    public function test_an_oversized_upload_is_413(): void
    {
        config(['ledger.ingest.max_request_bytes' => 10]);
        $this->send($this->file(), headers: ['Content-Length' => '11'])->assertStatus(413);
    }

    public function test_a_failed_save_is_a_retryable_503(): void
    {
        Exceptions::fake();
        Schema::drop('tsm_sales');

        $this->send($this->file())->assertStatus(503)->assertHeader('Retry-After', '60');
    }

    public function test_it_needs_a_connected_pcs_token(): void
    {
        $this->send($this->file(), 'wfl_nope')->assertUnauthorized();
        $this->send($this->file(), $this->user->createToken('other', ['other'])->plainTextToken)->assertForbidden();
        $this->send($this->file(), $this->connect(User::factory()->unverified()->create()))->assertForbidden();
        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_a_browser_session_does_not_open_the_api(): void
    {
        $this->post('/login', ['email' => $this->user->email, 'password' => 'password']);
        $this->assertAuthenticatedAs($this->user, 'web');

        $this->getJson('/api/v1/ping')->assertUnauthorized();
    }

    public function test_an_old_app_is_told_to_update(): void
    {
        config(['ledger.desktop.min_client_version' => '1.0.0']);

        $this->send($this->file(), headers: ['X-Client-Version' => '0.9.0'])->assertStatus(426)->assertJsonPath('min_client_version', '1.0.0');
        $this->send($this->file(), 'wfl_nope', ['X-Client-Version' => '0.9.0'])->assertUnauthorized();
        $this->postJson('/api/v1/link', [], ['X-Client-Version' => '0.9.0'])->assertStatus(426);
        $this->send($this->file(), headers: ['X-Client-Version' => '1.0.0'])->assertOk();
    }

    public function test_a_version_that_is_not_one_is_not_stored(): void
    {
        $this->send($this->file(), headers: ['X-Client-Version' => '<script>'])->assertOk();
        $this->assertDatabaseHas('uploads', ['user_id' => $this->user->id, 'client_version' => null]);
    }

    public function test_uploads_are_limited_per_pc(): void
    {
        config(['ledger.desktop.uploads_per_token_per_hour' => 1]);

        $this->send($this->file())->assertOk();
        $this->send($this->file())->assertStatus(429);
        $this->send($this->file(), $this->connect($this->user))->assertOk();
    }

    public function test_bad_tokens_are_limited_per_ip(): void
    {
        config(['ledger.desktop.per_ip_per_minute' => 2]);

        $this->send('x', 'wfl_nope')->assertUnauthorized();
        $this->send('x', 'wfl_nope')->assertUnauthorized();
        $this->send('x', 'wfl_nope')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_the_feed_is_the_import_text_of_the_token_owner_and_game(): void
    {
        $this->seedBuy($this->user, 100, 5, 1000, TsmFile::T0);
        $this->seedBuy(User::factory()->create(), 200, 5, 1000, TsmFile::T0);
        $token = $this->user->createToken('PC', DeviceLinkService::ABILITIES)->plainTextToken;
        $feed = function (string $query, ?string $as = null) use ($token) {
            $this->app['auth']->forgetGuards();

            return $this->withToken($as ?? $token)->getJson('/api/v1/addon-feed'.$query);
        };

        $this->travelTo(now()->startOfSecond());
        $want = AddonImportString::encode(app(AddonFeedService::class)->forUser($this->user, Game::RETAIL));
        $feed('?game=retail')->assertOk()->assertJsonPath('game', 'retail')->assertJsonPath('feed', $want);
        $this->assertStringContainsString(':100,5,', $want);
        $this->assertStringNotContainsString('200,5,', $want);
        // What the app lets into the game (desktop/internal/gamesync).
        $this->assertMatchesRegularExpression('/^WFL1:[a-z]+:[0-9a-z:;,.\-]+$/', $want);

        $feed('?game=forever')->assertOk()->assertJsonPath('game', 'forever')->assertDontSee('100,5,');
        $feed('?game=diablo')->assertStatus(422);
        $feed('')->assertStatus(422);
        $feed('?game[]=retail')->assertStatus(422);
        $feed('?game=retail', 'wfl_nope')->assertUnauthorized();
        $feed('?game=retail', $this->token)->assertForbidden();
        $this->assertDatabaseCount('user_activity_days', 0);
    }

    public function test_ping_names_the_newest_version(): void
    {
        $this->withToken($this->token)->getJson('/api/v1/ping')->assertJsonPath('latest_version', null);
        config(['ledger.desktop.latest_version' => '1.2.3']);
        $this->getJson('/api/v1/ping')->assertJsonPath('latest_version', '1.2.3');
    }

    public function test_switching_the_app_off_closes_the_api_to_connected_pcs(): void
    {
        config(['ledger.desktop.enabled' => false]);
        $this->send($this->file())->assertNotFound();
        $this->assertDatabaseCount('uploads', 0);
    }

    public function test_the_export_lists_pcs_without_their_keys(): void
    {
        $zip = new \ZipArchive;
        $path = app(DataExportService::class)->build($this->user);
        $zip->open($path);
        $csv = $zip->getFromName('connected_pcs.csv');
        $zip->close();
        unlink($path);

        $this->assertStringContainsString('PC', $csv);
        $this->assertStringNotContainsString($this->user->tokens()->sole()->token, $csv);
    }
}
