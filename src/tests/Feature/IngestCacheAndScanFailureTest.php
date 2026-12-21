<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\IngestService;
use App\Services\ScanStatsService;
use App\Support\Game;
use App\Support\LedgerCache;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsUserRows;
use Tests\Support\TsmFile;
use Tests\TestCase;

/** Ingest's side effects after the commit: the ledger cache version and the scan stats recompute. */
class IngestCacheAndScanFailureTest extends TestCase
{
    use IngestsFiles, RefreshDatabase, SeedsUserRows;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function versionKey(): string
    {
        return "ledger:{$this->user->id}:version";
    }

    /** Ends this "request" so a pending bump is applied, as the terminating hook does. */
    private function endRequest(): void
    {
        $this->app->terminate();
        $this->app->forgetInstance(LedgerCache::class);
    }

    private function warm(): string
    {
        // The first read creates the version token.
        LedgerCache::remember($this->user, Game::RETAIL, fn () => ['x' => 1]);

        return (string) Cache::get($this->versionKey());
    }

    public function test_a_successful_ingest_replaces_the_ledger_cache_version(): void
    {
        $old = $this->warm();
        $this->assertNotSame('', $old);

        $this->tsm([['i:100', 1, 100, TsmFile::T0, 'Auction']]);
        $this->endRequest();

        $this->assertNotSame($old, Cache::get($this->versionKey()));
    }

    public function test_a_failed_save_leaves_the_ledger_cache_untouched(): void
    {
        Exceptions::fake();
        $old = $this->warm();
        Schema::drop('tsm_sales');

        $upload = app(IngestService::class)->ingest($this->user, TsmFile::make(sales: [['i:100', 1, 100, TsmFile::T0, 'Auction']]), null, game: Game::RETAIL);
        $this->endRequest();

        $this->assertSame(Upload::STATUS_FAILED, $upload->status);
        $this->assertSame($old, Cache::get($this->versionKey()), 'nothing was written, so nothing is invalidated');
    }

    public function test_a_refused_file_leaves_the_ledger_cache_untouched(): void
    {
        $old = $this->warm();

        $upload = app(IngestService::class)->ingest($this->user, 'not a lua file', null, game: Game::RETAIL);
        $this->endRequest();

        $this->assertSame(Upload::STATUS_FAILED, $upload->status);
        $this->assertSame($old, Cache::get($this->versionKey()));
    }

    public function test_a_scan_recompute_that_throws_keeps_the_upload_and_still_invalidates(): void
    {
        Exceptions::fake();
        $old = $this->warm();

        $this->mock(ScanStatsService::class, function ($m) {
            $m->shouldReceive('store')->once()->andReturn(['seen' => 1]);
            $m->shouldReceive('recompute')->once()->andThrow(new \RuntimeException('stats boom'));
        });

        $upload = app(IngestService::class)->ingest(
            $this->user,
            AddonFile::make([AddonFile::buy(AddonFile::T0, 2770, 5, 500)], prices: [(AddonFile::T0 + 120).'|2770|150|400|3'], interface: 16001),
            AddonFile::T0 + Utc::HOUR,
            game: Game::FOREVER,
        );
        $this->endRequest();

        $this->assertSame(Upload::STATUS_OK, $upload->status, 'the upload stands');
        $this->assertSame(1, $this->rowsOf('tsm_buy_candidates', game: Game::FOREVER));
        Exceptions::assertReported(\RuntimeException::class);
        $this->assertNotSame($old, Cache::get($this->versionKey()));
    }

    public function test_no_scan_rows_means_no_recompute(): void
    {
        $this->mock(ScanStatsService::class, function ($m) {
            $m->shouldReceive('store')->andReturn(['seen' => 0]);
            $m->shouldNotReceive('recompute');
        });

        $upload = app(IngestService::class)->ingest(
            $this->user,
            AddonFile::make([AddonFile::buy(AddonFile::T0, 2770, 5, 500)], interface: 16001),
            AddonFile::T0 + Utc::HOUR,
            game: Game::FOREVER,
        );

        $this->assertSame(Upload::STATUS_OK, $upload->status);
    }

    public function test_retail_addon_prices_are_never_stored_or_recomputed(): void
    {
        $this->mock(ScanStatsService::class, function ($m) {
            $m->shouldNotReceive('store');
            $m->shouldNotReceive('recompute');
        });

        $upload = $this->addon([], prices: [(AddonFile::T0 + 120).'|2770|150|400|3']);

        $this->assertSame(Upload::STATUS_OK, $upload->status);
        $this->assertArrayNotHasKey('prices', $upload->counts);
        $this->assertSame(0, DB::table('scan_prices')->count());
    }

    public function test_bad_realm_records_are_counted_apart_from_empty_ones(): void
    {
        $upload = $this->addon([
            AddonFile::buy(AddonFile::T0, 100, 1, 100),
            'buy|'.(AddonFile::T0 + 1).'|Bad<Realm>|100|1|100',
            'buy|'.(AddonFile::T0 + 2).'|'.str_repeat('a', 65).'|100|1|100',
            'buy|'.(AddonFile::T0 + 3).'||100|1|100',
        ]);

        $this->assertSame(['no_realm' => 1, 'bad_realm' => 2], array_intersect_key($upload->counts, ['no_realm' => 0, 'bad_realm' => 0]));
        $this->assertSame(1, $this->rowsOf('tsm_buy_candidates'));
    }
}
