<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\DataExportService;
use App\Services\TradesImportService;
use App\Support\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\LoadsLedgerFixture;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;
use ZipArchive;

class DataExportTest extends TestCase
{
    use LoadsLedgerFixture;
    use RefreshDatabase;
    use SeedsUserRows;

    /** @return array<string, string> file name => contents */
    private function unzip(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $files = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($path);

        return $files;
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", $csv), 'strlen'));
        $head = array_shift($lines);

        return array_map(fn ($l) => array_combine($head, $l), $lines);
    }

    public function test_zip_has_every_file_and_the_users_rows_only(): void
    {
        $user = $this->fixtureUser(attributes: ['timezone' => 'America/Denver']);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $this->seedBuy($other, 1, 1, 1, time(), extra: ['note' => 'THEIRS']);

        $files = $this->unzip(app(DataExportService::class)->build($user));

        $this->assertEqualsCanonicalizing(
            ['trades.csv', 'corrections.csv', 'crafts.csv', 'recipes.csv', 'sales.csv', 'expired.csv', 'cancelled.csv', 'deposits.csv', 'price_scans.csv', 'gold.csv', 'item_names.csv', 'buy_suggestions.csv', 'watchlist.csv', 'alert_states.csv', 'uploads.csv', 'connected_pcs.csv', 'account.csv', 'scoreboard.csv', 'activity_days.csv', 'README.txt'],
            array_keys($files),
        );
        $this->assertCount(DB::table('trades')->where('user_id', $user->id)->count(), $this->rows($files['trades.csv']));
        $this->assertCount(DB::table('tsm_sales')->where('user_id', $user->id)->count(), $this->rows($files['sales.csv']));
        $this->assertGreaterThan(0, count($this->rows($files['sales.csv'])));

        $all = implode("\n", $files);
        $this->assertStringNotContainsString('THEIRS', $all);
        $this->assertStringNotContainsString('other@example.com', $all);
        $this->assertStringNotContainsString($user->password, $all);

        $account = array_column($this->rows($files['account.csv']), 'value', 'field');
        $this->assertSame($user->email, $account['email']);
        $this->assertSame('America/Denver', $account['timezone']);
        $this->assertArrayNotHasKey('password', $account);

        // Times carry the user's offset.
        $this->assertMatchesRegularExpression('/-0[67]:00$/', $this->rows($files['trades.csv'])[0]['time']);
    }

    public function test_account_and_scoreboard_carry_every_stored_setting(): void
    {
        $user = User::factory()->create([
            'enabled_games' => 'retail,forever', 'game_view' => 'forever', 'default_game' => 'all',
            'alerts_enabled' => true, 'alert_profit' => true, 'alert_buy_target' => false,
            'scoreboard_opt_in' => true, 'scoreboard_nickname' => 'Flipper',
        ]);
        $other = User::factory()->create();
        foreach ([[$user, 100], [$other, 999]] as [$u, $pnl]) {
            DB::table('scoreboard_entries')->insert(['user_id' => $u->id, 'game' => 'retail', 'period' => '7d',
                'pnl_copper' => $pnl, 'sales_copper' => 500, 'units' => 3, 'flips' => 2, 'computed_at' => '2026-12-01 00:00:00']);
        }

        $files = $this->unzip(app(DataExportService::class)->build($user));
        $account = array_column($this->rows($files['account.csv']), 'value', 'field');

        $this->assertSame('retail,forever', $account['enabled_games']);
        $this->assertSame('forever', $account['game_view']);
        $this->assertSame('all', $account['default_game']);
        $this->assertSame('1', $account['alerts_enabled']);
        $this->assertSame('1', $account['alert_profit']);
        $this->assertSame('0', $account['alert_buy_target']);
        $this->assertSame('1', $account['alert_sell_target']);
        $this->assertSame('Flipper', $account['scoreboard_nickname']);

        $board = $this->rows($files['scoreboard.csv']);
        $this->assertCount(1, $board);
        $this->assertSame(['retail', '7d', '100', '500', '3', '2'], array_values(array_slice($board[0], 0, 6)));
        $this->assertStringContainsString('scoreboard.csv', $files['README.txt']);
    }

