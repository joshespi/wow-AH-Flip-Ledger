<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecordActivityTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function days(User $user): array
    {
        return DB::table('user_activity_days')->where('user_id', $user->id)->pluck('day')->map(fn ($d) => substr($d, 0, 10))->all();
    }

    public function test_web_requests_record_the_utc_day_once(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard');
        $this->actingAs($user)->get('/settings');

        $this->assertSame([Utc::day()], $this->days($user));
    }

    public function test_a_session_writes_once_per_user_and_day(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard');
        DB::table('user_activity_days')->delete();

        // Same session, same day: the session flag skips the write.
        $this->actingAs($user)->get('/settings');
        $this->assertSame([], $this->days($user));

        // Another user in the same session is noted.
        $other = User::factory()->create();
        $this->actingAs($other)->get('/dashboard');
        $this->assertSame([Utc::day()], $this->days($other));
    }

    public function test_guests_the_demo_and_impersonation_are_not_recorded(): void
    {
        $this->get('/about')->assertOk();
        $this->assertSame(0, DB::table('user_activity_days')->count());

        $demo = User::factory()->create(['is_demo' => true]);
        $this->actingAs($demo)->get('/dashboard');
        $this->assertSame([], $this->days($demo));

        $admin = User::factory()->admin()->create();
        $alice = User::factory()->create();
        $this->actingAs($admin)->post(route('admin.impersonate', $alice->id));
        $this->get('/dashboard');

        $this->assertSame([], $this->days($alice));
    }

    public function test_rows_go_with_the_user_and_old_ones_are_pruned(): void
    {
        $user = User::factory()->create();
        DB::table('user_activity_days')->insert([
            ['user_id' => $user->id, 'day' => Utc::day(time() - 91 * 86400)],
            ['user_id' => $user->id, 'day' => Utc::day(time() - 89 * 86400)],
        ]);

        $this->artisan('stats:prune')->assertSuccessful();

        $this->assertCount(1, $this->days($user));

        $user->delete();
        $this->assertSame(0, DB::table('user_activity_days')->count());
    }
}
