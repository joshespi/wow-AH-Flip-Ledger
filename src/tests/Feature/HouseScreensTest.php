<?php

namespace Tests\Feature;

use App\Livewire\MarketSwitch;
use App\Livewire\Reconcile;
use App\Livewire\Scan;
use App\Livewire\Trades;
use App\Models\Trade;
use App\Models\User;
use App\Services\ReconcileService;
use App\Services\ScanStatsService;
use App\Services\TradesImportService;
use App\Services\TradesService;
use App\Support\Game;
use App\Support\MarketHome;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** The auction house on the pages: settings, the market switch, trades, reconcile and the trades CSV. */
class HouseScreensTest extends TestCase
{
    use RefreshDatabase;
    use SeedsUserRows;

    private const ITEM = 2770;

    private const T = 1_791_823_860; // 2026-10-12 16:51 UTC

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ledger.prices.scan_days' => 100000, 'ledger.prices.min_days' => 1]);
        $this->user = $this->player();
    }

    private function player(string $game = Game::FOREVER): User
    {
        $user = $this->utcUser();
        $user->setEnabledGames([$game]);

        return $user;
    }

    /** @param  array<string, int>  $floors  market key => floor of ITEM, each scanned an hour after the last */
    private function scan(array $floors, ?User $user = null): void
    {
        $rows = [];

        foreach ($floors as $key => $floor) {
            [$realm, $house] = explode('|', $key);
            $rows[] = ['time' => (string) (self::T + count($rows) * Utc::HOUR), 'item' => (string) self::ITEM, 'floor' => (string) $floor,
                'quantity' => '10', 'auctions' => '1', 'realm' => $realm, 'house' => $house];
        }

        $svc = new ScanStatsService;
        $svc->store($user ?? $this->user, Game::FOREVER, $rows);
        $svc->recompute($user ?? $this->user, Game::FOREVER);
    }

    private function home(): ?string
    {
        return MarketHome::stored($this->user->fresh(), Game::FOREVER)?->key();
    }

    private function saveSettings(array $overrides = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user)->patch('/settings', $overrides + ['timezone' => 'UTC', 'region' => 'us']);
    }

    // ---- settings ----

    public function test_settings_save_and_clear_the_home_market(): void
    {
        $this->scan(['Area52|h' => 111, 'Area52|a' => 222]);

        $this->actingAs($this->user)->get('/settings')->assertOk()
            ->assertSee('Automatic (the one scanned last)')->assertSee('value="Area52|h"', false)->assertSee('Area52 · Alliance');

        $this->saveSettings(['home_markets' => [Game::FOREVER => 'Area52|h']])->assertSessionHasNoErrors();
        $this->assertSame('Area52|h', $this->home());

        // A post without the field leaves it alone.
        $this->saveSettings()->assertSessionHasNoErrors();
        $this->assertSame('Area52|h', $this->home());

        $this->saveSettings(['home_markets' => [Game::FOREVER => '']])->assertSessionHasNoErrors();
        $this->assertNull($this->home());
    }

    public function test_a_home_picked_while_changing_region_is_saved(): void
    {
        config(['ledger.regions' => ['us' => 'US', 'eu' => 'EU']]);
        $this->scan(['Area52|h' => 111]);

        $this->saveSettings(['region' => 'eu', 'home_markets' => [Game::FOREVER => 'Area52|h']])->assertSessionHasNoErrors();
        $this->assertSame(['eu', 'Area52|h'], [$this->user->fresh()->region, $this->home()]);
    }

    public function test_a_refused_home_market_saves_nothing_else(): void
    {
        $this->scan(['Area52|h' => 111]);
        $this->scan(['Illidan|a' => 222], $this->player());
        $before = $this->user->fresh()->getAttributes();

        foreach (['Illidan|a', 'Area52|n', 'junk'] as $bad) {
            $this->saveSettings([
                'timezone' => 'Europe/Paris', 'games_form' => 1, 'games' => [Game::RETAIL, Game::FOREVER],
                'default_game_form' => 1, 'default_game' => Game::FOREVER, 'home_markets' => [Game::FOREVER => $bad],
            ])->assertSessionHasErrors('home_markets.'.Game::FOREVER);
            $this->assertSame($before, $this->user->fresh()->getAttributes());
        }

        $this->saveSettings(['home_markets' => [Game::RETAIL => 'Area52|h']])->assertSessionHasErrors('home_markets.'.Game::RETAIL);
        $this->saveSettings(['home_markets' => ['nope' => 'Area52|h']])->assertSessionHasErrors('home_markets.nope');
        $this->saveSettings(['home_markets' => [Game::FOREVER => ['x']]])->assertSessionHasErrors('home_markets.'.Game::FOREVER);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_a_refused_default_game_no_longer_saves_the_games(): void
    {
        $this->saveSettings(['games_form' => 1, 'games' => [Game::RETAIL], 'default_game_form' => 1, 'default_game' => Game::FOREVER])
            ->assertSessionHasErrors('default_game');
        $this->assertSame([Game::FOREVER], $this->user->fresh()->enabledGames());
    }

    public function test_settings_without_scans_or_without_houses(): void
    {
        $this->actingAs($this->user)->get('/settings')->assertOk()
            ->assertSee('Scan an auction house in game')->assertDontSee('home_markets[', false);
        $this->actingAs($this->player(Game::RETAIL))->get('/settings')->assertOk()->assertDontSee('home auction house');
    }

    public function test_a_read_only_account_cannot_change_the_home_market(): void
    {
        $this->scan(['Area52|h' => 111, 'Area52|a' => 222]);
        $this->user->forceFill(['is_demo' => true])->save();

        $this->saveSettings(['home_markets' => [Game::FOREVER => 'Area52|h']])->assertSessionHas('read_only_blocked');
        Livewire::actingAs($this->user)->test(MarketSwitch::class)->set('market', 'Area52|h')->call('save')->assertHasErrors('market');
        $this->assertNull($this->home());
    }

    // ---- the switch ----

    public function test_the_switch_changes_the_prices_on_positions_and_scan(): void
    {
        app(TradesService::class)->add($this->user, self::ITEM, 10, 1000, self::T, null, game: Game::FOREVER);
        $this->scan(['Area52|h' => 111, 'Area52|a' => 222]);
        $this->actingAs($this->user);

        foreach (['/positions', '/scan'] as $page) {
            $this->get($page)->assertOk()->assertSeeLivewire(MarketSwitch::class)
                ->assertSee('Area52 · Alliance')->assertSee('for the whole site');
        }
        $this->get('/positions')->assertSee('data-v="222"', false)->assertDontSee('data-v="111"', false);
        $floors = fn () => array_column(Livewire::test(Scan::class)->viewData('rows'), 'floor');
        $this->assertSame([222], $floors());

        $switch = Livewire::test(MarketSwitch::class)->assertSet('market', '')
            ->set('market', 'Area52|h')->call('save')->assertHasNoErrors();
        $this->assertStringContainsString('reload', json_encode($switch->effects));
        $this->assertSame('Area52|h', $this->home());

        $this->actingAs($this->user->fresh());
        $this->get('/positions')->assertSee('data-v="111"', false)->assertDontSee('data-v="222"', false);
        $this->assertSame([111], $floors());

        Livewire::test(MarketSwitch::class)->assertSet('market', 'Area52|h')->set('market', '')->call('save')->assertHasNoErrors();
        $this->assertNull($this->home());
    }

    public function test_the_switch_refuses_a_bad_market_and_a_game_changed_elsewhere(): void
    {
        $this->user->setEnabledGames([Game::FOREVER, Game::CLASSIC]);
        $this->scan(['Area52|h' => 111, 'Area52|a' => 222]);
        $this->scan(['Illidan|a' => 333], $this->player());
        session(['game_view' => Game::FOREVER]);

        $switch = Livewire::actingAs($this->user)->test(MarketSwitch::class)
            ->set('market', 'Illidan|a')->call('save')->assertHasErrors('market');

        session(['game_view' => Game::CLASSIC]);
        $switch->set('market', 'Area52|h')->call('save')->assertHasErrors('market')->assertSee('The game changed in another tab');
        $this->assertNull($this->home());
    }

    public function test_the_switch_is_no_choice_with_one_market_and_hidden_with_none(): void
    {
        Livewire::actingAs($this->user)->test(MarketSwitch::class)->assertDontSee('Prices from');

        $this->scan(['Area52|h' => 111]);
        Livewire::actingAs($this->user)->test(MarketSwitch::class)->assertSee('Area52 · Horde')->assertDontSeeHtml('<select');
    }

    public function test_retail_pages_show_nothing_of_houses(): void
    {
        $retail = $this->player(Game::RETAIL);
        app(TradesService::class)->add($retail, self::ITEM, 10, 1000, self::T, null, game: Game::RETAIL);
        $this->seedCandidate($retail, self::ITEM, 3, 500, self::T);

        foreach (['/positions', '/scan', '/trades', '/reconcile', '/trades/import'] as $page) {
            $this->actingAs($retail)->get($page)->assertOk()->assertDontSeeLivewire(MarketSwitch::class)
                ->assertDontSee('House')->assertDontSee('Prices from')->assertDontSee('Alliance')->assertDontSee('home auction house');
        }
        $this->get('/positions')->assertSee('hourly snapshots of the Blizzard auction house');
    }

    // ---- trades ----

    public function test_add_edit_and_list_keep_the_house(): void
    {
        $page = Livewire::actingAs($this->user)->test(Trades::class)->assertSeeHtml('id="house"')
            ->set('item', 'i:'.self::ITEM)->set('qty', '5')->set('cost', '1g')->set('house', 'h')->call('save')
            ->assertHasNoErrors()->assertSet('house', '')->assertSee('House');
        $trade = Trade::sole();
        $this->assertSame('h', $trade->house);

        $page->call('edit', $trade->id)->assertSet('house', 'h')->set('qty', '6')->call('save')->assertHasNoErrors();
        $this->assertSame([6, 'h'], [$trade->fresh()->qty, $trade->fresh()->house]);

        $page->call('edit', $trade->id)->set('house', 'x')->call('save')->assertHasErrors('form');
        $this->assertSame('h', $trade->fresh()->house);

        $page->set('house', '')->call('save')->assertHasNoErrors();
        $this->assertSame('', $trade->fresh()->house);
    }

    public function test_the_service_checks_the_house(): void
    {
        $svc = app(TradesService::class);
        $trade = $svc->add($this->user, self::ITEM, 5, 100, self::T, null, Game::FOREVER, house: 'n');
        $svc->update($this->user, $trade->id, self::ITEM, 7, 100, self::T, 'noted');
        $this->assertSame('n', $trade->fresh()->house);

        $retail = $svc->add($this->user, self::ITEM, 5, 100, self::T, null, Game::RETAIL, house: 'n');
        $svc->update($this->user, $retail->id, self::ITEM, 7, 100, self::T, null, 'a');
        $this->assertSame('', $retail->fresh()->house);

        $svc->addPasted($this->user, 'You won an auction for |Hitem:2771::|h[Tin Ore]|hx2 for 1g', self::T, Game::FOREVER);
        $this->assertSame('', Trade::where('item_id', 2771)->sole()->house);
    }

    // ---- reconcile ----

    public function test_reconcile_shows_the_house_and_carries_it_into_the_buy(): void
    {
        $ids = [];
        foreach (['h', 'a', 'n', '', 'h'] as $i => $house) {
            $ids[] = $this->seedCandidate($this->user, self::ITEM + $i, 3 + $i, 5000, self::T, "c{$i}", ['game' => Game::FOREVER, 'house' => $house]);
        }

        $this->assertSame(['h', '', 'n', 'a', 'h'], array_column(app(ReconcileService::class)->pending($this->user, Game::FOREVER), 'house'));
        $page = Livewire::actingAs($this->user)->test(Reconcile::class)->assertSee('House')->assertSee('Horde')->assertSee('Neutral')->assertSee('Unknown');

        $page->call('accept', $ids[0])->assertHasNoErrors();
        $page->call('edit', $ids[1])->set('qty', '9')->call('saveEdited')->assertHasNoErrors();
        $page->call('edit', $ids[2], true)->set('vendorEach', '1g')->call('saveEdited')->assertHasNoErrors();
        $page->set('selected', [$ids[3], $ids[4]])->call('acceptSelected')->assertHasNoErrors();

        $house = fn (string $side) => Trade::where('side', $side)->orderBy('item_id')->pluck('house')->all();
        $this->assertSame(['h', 'a', 'n', '', 'h'], $house(Trade::SIDE_BUY));
        $this->assertSame([''], $house(Trade::SIDE_VENDOR));
    }

    // ---- CSV ----

    public function test_an_export_with_houses_imports_again(): void
    {
        $svc = app(TradesService::class);
        foreach (['h', ''] as $i => $house) {
            $svc->add($this->user, self::ITEM, 5 + $i, 100, self::T, 'n', Game::FOREVER, house: $house);
        }

        $csv = $this->actingAs($this->user)->get('/trades/export')->assertOk()->streamedContent();
        $lines = explode("\n", trim($csv));
        $this->assertSame('time,item,qty,cost,note,house', trim($lines[0]));
        $this->assertStringEndsWith(',h', trim($lines[1]));

        $import = app(TradesImportService::class);
        $this->assertSame(['new' => 0, 'duplicates' => 2], $import->import($this->user, $csv, Game::FOREVER));

        $other = $this->player();
        $this->assertSame(['new' => 2, 'duplicates' => 0], $import->import($other, $csv, Game::FOREVER));
        $this->assertSame(['h', ''], Trade::ownedBy($other)->orderBy('qty')->pluck('house')->all());
    }

    public function test_the_house_is_not_part_of_a_rows_identity(): void
    {
        $import = app(TradesImportService::class);
        $row = '2026-10-12T10:51Z,i:2770,5,1g,';

        $this->assertSame(1, $import->import($this->user, "time,item,qty,cost,note\n{$row}\n", Game::FOREVER)['new']);
        $this->assertSame(['new' => 0, 'duplicates' => 1], $import->import($this->user, "time,item,qty,cost,note,house\n{$row},Horde\n", Game::FOREVER));
        $this->assertSame('', Trade::sole()->house);
    }

    public function test_a_bad_house_or_one_for_a_game_without_houses_names_the_line(): void
    {
        $import = app(TradesImportService::class);
        $head = "time,item,qty,cost,note,house\n2026-10-12T10:51Z,i:2770,5,1g,,\n2026-10-12T10:51Z,i:2770,6,1g,,";

        foreach ([[Game::FOREVER, 'goblin', 'line 3: bad house "goblin"'], [Game::RETAIL, 'Horde', 'line 3: Retail has no separate auction houses']] as [$game, $house, $message]) {
            try {
                $import->import($this->user, $head.$house."\n", $game);
                $this->fail('imported');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertSame(0, Trade::count());
        $this->assertSame(2, $import->import($this->user, $head."\n", Game::RETAIL)['new']);
    }

    public function test_the_template_of_a_game_with_houses_imports(): void
    {
        $this->actingAs($this->user)->get('/trades/import')->assertOk()->assertSee('house (optional)');
        $csv = $this->get('/trades/import/template')->assertOk()->streamedContent();

        $this->assertSame(2, app(TradesImportService::class)->import($this->user, $csv, Game::FOREVER)['new']);
        $this->assertSame(['h', ''], DB::table('trades')->orderBy('traded_at')->pluck('house')->all());
        $this->assertStringNotContainsString('house', TradesImportService::template(Game::RETAIL));
    }
}
