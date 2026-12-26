<?php

namespace Tests\Feature;

use App\Livewire\Market;
use App\Mail\PriceAlertsMail;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\ScanStatsService;
use App\Services\TradesService;
use App\Services\WatchlistService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\SeedsMarketData;
use Tests\TestCase;

/** The watchlist and price alerts of Forever and Classic: per game, on the user's own scans. */
class GameWatchlistTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;

    private User $user;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        // Mid-hour, so "minutes ago" below stays in a known hour.
        $this->now = intdiv(time(), Utc::HOUR) * Utc::HOUR + 1800;
        $this->travelTo(now()->setTimestamp($this->now));
        Cache::flush();
        Mail::fake();
        $this->seedItem(100, 'Retail Ore');
        $this->user = User::factory()->create(['enabled_games' => 'retail,forever,classic', 'game_view' => Game::FOREVER, 'alerts_enabled' => true]);
        DB::table('user_item_names')->insert(['user_id' => $this->user->id, 'game' => Game::FOREVER, 'item_id' => 100, 'name' => 'Forever Ore']);
    }

    /** A scan of one item, $ago seconds before now. */
    private function scan(int $floor, int $ago = 60, int $item = 100, string $house = 'a', string $game = Game::FOREVER, ?User $user = null): void
    {
        $scans = app(ScanStatsService::class);
        $scans->store($user ?? $this->user, $game, [['time' => (string) ($this->now - $ago), 'item' => (string) $item, 'floor' => (string) $floor,
            'quantity' => '10', 'auctions' => '1', 'realm' => 'Area52', 'house' => $house]], $this->now);
        $scans->recompute($user ?? $this->user, $game);
    }

    private function watch(string $buy, string $game = Game::FOREVER, int $item = 100): WatchlistItem
    {
        $svc = app(WatchlistService::class);

        return $svc->update($this->user, $svc->add($this->user, $item, null, $game)->id, $buy, '', null, null);
    }

    private function later(int $seconds): void
    {
        $this->now += $seconds;
        $this->travelTo(now()->setTimestamp($this->now));
    }

    private function send(string $options = ''): int
    {
        $before = Mail::sent(PriceAlertsMail::class)->count();
        $this->artisan(trim('alerts:send '.$options))->assertSuccessful();

        return Mail::sent(PriceAlertsMail::class)->count() - $before;
    }

    public function test_each_game_has_its_own_list_prices_names_and_order(): void
    {
        $svc = app(WatchlistService::class);
        $this->seedStats([100 => ['floor' => 900]]);
        $this->scan(50);

        foreach ([Game::RETAIL, Game::FOREVER, Game::CLASSIC] as $game) {
            $svc->add($this->user, 100, null, $game);
        }

        $second = $svc->add($this->user, 200, null, Game::FOREVER);
        $svc->move($this->user, $second->id, -1);

        $rows = fn (string $game) => array_map(fn (array $r) => [$r['item_id'], $r['name'], $r['floor']], $svc->rows($this->user, $game));
        $this->assertSame([[100, 'Retail Ore', 900]], $rows(Game::RETAIL));
        $this->assertSame([[200, 'Item #200', null], [100, 'Forever Ore', 50]], $rows(Game::FOREVER));
        $this->assertSame([[100, 'Item #100', null]], $rows(Game::CLASSIC), 'no name or price from another game');
    }

    public function test_the_limit_is_per_game(): void
    {
        DB::table('watchlist_items')->insert(array_map(fn (int $i) => ['user_id' => $this->user->id, 'game' => Game::RETAIL, 'item_id' => 1000 + $i], range(1, WatchlistService::MAX_ITEMS)));

        app(WatchlistService::class)->add($this->user, 100, null, Game::FOREVER);

        $this->expectExceptionMessage('Your watchlist is full');
        app(WatchlistService::class)->add($this->user, 100, null, Game::RETAIL);
    }

    public function test_the_page_uses_the_home_market_and_the_users_own_names(): void
    {
        $this->user->forceFill(['home_markets' => [Game::FOREVER => 'Area52|a']])->save();
        $this->scan(50, 60, house: 'a');
        $this->scan(999, 30, house: 'h');

        Livewire::actingAs($this->user)->test(Market::class)
            ->set('item', 'retail ore')->call('add')->assertHasErrors('add')
            ->set('item', 'forever ore')->call('add')->assertHasNoErrors()
            ->assertSee('Forever Ore')->assertDontSee('Sold / day')
            ->assertSeeHtml('game=forever');
        $this->assertSame(50, app(WatchlistService::class)->rows($this->user, Game::FOREVER)[0]['floor']);

        $this->actingAs($this->user)->get('/market')->assertOk()->assertSee('Prices from')->assertDontSee('Retail only');
        $this->get('/calculator')->assertOk()->assertDontSee('Retail only');
    }

    public function test_a_fresh_scan_alerts_once_with_the_users_own_name(): void
    {
        $this->watch('1s');
        $this->scan(50);

        $this->assertSame(1, $this->send(), 'needs no Blizzard fetch');
        Mail::assertSent(PriceAlertsMail::class, function (PriceAlertsMail $m) {
            $html = $m->render();

            return $m->hasTo($this->user->email) && $m->alerts[0]['name'] === 'Forever Ore'
                && str_contains($html, 'Forever: ') && str_contains($html, route('items.show', ['item' => 100, 'game' => 'forever']));
        });
        $this->assertSame([Game::FOREVER], DB::table('alert_states')->pluck('game')->all());

        $this->assertSame(0, $this->send(), 'the same scan');
        $this->later(1800);
        $this->scan(40);
        $this->assertSame(0, $this->send(), 'still on');
    }

    public function test_a_newer_scan_in_the_same_hour_is_looked_at(): void
    {
        $this->watch('1s');
        $this->scan(500, 600);
        $this->assertSame(0, $this->send());

        $this->scan(50, 60);
        $this->assertSame(1, $this->send());
    }

    public function test_an_old_scan_does_not_alert_unless_forced(): void
    {
        $this->watch('1s');
        $this->scan(50, 5 * Utc::HOUR);

        $this->assertSame(0, $this->send());
        $this->assertSame(1, $this->send('--force'));
    }

    public function test_a_scan_is_judged_by_its_own_time_not_the_start_of_its_hour(): void
    {
        $this->watch('1s');
        // The hour began 3.5 hours ago, past the 3-hour limit; the scan itself is 2 h 50 min old.
        $this->scan(50, 170 * 60);
        $this->assertSame(1, $this->send());

        // Now 3 h 10 min old in the same hour, so too old even if it had not been handled.
        Cache::flush();
        DB::table('alert_states')->delete();
        $this->later(20 * 60);
        $this->assertSame(0, $this->send());
    }

    public function test_an_item_the_fresh_scan_missed_keeps_its_state(): void
    {
        $this->watch('1s');
        $this->watch('1s', item: 200);
        $this->scan(50);
        $this->assertSame(1, $this->send());

        // Hours later only item 200 is scanned; 100's old floor says nothing, but its state stays.
        $this->later(6 * Utc::HOUR);
        $this->scan(50, item: 200);
        $this->assertSame(1, $this->send());
        $this->assertSame([200], array_column(Mail::sent(PriceAlertsMail::class)->last()->alerts, 'item_id'));
        $this->assertSame(2, DB::table('alert_states')->where('is_on', true)->count());
    }

    public function test_only_the_home_market_alerts(): void
    {
        $this->user->forceFill(['home_markets' => [Game::FOREVER => 'Area52|a']])->save();
        $this->watch('1s');
        $this->scan(500, house: 'a');
        $this->scan(50, house: 'h');

        $this->assertSame(0, $this->send());
    }

    public function test_a_new_home_market_without_the_item_keeps_its_state_and_cooldown(): void
    {
        $this->user->forceFill(['alert_profit' => true])->save();
        app(TradesService::class)->add($this->user, 100, 10, 1000, $this->now - Utc::DAY, null, game: Game::FOREVER);
        $this->watch('1000g');
        $this->scan(500, house: 'a');
        $this->assertSame(1, $this->send());
        $this->assertSame(['buy_target', 'profit'], array_column(Mail::sent(PriceAlertsMail::class)->last()->alerts, 'kind'));

        // No home is chosen, so the newest scanned market is it: the neutral house, without item 100.
        $this->later(1800);
        $this->scan(70, item: 200, house: 'n');
        $this->assertSame(0, $this->send());
        $this->assertSame(2, DB::table('alert_states')->where('is_on', true)->whereNotNull('last_sent_at')->count());

        $this->later(1800);
        $this->scan(500, house: 'a');
        $this->assertSame(0, $this->send(), 'not mailed again within the cooldown');
    }

    public function test_another_users_scan_never_alerts(): void
    {
        $this->watch('1s');
        $this->scan(50, user: User::factory()->create(['enabled_games' => 'retail,forever']));

        $this->assertSame(0, $this->send());
    }

    public function test_a_held_position_in_profit_alerts_per_game(): void
    {
        $this->user->forceFill(['alert_profit' => true])->save();
        app(TradesService::class)->add($this->user, 100, 10, 1000, $this->now - Utc::DAY, null, game: Game::FOREVER);
        $this->scan(50);
        $this->assertSame(0, $this->send());

        $this->later(1800);
        $this->scan(500);
        $this->assertSame(1, $this->send());
        $alert = Mail::sent(PriceAlertsMail::class)->last()->alerts[0];
        $this->assertSame(['forever', 'profit', 'Forever Ore'], [$alert['game'], $alert['kind'], $alert['name']]);
    }

    public function test_retail_and_a_scan_share_one_email_and_keep_separate_states(): void
    {
        $this->watch('1s');
        $this->watch('1s', Game::RETAIL);
        $this->seedStats([100 => ['floor' => 60]]);
        $this->seedFetchRun('ok', $this->now - 20, $this->now - 100);
        $this->scan(50);

        $this->assertSame(1, $this->send());
        $this->assertSame([Game::RETAIL, Game::FOREVER], array_column(Mail::sent(PriceAlertsMail::class)->last()->alerts, 'game'));
        $this->assertSame(2, DB::table('alert_states')->count());

        // Dropping Forever's target clears only Forever's state, at Forever's next scan.
        WatchlistItem::ownedBy($this->user)->inGame(Game::FOREVER)->delete();
        $this->later(1800);
        $this->scan(50);
        $this->assertSame(0, $this->send());
        $this->assertSame([Game::RETAIL], DB::table('alert_states')->pluck('game')->all());
    }

    public function test_a_disabled_game_does_not_alert(): void
    {
        $this->watch('1s');
        $this->scan(50);
        $this->user->forceFill(['enabled_games' => 'retail', 'game_view' => Game::RETAIL])->save();

        $this->assertSame(0, $this->send());
    }

    public function test_retail_does_not_alert_when_it_is_turned_off(): void
    {
        $this->watch('1s', Game::RETAIL);
        $this->seedStats([100 => ['floor' => 60]]);
        $this->seedFetchRun('ok', $this->now - 20, $this->now - 100);
        $this->user->forceFill(['enabled_games' => 'forever', 'game_view' => Game::FOREVER])->save();
        $this->assertSame(0, $this->send());

        $this->user->forceFill(['enabled_games' => 'retail,forever'])->save();
        $this->assertSame(1, $this->send('--force'));
    }
}