    public function test_alert_states_are_exported(): void
    {
        $this->seedItem(500, 'Retail Name');
        $user = User::factory()->create(['timezone' => 'UTC']);
        $other = User::factory()->create();
        foreach ([[$user, 'sell_target'], [$other, 'profit']] as [$u, $kind]) {
            DB::table('alert_states')->insert(['user_id' => $u->id, 'item_id' => 500, 'kind' => $kind, 'is_on' => true,
                'last_sent_at' => '2026-12-01 12:00:00', 'updated_at' => '2026-12-02 12:00:00']);
        }

        $files = $this->unzip(app(DataExportService::class)->build($user));

        $this->assertSame([[
            'item' => 'i:500', 'item_name' => 'Retail Name', 'kind' => 'sell_target', 'is_on' => '1',
            'last_sent_at' => '2026-12-01T12:00:00+00:00', 'updated_at' => '2026-12-02T12:00:00+00:00', 'game' => 'retail',
        ]], $this->rows($files['alert_states.csv']));
        $this->assertStringContainsString('alert_states.csv', $files['README.txt']);
    }

    public function test_the_watchlist_and_alert_states_carry_their_game(): void
    {
        $this->seedItem(500, 'Retail Name');
        $user = User::factory()->create(['timezone' => 'UTC']);
        DB::table('user_item_names')->insert(['user_id' => $user->id, 'game' => 'forever', 'item_id' => 500, 'name' => 'Forever Name']);

        foreach (['retail', 'forever'] as $game) {
            WatchlistItem::create(['user_id' => $user->id, 'game' => $game, 'item_id' => 500]);
            DB::table('alert_states')->insert(['user_id' => $user->id, 'game' => $game, 'item_id' => 500, 'kind' => 'profit', 'is_on' => true]);
        }

        $files = $this->unzip(app(DataExportService::class)->build($user));

        foreach (['watchlist.csv', 'alert_states.csv'] as $file) {
            $this->assertEqualsCanonicalizing(['retail' => 'Retail Name', 'forever' => 'Forever Name'], array_column($this->rows($files[$file]), 'item_name', 'game'), $file);
        }
    }

    public function test_rows_carry_their_game(): void
    {
        $user = $this->fixtureUser();
        $this->seedBuy($user, 1, 1, 1, time(), 'forever', ['note' => 'FOREVER']);
        $this->seedSale($user, 1, 1, 5, time(), 'forever');

        $files = $this->unzip(app(DataExportService::class)->build($user));

        foreach (['trades.csv', 'corrections.csv', 'sales.csv', 'expired.csv', 'cancelled.csv', 'deposits.csv', 'price_scans.csv', 'item_names.csv', 'buy_suggestions.csv', 'uploads.csv'] as $file) {
            $this->assertStringContainsString(',game', strtok($files[$file], "\n"), $file);
        }

        $trades = collect($this->rows($files['trades.csv']));
        $this->assertSame('forever', $trades->firstWhere('note', 'FOREVER')['game']);
        $this->assertSame(['forever', 'retail'], $trades->pluck('game')->unique()->sort()->values()->all());
        $this->assertSame(['forever', 'retail'], collect($this->rows($files['sales.csv']))->pluck('game')->unique()->sort()->values()->all());
    }

