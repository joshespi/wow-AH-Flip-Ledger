<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\IngestService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Fixtures;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsMarketData;
use Tests\Support\TsmFile;
use Tests\TestCase;

/** TSM files through IngestService: stored rows, dedupe, decoding, inventory and names. */
class IngestServiceTest extends TestCase
{
    use Fixtures, IngestsFiles, RefreshDatabase, SeedsMarketData;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function ingest(string $body, ?User $user = null, ?int $mtime = null): Upload
    {
        return app(IngestService::class)->ingest($user ?? $this->user, $body, $mtime, game: Game::RETAIL);
    }

    private function ok(string $body, ?User $user = null, ?int $mtime = null): Upload
    {
        $upload = $this->ingest($body, $user, $mtime);
        $this->assertSame(Upload::STATUS_OK, $upload->status, (string) $upload->error);

        return $upload;
    }

    private function rows(string $table, ?User $user = null): int
    {
        return $this->rowsOf($table, user: $user);
    }

    private function fixtureFile(): string
    {
        return $this->fixture('tsm/TradeSkillMaster.lua');
    }

    public function test_uploads_never_name_the_shared_catalog(): void
    {
        $this->ok($this->fixtureFile());
        $this->assertSame(0, DB::table('items')->count(), 'an upload never adds catalog rows for ids it only mentions');

        $this->seedItem(238371);
        $this->ok($this->fixtureFile());
        $this->assertDatabaseHas('items', ['id' => 238371, 'name' => null, 'name_source' => 'none']);
        $this->assertDatabaseHas('user_item_names', ['user_id' => $this->user->id, 'game' => 'retail', 'item_id' => 238371, 'name' => 'Arcane Wyrmfish']);

        DB::table('items')->where('id', 238371)->update(['name' => 'Blizzard Name', 'name_source' => 'blizzard']);
        $this->ok($this->fixtureFile());
        $this->assertDatabaseHas('items', ['id' => 238371, 'name' => 'Blizzard Name']);
        $this->assertSame(1, DB::table('items')->count());
    }

    public function test_stores_rows_for_the_user(): void
    {
        $this->seedItem(238371);

        $counts = $this->ok($this->fixtureFile(), mtime: TsmFile::T0)->counts;

        $this->assertGreaterThan(500, $counts['sales']['new']);
        $this->assertSame($counts['sales']['new'], $this->rows('tsm_sales'));
        $this->assertSame($counts['expired']['new'], $this->rows('tsm_expired'));
        $this->assertSame($counts['cancelled']['new'], $this->rows('tsm_cancelled'));
        $this->assertGreaterThan(0, $this->rows('tsm_buy_candidates'));
        $this->assertGreaterThan(0, $this->rows('inventory'));

        $this->assertDatabaseHas('items', ['id' => 238371, 'name' => null]);
        $this->assertDatabaseHas('user_item_names', ['user_id' => $this->user->id, 'game' => 'retail', 'item_id' => 238371, 'name' => 'Arcane Wyrmfish']);
        $this->assertDatabaseHas('uploads', [
            'user_id' => $this->user->id, 'source' => 'manual', 'status' => 'ok', 'file_mtime' => Utc::sql(TsmFile::T0),
        ]);
    }

    public function test_a_reupload_inserts_nothing_new(): void
    {
        $counts = fn () => array_map(fn ($t) => $this->rows($t), ['tsm_sales', 'tsm_expired', 'tsm_cancelled', 'tsm_buy_candidates', 'inventory']);
        $this->ok($this->fixtureFile());
        $before = $counts();

        $again = $this->ok($this->fixtureFile());

        foreach (['sales', 'expired', 'cancelled', 'buy_candidates'] as $kind) {
            $this->assertSame(0, $again->counts[$kind]['new'], $kind);
        }
        $this->assertSame($before, $counts());
    }

