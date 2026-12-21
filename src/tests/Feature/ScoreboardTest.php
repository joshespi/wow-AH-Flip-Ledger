<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PositionsService;
use App\Services\ScoreboardService;
use App\Services\TradesService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\LoadsLedgerFixture;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class ScoreboardTest extends TestCase
{
    use LoadsLedgerFixture;
    use RefreshDatabase;
    use SeedsUserRows;

    private function join(User $user, string $nick = 'Flipper One'): void
    {
        $user->forceFill(['scoreboard_opt_in' => true, 'scoreboard_nickname' => $nick])->save();
    }

    private function save(User $user, array $data)
    {
        return $this->actingAs($user)->from('/profile')->patch('/profile/scoreboard', $data);
    }

    public function test_opt_in_needs_a_valid_unique_nickname(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->join($other, 'Taken Name');

        $this->save($user, ['scoreboard_opt_in' => 1])->assertSessionHasErrors('scoreboard_nickname');
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'ab'])->assertSessionHasErrors('scoreboard_nickname');
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => str_repeat('a', 25)])->assertSessionHasErrors('scoreboard_nickname');
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'bad<tag>'])->assertSessionHasErrors('scoreboard_nickname');
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'TAKEN name'])->assertSessionHasErrors('scoreboard_nickname');
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'Ad.min'])->assertSessionHasErrors('scoreboard_nickname');
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'DEMO'])->assertSessionHasErrors('scoreboard_nickname');
        $this->assertFalse($user->fresh()->scoreboard_opt_in);

        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => '  Gold_Goblin-7  '])->assertSessionHasNoErrors()->assertRedirect('/profile');
        $this->assertTrue($user->fresh()->scoreboard_opt_in);
        $this->assertSame('Gold_Goblin-7', $user->fresh()->scoreboard_nickname);

        // Keeping your own nickname (different case) is not a clash.
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'gold_goblin-7'])->assertSessionHasNoErrors();
    }

    public function test_the_form_needs_a_verified_account_and_never_the_demo(): void
    {
        $this->actingAs(User::factory()->unverified()->create())
            ->patch('/profile/scoreboard', ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'Nope Nope'])
            ->assertRedirect(route('verification.notice'));

        $demo = User::factory()->create(['is_demo' => true]);
        $this->actingAs($demo)->patch('/profile/scoreboard', ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'Demo Guy']);
        $this->assertFalse($demo->fresh()->scoreboard_opt_in);
        $this->get('/profile')->assertOk();
    }

    public function test_opting_in_builds_entries_that_match_the_portfolio(): void
    {
        $user = $this->fixtureUser();
        // Not an auction sale: the ledger skips it, so the board must too.
        DB::table('tsm_sales')->insert([
            'user_id' => $user->id, 'game' => 'retail', 'realm' => 'R', 'item_id' => 100, 'qty' => 7, 'unit_price_copper' => 999_999,
            'sold_at' => now()->subHour()->format('Y-m-d H:i:s'), 'source' => 'Vendor', 'dedupe_key' => sha1('scoreboard vendor sale'),
        ]);
        $this->save($user, ['scoreboard_opt_in' => 1, 'scoreboard_nickname' => 'Flipper One'])->assertSessionHasNoErrors();

        $portfolio = app(PositionsService::class)->forUser($user, game: Game::RETAIL);
        $all = DB::table('scoreboard_entries')->where('user_id', $user->id)->where('game', 'retail')->where('period', 'all')->first();
        $auction = DB::table('tsm_sales')->where('user_id', $user->id)->where('source', 'Auction');

        $this->assertSame($portfolio->summary['realized'], (int) $all->pnl_copper);
        $this->assertSame(count($portfolio->realizedEvents), (int) $all->flips);
        $this->assertSame((int) (clone $auction)->selectRaw('sum(qty * unit_price_copper) as s')->value('s'), (int) $all->sales_copper);
        $this->assertSame((int) (clone $auction)->sum('qty'), (int) $all->units);
        $this->assertSame(3, DB::table('scoreboard_entries')->where('user_id', $user->id)->count());

        $rows = app(ScoreboardService::class)->board('retail', 'all', 'pnl');
        $this->assertSame('Flipper One', $rows[0]['nickname']);
        $this->assertSame(1, $rows[0]['rank']);
    }

    public function test_a_non_auction_sale_adds_no_sales_or_units(): void
    {
        $user = $this->utcUser();
        $this->seedBuy($user, 100, 10, 500, time() - 7200);
        $this->seedSale($user, 100, 4, 100, time() - 3600);
        $this->seedSale($user, 100, 3, 999_999, time() - 1800, source: 'Vendor');
        $this->seedSale($user, 100, 2, 999_999, time() - 900, source: 'Mail');
        $this->join($user);

        app(ScoreboardService::class)->rebuildFor($user, time());

        $row = DB::table('scoreboard_entries')->where(['user_id' => $user->id, 'game' => 'retail', 'period' => 'all'])->first();
        $this->assertSame(4, (int) $row->units);
        $this->assertSame(4 * 100, (int) $row->sales_copper);
    }

    public function test_a_writeoff_is_not_a_flip(): void
    {
        $user = $this->utcUser();
        $this->seedBuy($user, 100, 10, 500, time() - 7200);
        $this->seedSale($user, 100, 4, 100, time() - 3600);
        app(TradesService::class)->correctHeld($user, 100, 0, 'writeoff', null, game: Game::RETAIL);
        $this->join($user);

        app(ScoreboardService::class)->rebuildFor($user, time());

        $this->assertCount(2, app(PositionsService::class)->realizedEvents($user, Game::RETAIL), 'the sale and the writeoff both book P/L');
        $row = DB::table('scoreboard_entries')->where(['user_id' => $user->id, 'game' => 'retail', 'period' => 'all'])->first();
        $this->assertSame(1, (int) $row->flips);
    }

    public function test_the_seven_day_window_is_anchored_at_now(): void
    {
        $user = $this->fixtureUser();
        $events = app(PositionsService::class)->forUser($user, game: Game::RETAIL)->realizedEvents;
        $this->assertNotEmpty($events);
        $last = max(array_column($events, 0));
        $this->join($user);

        $board = app(ScoreboardService::class);
        $board->rebuildFor($user, $last + 3600);
        $in7 = array_filter($events, fn ($e) => $e[0] >= $last + 3600 - 7 * 86400);
        $row = DB::table('scoreboard_entries')->where(['user_id' => $user->id, 'period' => '7d'])->first();
        $this->assertSame(array_sum(array_column($in7, 1)), (int) $row->pnl_copper);
        $this->assertSame(count($in7), (int) $row->flips);

        // Far in the future the 7 day window is empty, all time is not.
        $board->rebuildFor($user, $last + 100 * 86400);
        $this->assertSame(0, (int) DB::table('scoreboard_entries')->where(['user_id' => $user->id, 'period' => '7d'])->value('units'));
        $this->assertSame([], $board->board('retail', '7d', 'pnl'));
    }

    public function test_opting_out_hides_at_once_and_deletes_rows(): void
    {
        $user = $this->fixtureUser();
        $this->join($user);
        app(ScoreboardService::class)->rebuildFor($user);
        $this->assertNotEmpty(app(ScoreboardService::class)->board('retail', 'all', 'pnl'));

        // Read-time filter: hidden even if the rows are still there.
        $user->forceFill(['scoreboard_opt_in' => false])->save();
        $this->assertSame([], app(ScoreboardService::class)->board('retail', 'all', 'pnl'));

        $this->join($user);
        $this->save($user, ['scoreboard_opt_in' => 0, 'scoreboard_nickname' => 'Flipper One']);
        $this->assertFalse($user->fresh()->scoreboard_opt_in);
        $this->assertSame(0, DB::table('scoreboard_entries')->where('user_id', $user->id)->count());
    }

    public function test_page_shows_the_nickname_only_and_never_the_demo(): void
    {
        $user = $this->fixtureUser(attributes: ['name' => 'Real Personname', 'email' => 'real@example.com']);
        $this->join($user);
        // Flagged demo after loading, like demo:seed: the services refuse a read-only user.
        $demo = $this->fixtureUser(attributes: ['name' => 'Demo Person', 'email' => 'demo@example.com']);
        $demo->forceFill(['is_demo' => true, 'scoreboard_opt_in' => true, 'scoreboard_nickname' => 'Demo Nick'])->save();
        $nobody = $this->fixtureUser(attributes: ['name' => 'Private Person']);
        $svc = app(ScoreboardService::class);
        $svc->rebuildFor($user);
        $svc->rebuildFor($demo);
        $svc->rebuildFor($nobody);

        $html = $this->get('/scoreboard?period=all')->assertOk()->assertSee('Flipper One')->getContent();

        foreach (['Real Personname', 'real@example.com', 'Demo Nick', 'Demo Person', 'Private Person'] as $leak) {
            $this->assertStringNotContainsString($leak, $html);
        }

        $this->actingAs($user)->get('/scoreboard?period=all')->assertSee('you');
    }

    public function test_bad_query_values_fall_back(): void
    {
        $user = $this->fixtureUser();
        $this->join($user);
        app(ScoreboardService::class)->rebuildFor($user, time());

        $this->get('/scoreboard?game=nope&period=zzz&metric=<script>')->assertOk()->assertDontSee('<script>', false);
        $this->get('/scoreboard?game[]=x&period[]=7d')->assertOk();
    }

    public function test_rebuild_drops_users_who_left_and_skips_the_demo(): void
    {
        $in = $this->fixtureUser();
        $this->join($in);
        $gone = $this->fixtureUser();
        $svc = app(ScoreboardService::class);
        $svc->rebuildFor($gone);
        $this->assertSame(3, DB::table('scoreboard_entries')->where('user_id', $gone->id)->count());

        $this->assertSame(1, $svc->rebuild());
        $this->assertSame(0, DB::table('scoreboard_entries')->where('user_id', $gone->id)->count());
        $this->assertSame(3, DB::table('scoreboard_entries')->where('user_id', $in->id)->count());
        $this->artisan('scoreboard:build')->assertSuccessful();
    }

    private function computedAt(User $user): string
    {
        return (string) DB::table('scoreboard_entries')->where('user_id', $user->id)->min('computed_at');
    }

    public function test_hourly_run_skips_idle_users_and_rebuilds_changed_ones(): void
    {
        $idle = $this->fixtureUser();
        $busy = $this->fixtureUser();
        $this->join($idle, 'Idle One');
        $this->join($busy, 'Busy One');
        $svc = app(ScoreboardService::class);
        $old = time() + 3600;
        $svc->rebuildFor($idle, $old);
        $svc->rebuildFor($busy, $old);
        $stamp = $this->computedAt($idle);

        // Nothing changed since the build (computed_at is ahead of every row).
        $this->assertSame(0, $svc->rebuild(time() + 7200));
        $this->assertSame($stamp, $this->computedAt($idle));

        // A newer trade rebuilds that user only.
        DB::table('trades')->where('user_id', $busy->id)->limit(1)->update(['updated_at' => date('Y-m-d H:i:s', time() + 5400)]);
        $this->assertSame(1, $svc->rebuild(time() + 7200));
        $this->assertSame($stamp, $this->computedAt($idle));
        $this->assertNotSame($stamp, $this->computedAt($busy));

        // A newer upload does too.
        $stamp = $this->computedAt($idle);
        DB::table('uploads')->where('user_id', $idle->id)->limit(1)->update(['created_at' => date('Y-m-d H:i:s', time() + 20000)]);
        $this->assertSame(1, $svc->rebuild(time() + 30000));
        $this->assertNotSame($stamp, $this->computedAt($idle));
    }

    public function test_all_rebuilds_everyone_and_users_without_entries_are_built(): void
    {
        $a = $this->fixtureUser();
        $b = $this->fixtureUser();
        $this->join($a, 'Alpha One');
        $this->join($b, 'Bravo One');
        $svc = app(ScoreboardService::class);
        $svc->rebuildFor($a, time() + 3600);

        // b has no entries: built; a is idle.
        $this->assertSame(1, $svc->rebuild(time() + 7200));
        $this->assertSame(0, $svc->rebuild(time() + 7200));
        $this->assertSame(2, $svc->rebuild(time() + 7200, all: true));

        $this->artisan('scoreboard:build', ['--all' => true])->expectsOutput('Rebuilt 2 scoreboard users.')->assertSuccessful();
    }

    public function test_schedule_has_the_hourly_and_the_daily_full_build(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command, 'scoreboard:build'));

        $hourly = $events->first(fn ($e) => ! str_contains($e->command, '--all'));
        $daily = $events->first(fn ($e) => str_contains($e->command, '--all'));
        $this->assertNotNull($hourly);
        $this->assertNotNull($daily);
        $this->assertSame('40 * * * *', $hourly->expression);
        $this->assertSame('5 0 * * *', $daily->expression);
        $this->assertSame('UTC', (string) $daily->timezone);
    }

    public function test_a_delete_marks_the_user_for_the_hourly_run(): void
    {
        $user = $this->fixtureUser();
        $this->join($user);
        $id = $this->seedBuy($user, 990_001, 1, 100, time() - 60);
        $svc = app(ScoreboardService::class);
        $svc->rebuildFor($user, time() + 3600);
        $this->assertSame(0, $svc->rebuild(time() + 7200));

        // A delete leaves no newer row behind; without markStale() only the daily --all run would see it.
        app(TradesService::class)->delete($user, $id);

        $this->artisan('scoreboard:build')->expectsOutput('Rebuilt 1 scoreboard users.')->assertSuccessful();
        $this->assertSame(0, $svc->rebuild(time() + 7200));
    }

    public function test_page_never_shows_the_epoch_a_delete_left_as_updated(): void
    {
        $a = $this->fixtureUser();
        $b = $this->fixtureUser();
        $this->join($a, 'Alpha One');
        $this->join($b, 'Bravo One');
        $svc = app(ScoreboardService::class);
        $svc->rebuildFor($a, Utc::ts('2026-12-01 10:00:00'));
        $svc->rebuildFor($b, Utc::ts('2026-12-01 10:00:00'));
        DB::table('scoreboard_entries')->where('user_id', $a->id)->update(['computed_at' => '2026-12-01 10:00:00']);
        DB::table('scoreboard_entries')->where('user_id', $b->id)->update(['computed_at' => '2026-12-01 09:00:00']);

        // A marked user's rows sort as 1970; the newest real build still wins.
        ScoreboardService::markStale($a);
        $this->get('/scoreboard?period=all')->assertOk()
            ->assertSee('Updated 2026-12-01 09:00')
            ->assertDontSee('1970');

        // Every shown row marked: no "Updated" line at all.
        ScoreboardService::markStale($b);
        $this->get('/scoreboard?period=all')->assertOk()
            ->assertSee('Alpha One')
            ->assertDontSee('Updated')
            ->assertDontSee('1970');

        $this->assertNull(ScoreboardService::updatedAt([]));
        $this->assertSame('2026-12-01 09:00:00', ScoreboardService::updatedAt([
            ['computed_at' => Utc::sql(0)],
            ['computed_at' => '2026-12-01 09:00:00'],
            ['computed_at' => '2026-11-30 23:00:00'],
        ]));
    }

    public function test_mark_stale_without_entries_is_a_no_op(): void
    {
        $user = User::factory()->create();

        ScoreboardService::markStale($user);

        $this->assertFalse(DB::table('scoreboard_entries')->where('user_id', $user->id)->exists());
    }
}