    public function test_auction_houses_and_home_markets_are_exported(): void
    {
        $user = $this->utcUser();
        $user->forceFill(['enabled_games' => 'retail,forever', 'home_markets' => [Game::FOREVER => 'Area52|h', Game::CLASSIC => 'Dalaran|a']])->save();
        $at = time() - 3600;
        $this->seedBuy($user, 1, 1, 100, $at, Game::FOREVER, ['house' => 'h']);
        $this->seedSale($user, 1, 1, 5, $at, Game::FOREVER, house: 'a');
        $this->seedExpired($user, 1, $at, Game::FOREVER, house: 'n');
        $this->seedDeposit($user, 1, 7, $at, Game::FOREVER, 'h');
        $this->seedCandidate($user, 1, 1, 100, $at, extra: ['game' => Game::FOREVER, 'house' => 'a']);
        DB::table('tsm_cancelled')->insert(['user_id' => $user->id, 'game' => Game::FOREVER, 'realm' => 'R', 'item_id' => 1,
            'qty' => 1, 'at' => '2026-12-01 10:00:00', 'dedupe_key' => sha1('cancel'), 'house' => 'h']);

        // Two markets in the same hour.
        foreach ([['h', 200], ['a', 300]] as [$house, $floor]) {
            DB::table('scan_prices')->insert(['user_id' => $user->id, 'region' => $user->region, 'game' => Game::FOREVER,
                'realm' => 'Area52', 'house' => $house, 'item_id' => 1, 'taken_at' => '2026-12-01 10:00:00',
                'scanned_at' => '2026-12-01 10:05:00', 'floor' => $floor, 'quantity' => 1, 'num_auctions' => 1]);
        }

        $files = $this->unzip(app(DataExportService::class)->build($user));

        foreach (['trades.csv' => 'h', 'sales.csv' => 'a', 'expired.csv' => 'n', 'cancelled.csv' => 'h', 'deposits.csv' => 'h', 'buy_suggestions.csv' => 'a'] as $file => $house) {
            $this->assertSame([$house], array_column($this->rows($files[$file]), 'house'), $file);
        }

        $this->assertSame(
            [['Area52', 'a', '300'], ['Area52', 'h', '200']],
            array_map(fn (array $r) => [$r['realm'], $r['house'], $r['lowest_unit_price_copper']], $this->rows($files['price_scans.csv'])),
        );
        $account = array_column($this->rows($files['account.csv']), 'value', 'field');
        $this->assertSame('forever=Area52|h,classic=Dalaran|a', $account['home_markets']);
        $this->assertStringContainsString('h (Horde)', $files['README.txt']);
        $this->assertStringContainsString('home markets', $files['README.txt']);

        $trades = $this->actingAs($user)->withSession(['game_view' => Game::FOREVER])->get('/trades/export')->assertOk()->streamedContent();
        $this->assertSame('time,item,qty,cost,note,house', strtok($trades, "\n"));
        $this->assertSame('h', $this->rows($trades)[0]['house']);
    }

    public function test_names_follow_the_rows_game(): void
    {
        $this->seedItem(500, 'Retail Name');
        $user = User::factory()->create();
        $this->seedBuy($user, 500, 1, 1, time(), 'retail', ['note' => 'R']);
        $this->seedBuy($user, 500, 1, 1, time(), 'forever', ['note' => 'F']);
        $this->seedBuy($user, 500, 1, 1, time(), 'classic', ['note' => 'C']);
        DB::table('user_item_names')->insert(['user_id' => $user->id, 'item_id' => 500, 'game' => 'classic', 'name' => 'Classic Own']);

        $files = $this->unzip(app(DataExportService::class)->build($user));
        $names = collect($this->rows($files['trades.csv']))->pluck('item_name', 'note');

        $this->assertSame('Retail Name', $names['R']);
        $this->assertSame('', $names['F']);
        $this->assertSame('Classic Own', $names['C']);
    }