    public function test_identical_sales_both_survive_and_stay_stable_across_reuploads(): void
    {
        $sale = ['i:100', 5, 200, TsmFile::T0, 'Auction'];

        $this->assertSame(2, $this->ok(TsmFile::make(sales: [$sale, $sale]))->counts['sales']['new']);
        $this->assertSame(2, $this->rows('tsm_sales'));

        $this->assertSame(0, $this->ok(TsmFile::make(sales: [$sale, $sale]))->counts['sales']['new']);
        $this->assertSame(2, $this->rows('tsm_sales'));

        $this->assertSame(1, $this->ok(TsmFile::make(sales: [$sale, $sale, $sale]))->counts['sales']['new']);
        $this->assertSame(3, $this->rows('tsm_sales'));
    }

    public function test_accepts_a_gzipped_body(): void
    {
        $file = TsmFile::make(sales: [['i:100', 5, 200, TsmFile::T0, 'Auction']]);

        $this->assertSame(1, $this->ok(gzencode($file))->counts['sales']['new']);
    }

    public function test_a_malformed_file_leaves_existing_data_untouched(): void
    {
        $this->ok($this->fixtureFile());
        $sales = $this->rows('tsm_sales');
        $uploads = $this->rows('uploads');

        $this->assertSame(Upload::STATUS_FAILED, $this->ingest("print('not tsm')\n")->status);

        $this->assertSame($sales, $this->rows('tsm_sales'));
        $this->assertSame($uploads + 1, $this->rows('uploads'));
        $this->assertDatabaseHas('uploads', ['user_id' => $this->user->id, 'status' => 'failed']);
    }

    public function test_a_gzip_bomb_is_refused_without_expanding_it(): void
    {
        $bomb = gzencode(str_repeat("\0", 60 * 1024 * 1024), 9);
        $this->assertLessThan(200_000, strlen($bomb));

        $this->assertSame(Upload::STATUS_FAILED, $this->ingest($bomb)->status);
        $this->assertSame(0, $this->rows('tsm_sales'));
    }

    public function test_corrupt_gzip_and_empty_bodies_are_refused(): void
    {
        $this->assertSame(Upload::STATUS_FAILED, $this->ingest("\x1f\x8bthis is not gzip")->status);
        $this->assertSame(Upload::STATUS_FAILED, $this->ingest('')->status);
    }

    public function test_another_users_upload_only_touches_that_users_data(): void
    {
        $counts = fn () => array_map(fn ($t) => $this->rows($t), ['tsm_sales', 'inventory', 'uploads']);
        $this->ok($this->fixtureFile());
        $mine = $counts();

        $bob = User::factory()->create();
        $this->ok(TsmFile::make(sales: [['i:100', 1, 100, TsmFile::T0, 'Auction']]), $bob);

        $this->assertSame($mine, $counts());
        $this->assertSame(1, $this->rows('tsm_sales', $bob));
        $this->assertSame(1, $this->rows('uploads', $bob));

        // Same sale rows from two accounts don't collide on the dedupe key.
        $this->ok($this->fixtureFile(), $bob);
        $this->assertSame($mine[0] + 1, $this->rows('tsm_sales', $bob));
        $this->assertSame($mine[0], $this->rows('tsm_sales'));
    }

    public function test_an_older_file_does_not_overwrite_a_newer_inventory_snapshot(): void
    {
        $new = TsmFile::make(inventory: ['i:100' => 50]);
        $old = TsmFile::make(inventory: ['i:100' => 7, 'i:101' => 3]);

        $this->assertTrue($this->ok($new, mtime: TsmFile::T0 + 1000)->counts['inventory']['applied']);
        $this->assertFalse($this->ok($old, mtime: TsmFile::T0)->counts['inventory']['applied']);

        $this->assertSame([100 => 50], DB::table('inventory')->where('user_id', $this->user->id)->pluck('qty', 'item_id')->all());

        $this->assertTrue($this->ok($old, mtime: TsmFile::T0 + 2000)->counts['inventory']['applied']);
        $this->assertSame([100 => 7, 101 => 3], DB::table('inventory')->where('user_id', $this->user->id)->orderBy('item_id')->pluck('qty', 'item_id')->all());
    }

