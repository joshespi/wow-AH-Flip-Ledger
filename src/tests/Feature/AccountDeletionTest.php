<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\IngestService;
use App\Support\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use Fixtures, RefreshDatabase;

    private const USER_TABLES = ['uploads', 'tsm_sales', 'tsm_expired', 'tsm_cancelled', 'tsm_buy_candidates', 'inventory'];

    public function test_deleting_an_account_removes_its_data_but_not_other_users(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        foreach ([$alice, $bob] as $user) {
            app(IngestService::class)->ingest($user, $this->fixture('tsm/TradeSkillMaster.lua'), null, game: Game::RETAIL);
        }

        $bobRows = array_map(fn ($t) => DB::table($t)->where('user_id', $bob->id)->count(), self::USER_TABLES);
        $this->assertGreaterThan(0, min($bobRows));

        $this->actingAs($alice)->delete('/profile', ['password' => 'password'])->assertRedirect('/');

        $this->assertNull(User::find($alice->id));

        foreach (self::USER_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $alice->id)->count(), $table);
        }

        $this->assertSame($bobRows, array_map(fn ($t) => DB::table($t)->where('user_id', $bob->id)->count(), self::USER_TABLES));
    }
}
