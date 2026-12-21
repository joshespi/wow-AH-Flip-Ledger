<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Services\AddonFeedService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** uploads.origin: set by ingest, read by the feed's saved_at, backfilled for old rows. */
class UploadOriginTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;
    use SeedsUserRows;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function savedAt(): ?int
    {
        return app(AddonFeedService::class)->forUser($this->user->fresh(), Game::RETAIL)['saved_at'];
    }

    public function test_ingest_stores_the_files_origin(): void
    {
        $addon = $this->addon([AddonFile::sale(self::T + 100, 238371, 1, 5000)]);
        $tsm = $this->tsm([['i:238371', 1, 100, self::T + 5000, 'Auction']], self::T + 20 * self::DAY);

        $this->assertSame('addon', $addon->origin);
        $this->assertSame('tsm', $tsm->origin);
    }

    public function test_saved_at_reads_the_column_not_the_counts(): void
    {
        // No covered_by_tsm in counts: only the column says addon.
        $this->seedUpload($this->user, extra: ['origin' => 'addon', 'file_mtime' => Utc::sql(self::T + 5 * self::DAY), 'counts' => ['sales' => ['new' => 1]]]);
        // Has covered_by_tsm but the column says tsm: ignored.
        $this->seedUpload($this->user, extra: ['origin' => 'tsm', 'file_mtime' => Utc::sql(self::T + 9 * self::DAY), 'counts' => ['covered_by_tsm' => 0]]);

        $this->assertSame(self::T + 5 * self::DAY, $this->savedAt());
    }

    public function test_the_migration_backfills_origin_from_the_counts(): void
    {
        $addon = $this->seedUpload($this->user, extra: ['counts' => ['covered_by_tsm' => 0]]);
        $tsm = $this->seedUpload($this->user, extra: ['counts' => ['sales' => ['new' => 2]]]);
        $failed = $this->seedUpload($this->user, Upload::STATUS_FAILED, ['counts' => ['covered_by_tsm' => 0]]);
        $bare = $this->seedUpload($this->user);

        $migration = require database_path('migrations/2026_12_21_000003_add_origin_to_uploads.php');
        $migration->down();
        $migration->up();

        $origin = fn (Upload $u) => DB::table('uploads')->where('id', $u->id)->value('origin');
        $this->assertSame('addon', $origin($addon));
        $this->assertSame('tsm', $origin($tsm));
        $this->assertNull($origin($failed));
        $this->assertNull($origin($bare));
    }
}
