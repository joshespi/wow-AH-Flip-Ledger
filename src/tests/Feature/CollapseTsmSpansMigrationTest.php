<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TsmSpan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class CollapseTsmSpansMigrationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsUserRows;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_21_000002_collapse_tsm_spans.php'))->up();
    }

    private function span(User $u, string $account, string $from, string $to, string $game = 'retail'): void
    {
        DB::table('tsm_spans')->insert(['user_id' => $u->id, 'game' => $game, 'account' => $account, 'from' => $from, 'to' => $to]);
    }

    public function test_per_account_rows_collapse_to_one_rebuilt_row(): void
    {
        $u = User::factory()->create();
        $other = User::factory()->create();
        $this->span($u, 'acct-a', '2026-01-01 00:00:00', '2026-01-10 00:00:00');
        $this->span($u, 'acct-b', '2026-03-01 00:00:00', '2026-03-10 00:00:00');
        $this->seedSale($u, 1, 1, 100, '2026-01-02 00:00:00');
        $this->seedSale($u, 1, 1, 100, '2026-03-05 00:00:00');
        // Already one unnamed row: left alone, even though its rows differ.
        $this->span($other, TsmSpan::UNKNOWN, '2026-05-01 00:00:00', '2026-05-09 00:00:00');

        $this->migrate();

        $rows = DB::table('tsm_spans')->ownedBy($u)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(TsmSpan::UNKNOWN, $rows[0]->account);
        $this->assertSame(['2026-01-02 00:00:00', '2026-03-05 00:00:00'], TsmSpan::get($u, 'retail'));
        $this->assertSame(['2026-05-01 00:00:00', '2026-05-09 00:00:00'], TsmSpan::get($other, 'retail'));
    }

    public function test_a_game_without_tsm_rows_loses_its_spans(): void
    {
        $u = User::factory()->create();
        $this->span($u, 'acct-a', '2026-01-01 00:00:00', '2026-01-10 00:00:00', 'forever');
        $this->span($u, 'acct-b', '2026-02-01 00:00:00', '2026-02-10 00:00:00', 'forever');

        $this->migrate();

        $this->assertNull(TsmSpan::get($u, 'forever'));
    }
}
