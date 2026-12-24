<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\PositionsService;
use App\Services\RecipesService;
use App\Services\ReconcileService;
use App\Services\TradesService;
use App\Support\Game;
use App\Support\LedgerCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\SeedsUserRows;
use Tests\Support\TsmFile;
use Tests\TestCase;

class LedgerCacheTest extends TestCase
{
    use RefreshDatabase;
    use SeedsUserRows;

    private const T = TsmFile::T0 - 3_600;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->seedBuy($this->user, 100, 10, 1_000, self::T);
    }

    /** Ends this "request" (terminate bumps the versions) and starts a fresh process state. */
    private function nextRequest(): void
    {
        $this->app->terminate();
        $this->app->forgetInstance(LedgerCache::class);
    }

    private function portfolio(): array
    {
        $p = app(PositionsService::class)->forUser($this->user->fresh(), game: Game::RETAIL);

        return ['cost' => $p->summary['stock_cost'], 'realized' => $p->summary['realized'], 'events' => count($p->realizedEvents)];
    }

    /** Warms the cache, runs $write, and returns the numbers before and after (in a new request). */
    private function around(callable $write): array
    {
        $before = $this->portfolio();
        $this->assertSame($before, $this->portfolio());
        $write();
        $this->nextRequest();

        return [$before, $this->portfolio()];
    }

    public function test_a_second_call_without_writes_does_not_replay(): void
    {
        $this->seedSale($this->user, 100, 2, 300, self::T + 60);
        $positions = app(PositionsService::class);
        $first = $positions->forUser($this->user, game: Game::RETAIL);

        DB::enableQueryLog();
        $second = $positions->forUser($this->user, game: Game::RETAIL);
        $events = $positions->realizedEvents($this->user, game: Game::RETAIL);
        $reads = array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/from "(trades|tsm_sales|ah_deposits|recipes)"/', $q['query']));
        DB::disableQueryLog();

        $this->assertSame([], array_values($reads));
        $this->assertEquals($first, $second);
        $this->assertSame($first->realizedEvents, $events);
        $this->assertNotSame([], $events);
    }

    public function test_a_portfolio_without_events_matches_and_shares_one_entry(): void
    {
        $this->seedSale($this->user, 100, 2, 300, self::T + 60);
        $positions = app(PositionsService::class);
        $light = $positions->forUser($this->user, game: Game::RETAIL, events: false);
        $full = $positions->forUser($this->user, game: Game::RETAIL);

        $this->assertSame([], $light->realizedEvents);
        $this->assertNotSame([], $full->realizedEvents);
        $this->assertSame($full->summary, $light->summary);
        $this->assertEquals($full->positions, $light->positions);
        $key = 'ledger:'.$this->user->id.':retail:'.Cache::get('ledger:'.$this->user->id.':version').':v4';
        $this->assertNotSame([], Cache::get($key)['result']['pnlEvents'], 'the plain call stored the full replay');
    }

    public function test_an_entry_from_before_events_had_a_house_is_never_read(): void
    {
        $this->seedSale($this->user, 100, 2, 300, self::T + 60);
        Cache::forever('ledger:'.$this->user->id.':version', 'token');
        Cache::forever('ledger:'.$this->user->id.':retail:token:v3', ['result' => ['pnlEvents' => [[1, 2, true]]], 'buys' => [], 'sales' => []]);

        $this->assertSame([[self::T + 60, 400, true, '']], app(PositionsService::class)->realizedEvents($this->user, Game::RETAIL));
    }

    public function test_a_write_bypasses_the_cache_in_its_own_process(): void
    {
        $before = $this->portfolio();
        app(TradesService::class)->add($this->user, 100, 5, 500, self::T + 10, null, game: Game::RETAIL);

        $this->assertSame($before['cost'] + 500, $this->portfolio()['cost']);
    }

    public function test_trade_add_update_and_delete_invalidate(): void
    {
        $trades = app(TradesService::class);
        $id = 0;

        [$before, $after] = $this->around(function () use ($trades, &$id) {
            $id = $trades->add($this->user, 100, 5, 500, self::T + 10, null, game: Game::RETAIL)->id;
        });
        $this->assertSame($before['cost'] + 500, $after['cost']);

        [$before, $after] = $this->around(fn () => $trades->update($this->user, $id, 100, 5, 800, self::T + 10, null));
        $this->assertSame($before['cost'] + 300, $after['cost']);

        [$before, $after] = $this->around(fn () => $trades->delete($this->user, $id));
        $this->assertSame($before['cost'] - 800, $after['cost']);
    }

    public function test_a_correction_invalidates(): void
    {
        [$before, $after] = $this->around(fn () => app(TradesService::class)->correctHeld($this->user, 100, 4, 'writeoff', null, game: Game::RETAIL));

        $this->assertSame($before['realized'] - 600, $after['realized']);
    }

    public function test_a_craft_invalidates(): void
    {
        [$before, $after] = $this->around(fn () => app(TradesService::class)
            ->addCraft($this->user, 400, 1, [['item' => 100, 'qty' => 4, 'vendor' => 50]], self::T + 30, null, game: Game::RETAIL));

        // The vendor ingredient is a new buy (200) carried into the product.
        $this->assertSame($before['cost'] + 200, $after['cost']);
    }

    public function test_a_recipe_invalidates(): void
    {
        [$before, $after] = $this->around(fn () => app(RecipesService::class)->add($this->user, 'Pattern', 100, 700, self::T + 20, null, game: Game::RETAIL));

        $this->assertSame($before['realized'] - 700, $after['realized']);
    }

    public function test_a_reconcile_accept_invalidates(): void
    {
        $candidate = $this->seedCandidate($this->user, 100, 3, 900, self::T + 40);

        [$before, $after] = $this->around(fn () => app(ReconcileService::class)->accept($this->user, $candidate));

        $this->assertSame($before['cost'] + 900, $after['cost']);
    }

    public function test_an_upload_and_its_undo_invalidate(): void
    {
        $file = UploadedFile::fake()->createWithContent('TradeSkillMaster.lua', TsmFile::make(sales: [['i:100', 2, 300, TsmFile::T0, 'Auction']]));

        [$before, $after] = $this->around(fn () => $this->actingAs($this->user)
            ->post('/uploads', ['file' => $file, 'game' => 'retail', 'game_confirmed' => '1'])->assertSessionHas('status', 'upload-ok'));
        $this->assertSame($before['events'] + 1, $after['events']);

        $upload = Upload::ownedBy($this->user)->newest()->firstOrFail();

        [$before, $after] = $this->around(fn () => $this->actingAs($this->user)->delete("/uploads/{$upload->id}")->assertRedirect('/uploads'));
        $this->assertSame($before['events'] - 1, $after['events']);
    }

    public function test_the_version_changes_before_the_response_is_sent(): void
    {
        $this->portfolio();
        $key = "ledger:{$this->user->id}:version";
        $old = Cache::get($key);
        $this->assertNotNull($old);

        // Registered before the request, so it runs before LedgerCache's own terminating hook:
        // what it sees is what a redirect's next request would, under php-fpm.
        $atTerminate = null;
        $this->app->terminating(function () use ($key, &$atTerminate) {
            $atTerminate ??= Cache::get($key);
        });

        $file = UploadedFile::fake()->createWithContent('TradeSkillMaster.lua', TsmFile::make(sales: [['i:100', 2, 300, TsmFile::T0, 'Auction']]));
        $this->actingAs($this->user)->post('/uploads', ['file' => $file, 'game' => 'retail', 'game_confirmed' => '1'])->assertSessionHas('status', 'upload-ok');

        $this->assertNotNull($atTerminate);
        $this->assertNotSame($old, $atTerminate);
    }

    public function test_flush_twice_bumps_once(): void
    {
        $this->portfolio();
        $key = "ledger:{$this->user->id}:version";

        LedgerCache::changed($this->user);
        LedgerCache::instance()->flush();
        $bumped = Cache::get($key);
        LedgerCache::instance()->flush();

        $this->assertSame($bumped, Cache::get($key));
    }

    public function test_a_failing_cache_store_falls_back_to_the_replay(): void
    {
        $expected = $this->portfolio();
        $this->app->forgetInstance(LedgerCache::class);

        Exceptions::fake();
        // The replay runs, then storing it fails: its result is used, not a second replay.
        $replays = 0;
        Cache::shouldReceive('rememberForever')->andReturn('v1');
        Cache::shouldReceive('remember')->andReturnUsing(function (string $key, int $ttl, callable $build) use (&$replays) {
            $replays++;
            $build();
            throw new \RuntimeException('packet too large');
        });

        $this->assertSame($expected, $this->portfolio());
        $this->assertSame(1, $replays);
        Exceptions::assertReported(\RuntimeException::class);
    }

    public function test_a_failing_replay_is_not_run_twice(): void
    {
        $calls = 0;

        try {
            LedgerCache::remember($this->user, Game::RETAIL, function () use (&$calls): array {
                $calls++;
                throw new \LogicException('replay failed');
            });
            $this->fail('expected the replay error');
        } catch (\LogicException) {
        }

        $this->assertSame(1, $calls);
    }
}