    public function test_a_file_without_inventory_does_not_wipe_the_snapshot(): void
    {
        $this->ok(TsmFile::make(inventory: ['i:100' => 50]));
        $this->ok(TsmFile::make(sales: [['i:100', 1, 100, TsmFile::T0, 'Auction']]));

        $this->assertSame(1, $this->rows('inventory'));
    }

    public function test_variant_inventory_keys_sum_into_one_item(): void
    {
        $this->ok(TsmFile::make(inventory: ['i:100' => 4, 'i:100::1:6710' => 6]));

        $this->assertSame(10, (int) DB::table('inventory')->where('user_id', $this->user->id)->where('item_id', 100)->value('qty'));
    }

    public function test_implausible_file_mtimes_fall_back_to_receive_time(): void
    {
        foreach ([5, time() + 10 * Utc::DAY] as $bad) {
            $this->ok(TsmFile::make(), mtime: $bad);
        }

        $this->assertSame(2, DB::table('uploads')->where('user_id', $this->user->id)->whereNull('file_mtime')->count());
    }

    public function test_item_names_are_the_users_own_for_items_the_upload_references(): void
    {
        $this->seedItem(100, 'Blizzard Name', 'blizzard');
        $this->seedItem(101);

        $file = TsmFile::make(
            sales: [['i:100', 1, 100, TsmFile::T0, 'Auction'], ['i:101', 1, 100, TsmFile::T0, 'Auction']],
            names: ['i:100' => 'Spoofed Name', 'i:101' => "  Good\x01 Name\n", 'i:555' => 'Unreferenced'],
        );

        $this->assertSame(2, $this->ok($file)->counts['names_added']);

        $this->assertSame('Blizzard Name', DB::table('items')->where('id', 100)->value('name'));
        $this->assertNull(DB::table('items')->where('id', 101)->value('name'));
        $this->assertDatabaseMissing('items', ['id' => 555]);
        $this->assertSame([100 => 'Spoofed Name', 101 => 'Good Name'], DB::table('user_item_names')->where('user_id', $this->user->id)
            ->orderBy('item_id')->pluck('name', 'item_id')->all(), 'sanitized, only referenced items, private to the uploader');
    }

    public function test_only_auction_buys_become_candidates_and_pets_and_junk_rows_are_skipped(): void
    {
        $file = TsmFile::make(
            sales: [
                ['i:100', 1, 100, TsmFile::T0, 'Auction'],
                ['p:2843:1:3', 1, 100, TsmFile::T0, 'Auction'],
                ['i:100', 0, 100, TsmFile::T0, 'Auction'],
                ['i:100', 1, 100, 5, 'Auction'],
                ['i:100', 1, 100, TsmFile::T0, 'Bad Source!'],
            ],
            buys: [
                ['i:100', 10, 50, TsmFile::T0, 'Auction'],
                ['i:100', 10, 50, TsmFile::T0, 'Vendor'],
            ],
        );

        $upload = $this->ok($file);

        $this->assertSame(1, $this->rows('tsm_sales'));
        $this->assertSame(1, $this->rows('tsm_buy_candidates'));
        $this->assertSame(500, (int) DB::table('tsm_buy_candidates')->where('user_id', $this->user->id)->value('cost_copper'));
        $this->assertSame(4, $upload->counts['skipped']);
    }

    public function test_a_failed_save_is_retryable_not_a_rejection(): void
    {
        Exceptions::fake();
        Schema::drop('tsm_sales');

        $upload = $this->ingest(TsmFile::make(sales: [['i:100', 1, 100, TsmFile::T0, 'Auction']]));

        $this->assertSame(Upload::STATUS_FAILED, $upload->status);
        $this->assertTrue($upload->retryable);
        Exceptions::assertReported(QueryException::class);
    }
}
