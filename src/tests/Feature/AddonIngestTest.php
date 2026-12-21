<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\IngestService;
use App\Services\ReconcileService;
use App\Services\UploadService;
use App\Support\Game;
use App\Support\TsmSpan;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsMarketData;
use Tests\Support\TsmFile;
use Tests\TestCase;

class AddonIngestTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;
    use SeedsMarketData;

    private const ITEM = 238371;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_an_addon_file_alone_fills_the_ledger_tables(): void
    {
        $upload = $this->addon([
            AddonFile::buy(self::T, 238371, 200, 8000001),
            AddonFile::sale(self::T + 100, 238371, 50, 2000000),
            'expired|'.(self::T + 200).'|Area52|238371|120',
            'cancelled|'.(self::T + 300).'|Area52|238371|15',
        ], ['238371:132']);

        $this->assertSame('ok', $upload->status);
        $this->assertSame(1, $upload->counts['sales']['new']);
        $this->assertSame(0, $upload->counts['covered_by_tsm']);

        $sale = DB::table('tsm_sales')->where('user_id', $this->user->id)->first();
        $this->assertSame('addon', $sale->origin);
        $this->assertSame(38000, (int) $sale->unit_price_copper);
        $this->assertSame(Utc::sql(self::T + 100), $sale->sold_at);

        $buy = DB::table('tsm_buy_candidates')->where('user_id', $this->user->id)->first();
        $this->assertSame(8000001, (int) $buy->cost_copper, 'the exact total, not qty x floor(unit)');
        $this->assertSame(ReconcileService::PENDING, $buy->status, 'buys still wait in Reconcile');
        $this->assertSame('addon', $buy->origin);

        $this->assertSame(1, $this->rowsOf('tsm_expired', 'addon'));
        $this->assertSame(1, $this->rowsOf('tsm_cancelled', 'addon'));
        $this->assertSame(132, (int) DB::table('inventory')->where('user_id', $this->user->id)->where('item_id', self::ITEM)->value('qty'));
        $this->assertNull($this->span());
    }

    public function test_reuploading_the_same_addon_file_adds_nothing(): void
    {
        $events = [AddonFile::sale(self::T, 238371, 50, 2000000), AddonFile::buy(self::T, 238371, 10, 5000)];
        $this->addon($events);
        $again = $this->addon($events);

        $this->assertSame(0, $again->counts['sales']['new']);
        $this->assertSame(0, $again->counts['buy_candidates']['new']);
        $this->assertSame(1, $this->rowsOf('tsm_sales'));
    }

    public function test_two_identical_addon_sales_keep_distinct_rows(): void
    {
        $sale = AddonFile::sale(self::T, 238371, 50, 2000000);
        $this->addon([$sale, $sale]);

        $this->assertSame(2, $this->rowsOf('tsm_sales'));
    }

    public function test_addon_rows_inside_the_span_tsm_covers_are_not_stored(): void
    {
        $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']]);

        $upload = $this->addon([
            AddonFile::sale(self::T + 1000, 238371, 10, 450000),
            AddonFile::sale(self::T + 30 * self::DAY, 238371, 5, 250000),
        ], last: self::T + 31 * self::DAY);

        $this->assertSame(1, $upload->counts['covered_by_tsm'], 'the sale inside TSM span');
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'tsm'));
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'addon'), 'the sale after TSM stopped');
        $this->assertSame(Utc::sql(self::T + 30 * self::DAY), DB::table('tsm_sales')->where('origin', 'addon')->value('sold_at'));
    }

    public function test_a_tsm_upload_removes_addon_rows_it_now_covers(): void
    {
        $this->addon([
            AddonFile::sale(self::T + 1000, 238371, 10, 450000),
            AddonFile::sale(self::T + 30 * self::DAY, 238371, 5, 250000),
            AddonFile::buy(self::T + 1000, 238371, 10, 400000),
        ]);
        $this->assertSame(2, $this->rowsOf('tsm_sales', 'addon'));

        $upload = $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']]);

        $this->assertSame(2, $upload->counts['addon_replaced'], 'the sale and the buy inside the span');
        $this->assertSame(0, $this->rowsOf('tsm_buy_candidates', 'addon'));
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'tsm'));
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'addon'), 'the later addon sale stays');
    }

    public function test_an_ignored_addon_buy_passes_the_ignore_to_its_tsm_twin(): void
    {
        $this->addon([AddonFile::buy(self::T + 1000, 238371, 10, 400000), AddonFile::buy(self::T + 2000, 238371, 3, 90000)]);
        $ignored = DB::table('tsm_buy_candidates')->where('qty', 10)->value('id');
        app(ReconcileService::class)->ignore($this->user, (int) $ignored);

        app(IngestService::class)->ingest($this->user, TsmFile::make(buys: [
            ['i:'.self::ITEM, 10, 40000, self::T + 970, 'Auction'],
            ['i:'.self::ITEM, 3, 30000, self::T + 2000, 'Auction'],
        ]), self::T + 20 * self::DAY, game: Game::RETAIL);

        $this->assertSame(0, $this->rowsOf('tsm_buy_candidates', 'addon'));
        $status = DB::table('tsm_buy_candidates')->where('origin', 'tsm')->pluck('status', 'qty');
        $this->assertSame(ReconcileService::IGNORED, $status[10], 'the ignore carries over');
        $this->assertSame(ReconcileService::PENDING, $status[3], 'an undecided buy stays pending');
    }

    public function test_the_span_only_ever_widens(): void
    {
        $this->tsm([['i:'.self::ITEM, 1, 100, self::T + 5000, 'Auction']], self::T + 10 * self::DAY);
        $this->tsm([['i:'.self::ITEM, 1, 100, self::T + 6000, 'Auction']], self::T + 12 * self::DAY);
        // An older file arriving late must not shrink it.
        $this->tsm([['i:'.self::ITEM, 1, 100, self::T + 5000, 'Auction']], self::T + 9 * self::DAY);

        $this->assertSame([Utc::sql(self::T + 5000), Utc::sql(self::T + 12 * self::DAY)], $this->span());
    }

    public function test_tsm_rows_are_still_idempotent_and_marked_tsm(): void
    {
        $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']]);
        $again = $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']]);

        $this->assertSame(0, $again->counts['sales']['new']);
        $this->assertSame('tsm', DB::table('tsm_sales')->value('origin'));
    }

    public function test_the_newer_inventory_snapshot_wins_whatever_its_source(): void
    {
        $this->tsm([], self::T + 5 * self::DAY, ['i:'.self::ITEM => 10]);
        $this->addon([], ['238371:99'], self::T + 8 * self::DAY);

        $this->assertSame(99, (int) DB::table('inventory')->where('user_id', $this->user->id)->value('qty'));

        // An older addon save does not roll it back.
        $this->addon([], ['238371:1'], self::T + 6 * self::DAY);
        $this->assertSame(99, (int) DB::table('inventory')->where('user_id', $this->user->id)->value('qty'));
    }

    public function test_an_addon_snapshot_updates_only_the_items_it_saw(): void
    {
        $this->tsm([], self::T + 5 * self::DAY, ['i:'.self::ITEM => 10, 'i:777' => 4]);
        $this->addon([], ['238371:99'], self::T + 8 * self::DAY);

        $qty = fn (int $id) => (int) DB::table('inventory')->where('user_id', $this->user->id)->where('item_id', $id)->value('qty');
        $this->assertSame(99, $qty(self::ITEM));
        $this->assertSame(4, $qty(777), 'a partial addon scan does not drop what TSM counted');

        // A TSM file is a full count and replaces everything.
        $this->tsm([], self::T + 9 * self::DAY, ['i:'.self::ITEM => 1]);
        $this->assertSame(1, $qty(self::ITEM));
        $this->assertSame(0, $qty(777));
    }

    public function test_a_tsm_file_without_a_file_time_ends_the_span_at_its_last_row(): void
    {
        $this->addon([AddonFile::sale(self::T + 30 * self::DAY, 238371, 5, 250000)]);

        $upload = $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']], null);

        $this->assertSame(0, $upload->counts['addon_replaced'], '"received now" must not cover the later addon sale');
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'addon'));
        $this->assertSame(Utc::sql(self::T + 1000), $this->span()[1]);
    }

    public function test_undoing_a_tsm_upload_keeps_the_span_older_tsm_rows_cover(): void
    {
        $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']], self::T + 5 * self::DAY);
        $newer = $this->tsm([
            ['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction'],
            ['i:'.self::ITEM, 2, 41000, self::T + 6 * self::DAY, 'Auction'],
        ], self::T + 7 * self::DAY);

        app(UploadService::class)->undo($this->user, $newer->id, true);

        $this->assertSame([Utc::sql(self::T + 1000), Utc::sql(self::T + 1000)], $this->span());

        // The same sale from the addon is still TSM's: not counted twice.
        $this->addon([AddonFile::sale(self::T + 1000, 238371, 10, 450000)]);
        $this->assertSame(0, $this->rowsOf('tsm_sales', 'addon'));
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'tsm'));
    }

    public function test_undoing_a_tsm_upload_lets_the_addon_rows_it_removed_come_back(): void
    {
        $this->addon([AddonFile::sale(self::T + 30 * self::DAY, 238371, 5, 250000)]);
        $tsm = $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']], self::T + 40 * self::DAY);
        $this->assertSame(0, $this->rowsOf('tsm_sales', 'addon'));

        app(UploadService::class)->undo($this->user, $tsm->id, false);
        $this->assertNull($this->span());

        $this->addon([AddonFile::sale(self::T + 30 * self::DAY, 238371, 5, 250000)]);
        $this->assertSame(1, $this->rowsOf('tsm_sales', 'addon'));
    }

    /** Gives an upload's rows, and the unknown-account span, a WoW account as the removed uploader did. */
    private function asLegacyAccount(Upload $upload, string $account): Upload
    {
        foreach (array_keys(IngestService::LOG_TABLES) as $table) {
            DB::table($table)->where('upload_id', $upload->id)->update(['account' => $account]);
        }
        DB::table('tsm_spans')->ownedBy($this->user)->where('account', TsmSpan::UNKNOWN)->update(['account' => $account]);

        return $upload;
    }

    public function test_a_new_upload_matches_every_legacy_account(): void
    {
        $sale = AddonFile::sale(self::T + 1000, 238371, 10, 450000);
        $this->asLegacyAccount($this->addon([$sale]), 'acct-aaaaaa');
        $this->asLegacyAccount($this->addon([$sale.'0']), 'acct-bbbbbb');

        // A TSM upload (no account) replaces every account's addon rows inside it.
        $upload = $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']]);

        $this->assertSame(2, $upload->counts['addon_replaced']);
        $this->assertSame(0, $this->rowsOf('tsm_sales', 'addon'));
        $this->assertNotNull($this->span());
        $this->assertSame(1, $this->addon([$sale])->counts['covered_by_tsm']);
    }

    public function test_a_legacy_accounts_span_covers_every_accounts_addon_rows(): void
    {
        $this->asLegacyAccount($this->tsm([['i:'.self::ITEM, 1, 100, self::T + 35 * self::DAY, 'Auction']], self::T + 36 * self::DAY), 'acct-cccccc');

        $this->assertNotNull($this->span(), 'spans are read whatever their account');
        $this->assertSame(1, $this->addon([AddonFile::sale(self::T + 35 * self::DAY, 238371, 1, 45000)])->counts['covered_by_tsm']);

        // A legacy addon row of another account inside that span goes when TSM widens over it.
        $this->asLegacyAccount($this->addon([AddonFile::sale(self::T + 2 * self::DAY, 238371, 1, 45000)]), 'acct-dddddd');
        $upload = $this->tsm([['i:'.self::ITEM, 1, 100, self::T + 2 * self::DAY, 'Auction']], self::T + 3 * self::DAY);
        $this->assertSame(1, $upload->counts['addon_replaced']);
        $this->assertSame(0, $this->rowsOf('tsm_sales', 'addon'));
    }

    public function test_legacy_spans_of_different_accounts_are_read_together(): void
    {
        // Old rows: two accounts' disjoint spans.
        DB::table('tsm_spans')->insert([
            ['user_id' => $this->user->id, 'game' => 'retail', 'account' => 'acct-aaaaaa', 'from' => Utc::sql(self::T + 1000), 'to' => Utc::sql(self::T + 2000)],
            ['user_id' => $this->user->id, 'game' => 'retail', 'account' => 'acct-bbbbbb', 'from' => Utc::sql(self::T + 5 * self::DAY), 'to' => Utc::sql(self::T + 6 * self::DAY)],
        ]);

        $this->assertSame([Utc::sql(self::T + 1000), Utc::sql(self::T + 6 * self::DAY)], $this->span());
        $this->assertSame(1, $this->addon([AddonFile::sale(self::T + 1500, 238371, 1, 45000)])->counts['covered_by_tsm'], 'in the first span');
        $this->assertSame(1, $this->addon([AddonFile::sale(self::T + 5 * self::DAY + 5, 238371, 1, 45000)])->counts['covered_by_tsm'], 'in the second span');
        $this->assertSame(0, $this->addon([AddonFile::sale(self::T + 3 * self::DAY, 238371, 1, 45000)])->counts['covered_by_tsm'], 'the gap stays uncovered');
    }

    public function test_undo_rebuilds_one_span_from_the_tsm_rows_left(): void
    {
        $this->asLegacyAccount($this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']], self::T + 5 * self::DAY), 'acct-aaaaaa');
        $b = $this->tsm([['i:'.self::ITEM, 3, 41000, self::T + 2 * self::DAY, 'Auction']], self::T + 6 * self::DAY);

        app(UploadService::class)->undo($this->user, $b->id, false);

        $this->assertSame([Utc::sql(self::T + 1000), Utc::sql(self::T + 1000)], $this->span());
        $this->assertSame(1, DB::table('tsm_spans')->where('user_id', $this->user->id)->count());
    }

    public function test_accented_realms_are_stored(): void
    {
        $upload = $this->addon([AddonFile::sale(self::T, self::ITEM, 1, 45000, realm: 'Aggra (Português)')]);

        $this->assertSame(1, $upload->counts['sales']['new']);
        $this->assertSame(0, $upload->counts['no_realm']);
        $this->assertSame('Aggra (Português)', DB::table('tsm_sales')->where('user_id', $this->user->id)->value('realm'));
    }

    public function test_an_addon_snapshot_drops_items_it_counted_before_and_no_longer_lists(): void
    {
        $this->tsm([], self::T + 5 * self::DAY, ['i:777' => 4]);
        $this->addon([], ['238371:5', '888:2'], self::T + 8 * self::DAY);
        $this->addon([], ['238371:5'], self::T + 9 * self::DAY);

        $held = DB::table('inventory')->where('user_id', $this->user->id)->orderBy('item_id')->pluck('qty', 'item_id')->map(fn ($q) => (int) $q)->all();
        $this->assertSame([777 => 4, self::ITEM => 5], $held, '888 sold out; 777 was only ever counted by TSM');
    }

    public function test_records_without_a_realm_are_counted_and_reported(): void
    {
        $upload = $this->addon([
            AddonFile::sale(self::T, self::ITEM, 1, 45000),
            AddonFile::sale(self::T + 1, self::ITEM, 1, 45000, realm: ''),
            'expired|'.(self::T + 2).'||'.self::ITEM.'|1',
        ]);

        $this->assertSame(1, $upload->counts['sales']['new']);
        $this->assertSame(2, $upload->counts['no_realm']);
        $this->assertStringContainsString('2 records had no realm', Upload::summary($upload->counts));
        $this->assertStringNotContainsString('no realm', Upload::summary($this->addon([AddonFile::sale(self::T + 5, self::ITEM, 1, 45000)])->counts));
    }

    public function test_records_with_an_unreadable_realm_are_counted_apart_from_missing_ones(): void
    {
        $upload = $this->addon([
            AddonFile::sale(self::T, self::ITEM, 1, 45000, realm: 'Bad<Realm>'),
            'expired|'.(self::T + 2).'||'.self::ITEM.'|1',
        ]);

        $this->assertSame(1, $upload->counts['no_realm']);
        $this->assertSame(1, $upload->counts['bad_realm']);
        $summary = Upload::summary($upload->counts);
        $this->assertStringContainsString('1 records had no realm', $summary);
        $this->assertStringContainsString('1 records had an unreadable realm name', $summary);
    }

    public function test_a_waiting_sale_gets_its_id_from_a_unique_catalog_name(): void
    {
        $this->seedItem(111, 'Void-Tempered Hide', 'blizzard');
        $this->seedItem(222, 'Tiered Thing', 'blizzard');
        $this->seedItem(223, 'Tiered Thing', 'blizzard');

        $upload = app(IngestService::class)->ingest($this->user, AddonFile::make([], [], unresolved: [
            'sale|'.self::T.'|Whisperwind|Void-Tempered Hide|2|166000|8300',
            'sale|'.(self::T + 1).'|Whisperwind|void-tempered hide|1|1000|50',
            'sale|'.self::T.'|Whisperwind|Tiered Thing|1|1000|50',
            'sale|'.self::T.'|Whisperwind|Nobody Knows|1|1000|50',
        ]), null, game: Game::RETAIL);

        $this->assertSame(2, $upload->counts['sales']['new']);
        $this->assertSame(2, $upload->counts['skipped'], 'a shared name and an unknown name are not guessed');
        $this->assertSame(2, DB::table('tsm_sales')->where('user_id', $this->user->id)->where('item_id', 111)->count());

        // The same sale arriving later with its id (resolved in game) is the same row.
        $again = app(IngestService::class)->ingest($this->user, AddonFile::make([
            'sale|'.self::T.'|Whisperwind|111|2|166000|8300',
        ]), null, game: Game::RETAIL);
        $this->assertSame(0, $again->counts['sales']['new']);
    }

    public function test_a_file_with_no_valid_records_is_empty_and_garbage_fails(): void
    {
        $empty = app(IngestService::class)->ingest($this->user, "WowFlipLedgerDB = {\n\t[\"events\"] = {\n\t\t\"x\",\n\t},\n}\n", null, game: Game::RETAIL);

        $this->assertSame('ok', $empty->status);
        $this->assertSame(0, $this->rowsOf('tsm_sales'));

        $this->assertSame('failed', app(IngestService::class)->ingest($this->user, 'garbage', null, game: Game::RETAIL)->status);
    }

    public function test_lost_deposits_are_stored_once_and_survive_a_tsm_upload_over_the_same_time(): void
    {
        $events = ['deposit|'.(self::T + 1000).'|Area52|238371|60|1200', 'deposit|'.(self::T + 1000).'|Area52|238371|60|1200'];
        $first = $this->addon($events);

        $this->assertSame(2, $first->counts['deposits']['new'], 'two identical records both count');
        $this->assertSame(2, $this->rowsOf('ah_deposits', 'addon'));
        $this->assertSame(0, $this->addon($events)->counts['deposits']['new'], 'a re-upload adds nothing');

        // TSM covers that time now, but it has no deposits: they must not be treated as addon rows it replaces.
        $this->tsm([['i:'.self::ITEM, 10, 41000, self::T + 1000, 'Auction']]);
        $this->assertSame(2, $this->rowsOf('ah_deposits'));
    }

    public function test_undoing_an_upload_removes_its_deposits(): void
    {
        $upload = $this->addon(['deposit|'.self::T.'|Area52|238371|60|1200']);

        app(UploadService::class)->undo($this->user, $upload->id, false);

        $this->assertSame(0, $this->rowsOf('ah_deposits'));
    }
}