    public function test_names_per_row_prefer_own_names_of_that_game_and_ignore_others(): void
    {
        $this->seedItem(500, 'Retail Name');
        $this->seedItem(501, 'Planted Name', 'tsm');
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->seedBuy($user, 500, 1, 1, time(), 'retail', ['note' => 'R']);
        $this->seedBuy($user, 501, 1, 1, time(), 'retail', ['note' => 'R501']);
        $this->seedBuy($user, 500, 1, 1, time(), 'forever', ['note' => 'F']);
        DB::table('user_item_names')->insert([
            ['user_id' => $user->id, 'item_id' => 500, 'game' => 'retail', 'name' => 'Own Retail'],
            ['user_id' => $other->id, 'item_id' => 500, 'game' => 'forever', 'name' => 'Not Mine'],
            ['user_id' => $other->id, 'item_id' => 501, 'game' => 'retail', 'name' => 'Not Mine Either'],
        ]);

        $files = $this->unzip(app(DataExportService::class)->build($user));
        $names = collect($this->rows($files['trades.csv']))->pluck('item_name', 'note');

        $this->assertSame('Own Retail', $names['R'], 'the user\'s own name beats the catalog');
        $this->assertSame('', $names['R501'], 'a non-Blizzard catalog name and another user\'s name never show');
        $this->assertSame('', $names['F'], 'another user\'s name for the game never shows');
    }

    public function test_exported_trades_import_into_another_account(): void
    {
        $user = $this->fixtureUser();
        $files = $this->unzip(app(DataExportService::class)->build($user));

        $copy = User::factory()->create(['timezone' => 'UTC']);
        $result = app(TradesImportService::class)->import($copy, $files['trades.csv'], game: Game::RETAIL);

        $this->assertSame(DB::table('trades')->where('user_id', $user->id)->count(), $result['new']);
        $this->assertEquals(
            DB::table('trades')->where('user_id', $user->id)->sum('cost_copper'),
            DB::table('trades')->where('user_id', $copy->id)->sum('cost_copper'),
        );
    }

    public function test_spreadsheet_formulas_are_neutralized(): void
    {
        $this->seedItem(100, '=HYPERLINK("x")');
        $user = User::factory()->create();
        $this->seedBuy($user, 100, 1, 1, time(), extra: ['note' => '+cmd']);
        WatchlistItem::create(['user_id' => $user->id, 'item_id' => 100, 'notes' => '@x', 'group_name' => '-g']);

        $files = $this->unzip(app(DataExportService::class)->build($user));

        $trade = $this->rows($files['trades.csv'])[0];
        $this->assertSame("'+cmd", $trade['note']);
        $this->assertSame("'=HYPERLINK(\"x\")", $trade['item_name']);
        $watch = $this->rows($files['watchlist.csv'])[0];
        $this->assertSame(["'-g", "'@x"], [$watch['group'], $watch['notes']]);
    }

    public function test_download_route(): void
    {
        $user = $this->fixtureUser();

        $res = $this->actingAs($user)->get('/settings/export')->assertOk()->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString('wow-flip-ledger-export-', $res->headers->get('content-disposition'));
        $this->assertStringStartsWith('PK', $res->streamedContent());
        $this->get('/settings')->assertSee(route('settings.export'), false);
    }

    public function test_guests_are_sent_to_login_and_downloads_are_rate_limited(): void
    {
        $this->get('/settings/export')->assertRedirect('/login');

        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->get('/settings/export')->assertOk();
        }

        $this->get('/settings/export')->assertStatus(429);
    }

    public function test_deleting_the_account_removes_everything(): void
    {
        $user = $this->fixtureUser();
        WatchlistItem::create(['user_id' => $user->id, 'item_id' => self::PORK]);
        $other = $this->fixtureUser();

        $this->actingAs($user)->delete('/profile', ['password' => 'password'])->assertRedirect('/');

        foreach (['trades', 'tsm_sales', 'tsm_expired', 'tsm_cancelled', 'tsm_buy_candidates', 'inventory', 'uploads', 'watchlist_items'] as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $user->id)->count(), $table);
        }

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertGreaterThan(0, DB::table('trades')->where('user_id', $other->id)->count());
    }
}
