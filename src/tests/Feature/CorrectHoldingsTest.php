<?php

namespace Tests\Feature;

use App\Livewire\CorrectHoldings;
use App\Livewire\Trades;
use App\Models\Trade;
use App\Models\User;
use App\Services\PositionsService;
use App\Services\TradesService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\SeedsMarketData;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

class CorrectHoldingsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;
    use SeedsUserRows;

    private const T = 1_791_823_860; // 2026-10-12 16:51 UTC

    /** 100 bought at 1,000 each, 40 sold at 2,000: 60 held, 40,000 realized. */
    private function user(): User
    {
        $this->seedItem(100, 'Sin\'dorei Swarmer');
        $user = $this->utcUser();
        app(TradesService::class)->add($user, 100, 100, 100_000, self::T, null, game: Game::RETAIL);
        $this->seedSale($user, 100, 40, 2000, self::T + 100);

        return $user;
    }

    private function position(User $user): object
    {
        return collect(app(PositionsService::class)->forUser($user, game: Game::RETAIL)->positions)->firstWhere('itemId', 100);
    }

    public function test_zeroing_a_position_removes_it_with_no_pnl(): void
    {
        $user = $this->user();

        app(TradesService::class)->correctHeld($user, 100, 0, 'adjust', 'never had them', game: Game::RETAIL);

        $p = $this->position($user);
        $this->assertSame(0, $p->held);
        $this->assertSame(0, $p->costBasis);
        $this->assertSame(40_000, $p->realized);
        $this->assertDatabaseHas('trades', ['user_id' => $user->id, 'side' => 'adjust', 'qty' => 60, 'note' => 'never had them', 'source' => 'manual']);
    }

    public function test_a_write_off_books_the_removed_cost_as_a_loss(): void
    {
        $user = $this->user();

        app(TradesService::class)->correctHeld($user, 100, 20, 'writeoff', null, game: Game::RETAIL);

        $p = $this->position($user);
        $this->assertSame(20, $p->held);
        $this->assertSame(20_000, $p->costBasis);
        $this->assertSame(0, $p->realized); // 40,000 profit on the sale, less 40 units at 1,000 written off
        $this->assertSame(20, app(PositionsService::class)->held($user, 100, game: Game::RETAIL));
    }

    public function test_only_a_lower_whole_number_is_accepted(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);

        foreach ([60, 61] as $held) {
            try {
                $trades->correctHeld($user, 100, $held, 'adjust', null, game: Game::RETAIL);
                $this->fail("held {$held} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('less than 60', $e->getMessage());
            }
        }

        try {
            $trades->correctHeld($user, 100, 0, 'buy', null, game: Game::RETAIL);
            $this->fail('a buy side was accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('what happened', $e->getMessage());
        }

        $this->expectExceptionMessage('holds none');
        $trades->correctHeld($user, 999, 0, 'adjust', null, game: Game::RETAIL);
    }

    public function test_the_component_corrects_and_undoes(): void
    {
        $user = $this->user();

        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 60])
            ->assertSet('held', '0')
            ->set('held', 'ten')->call('save')->assertHasErrors('correct')
            ->set('held', '10')->set('reason', 'writeoff')->call('save')
            ->assertHasNoErrors()->assertRedirect(route('items.show', 100).'#correct');

        $this->assertSame(10, $this->position($user)->held);
        $id = Trade::where('side', 'writeoff')->value('id');

        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 10])
            ->assertSee('Written off')->call('undo', $id)->assertRedirect();

        $this->assertSame(60, $this->position($user)->held);
    }

    public function test_a_correction_can_be_edited_in_place(): void
    {
        $user = $this->user();
        $c = app(TradesService::class)->correctHeld($user, 100, 10, 'writeoff', null, game: Game::RETAIL); // removes 50
        $at = $c->getRawOriginal('traded_at');

        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 10])
            ->call('edit', $c->id)->assertSet('editQty', '50')->assertSet('editReason', 'writeoff')
            ->set('editQty', '61')->call('saveEdit')->assertSee('at most 60') // 10 held + 50
            ->set('editQty', '30')->set('editReason', 'adjust')->set('editNote', 'miscounted')->call('saveEdit')
            ->assertHasNoErrors()->assertRedirect(route('items.show', 100).'#correct');

        $c->refresh();
        $this->assertSame([30, 'adjust', 'miscounted', $at], [(int) $c->qty, $c->side, $c->note, $c->getRawOriginal('traded_at')]);
        $p = $this->position($user);
        $this->assertSame(30, $p->held);
        $this->assertSame(40_000, $p->realized);
    }

    public function test_an_edit_cannot_remove_more_than_was_held_at_its_time(): void
    {
        $user = $this->user();
        $trades = app(TradesService::class);
        $c = $trades->correctHeld($user, 100, 10, 'adjust', null, game: Game::RETAIL); // removes 50 of 60
        $c->update(['traded_at' => Utc::sql(self::T + 200)]);
        $trades->add($user, 100, 50, 50_000, self::T + 300, null, game: Game::RETAIL); // 60 held now

        try {
            $trades->updateCorrection($user, $c->id, 61, 'adjust', null);
            $this->fail('removed more than was held at its time');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('at most 60', $e->getMessage()); // not 60 + 50
        }

        $trades->updateCorrection($user, $c->id, 60, 'adjust', null);
        $this->assertSame(50, app(PositionsService::class)->held($user, 100, game: Game::RETAIL));
    }

    public function test_vendor_sales_and_other_users_corrections_cannot_be_edited(): void
    {
        $user = $this->user();
        $vendor = $this->seedBuy($user, 100, 5, 500, '2026-10-12 17:00:00', extra: ['side' => 'vendor']);
        $other = User::factory()->create();
        app(TradesService::class)->add($other, 100, 10, 10_000, self::T, null, game: Game::RETAIL);
        $theirs = app(TradesService::class)->correctHeld($other, 100, 0, 'adjust', null, game: Game::RETAIL);

        foreach ([$vendor, $theirs->id] as $id) {
            try {
                app(TradesService::class)->updateCorrection($user, $id, 1, 'adjust', null);
                $this->fail("correction {$id} was edited");
            } catch (ModelNotFoundException) {
            }
        }

        $this->assertSame(5, (int) Trade::find($vendor)->qty);
    }

    public function test_less_tsm_stock_warns_about_uncollected_mail_but_is_not_the_default(): void
    {
        $user = $this->user();
        $this->seedInventory($user, [100 => 25], self::T + 200);

        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 60])
            ->assertSet('held', '0')->assertSee('TSM stock: 25')->assertSee('shows 35 fewer')->assertSee('count those sales twice');
    }

    public function test_tsm_stock_is_zero_when_a_snapshot_lacks_the_item_and_unknown_without_one(): void
    {
        $user = $this->user();
        $positions = app(PositionsService::class);

        $this->assertNull($positions->tsmStock($user, 100, game: Game::RETAIL));
        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 60])
            ->assertDontSee('TSM stock')->assertDontSee('count those sales twice');

        $this->seedInventory($user, [555 => 3], self::T + 200);

        $this->assertSame(0, $positions->tsmStock($user, 100, game: Game::RETAIL));
        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 60])
            ->assertSee('TSM stock: 0')->assertSee('shows 60 fewer');
    }

    public function test_no_warning_when_tsm_stock_covers_the_ledger(): void
    {
        $user = $this->user();
        $this->seedInventory($user, [100 => 60], self::T + 200);

        Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => 60])
            ->assertSet('held', '0')->assertSee('TSM stock: 60')->assertDontSee('count those sales twice');
    }

    public function test_another_users_correction_cannot_be_undone(): void
    {
        $user = $this->user();
        $other = User::factory()->create();
        app(TradesService::class)->add($other, 100, 5, 5000, self::T, null, game: Game::RETAIL);
        $theirs = app(TradesService::class)->correctHeld($other, 100, 0, 'adjust', null, game: Game::RETAIL);

        $this->expectException(ModelNotFoundException::class);
        app(TradesService::class)->deleteCorrection($user, $theirs->id);
    }

    public function test_a_buy_cannot_be_undone_as_a_correction(): void
    {
        $user = $this->user();

        $this->expectException(ModelNotFoundException::class);
        app(TradesService::class)->deleteCorrection($user, Trade::where('side', 'buy')->value('id'));
    }

    public function test_screens_link_to_and_show_corrections(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get('/positions')->assertSee(route('items.show', 100).'#correct', false);
        $this->get('/items/100')->assertSee('Correct holdings')->assertSee('Ledger: 60');

        app(TradesService::class)->correctHeld($user, 100, 0, 'writeoff', null, game: Game::RETAIL);

        $this->get('/items/100')->assertSee('Written off')->assertSee('Your corrections');
        $this->get('/positions')->assertDontSee(route('items.show', 100).'#correct', false);

        // Listed on the trades page as a correction, with no edit.
        Livewire::actingAs($user)->test(Trades::class)->assertSee('Written off')->assertSee('Undo this correction?')
            ->call('edit', Trade::where('side', 'writeoff')->value('id'))->assertNotFound();
    }

    /** user() plus Forever enabled with 30 held there; the session shows Retail. */
    private function twoGameUser(): User
    {
        $user = $this->user();
        $user->setEnabledGames([Game::RETAIL, Game::FOREVER]);
        $user->setGameView(Game::RETAIL);
        $this->seedBuy($user, 100, 30, 30_000, self::T, Game::FOREVER);

        return $user;
    }

    private function card(User $user, string $game, int $ledgerHeld = 30): Testable
    {
        return Livewire::actingAs($user)->test(CorrectHoldings::class, ['itemId' => 100, 'ledgerHeld' => $ledgerHeld, 'pageGame' => $game]);
    }

    public function test_a_pinned_game_takes_the_correction_while_the_session_shows_another(): void
    {
        $user = $this->twoGameUser();

        $this->card($user, Game::FOREVER)
            ->assertSet('game', Game::FOREVER)->assertSet('pinnedGame', true)
            ->set('held', '10')->call('save')
            ->assertHasNoErrors()->assertRedirect(route('items.show', ['item' => 100, 'game' => Game::FOREVER]).'#correct');

        $this->assertSame(Game::RETAIL, $user->activeGame());
        $this->assertSame(['forever'], Trade::where('side', 'adjust')->pluck('game')->all());
        $this->assertSame(20, (int) Trade::where('side', 'adjust')->value('qty'));
        $this->assertSame(10, app(PositionsService::class)->held($user, 100, game: Game::FOREVER));
        $this->assertSame(60, app(PositionsService::class)->held($user, 100, game: Game::RETAIL));
    }

    public function test_a_game_that_is_not_enabled_falls_back_to_the_active_game(): void
    {
        $user = $this->twoGameUser();

        $this->card($user, Game::CLASSIC, 60)
            ->assertSet('game', Game::RETAIL)->assertSet('pinnedGame', false)
            ->set('held', '10')->call('save')
            ->assertHasNoErrors()->assertRedirect(route('items.show', 100).'#correct');

        $this->assertSame(['retail'], Trade::where('side', 'adjust')->pluck('game')->all());
    }

    public function test_a_pinned_game_cannot_touch_another_games_correction(): void
    {
        $user = $this->twoGameUser();
        $retail = app(TradesService::class)->correctHeld($user, 100, 10, 'writeoff', 'retail one', game: Game::RETAIL);
        $before = $retail->fresh()->getAttributes();

        $this->card($user, Game::FOREVER)->call('edit', $retail->id)->assertNotFound();
        $this->card($user, Game::FOREVER)->call('undo', $retail->id)->assertNotFound();
        $this->card($user, Game::FOREVER)
            ->set('editing', $retail->id)->set('editQty', '1')->set('editReason', 'adjust')->call('saveEdit')->assertNotFound();

        $this->assertSame($before, $retail->fresh()?->getAttributes());
    }

    public function test_a_pinned_game_disabled_since_the_page_loaded_refuses_the_write(): void
    {
        $user = $this->twoGameUser();
        $page = $this->card($user, Game::FOREVER)->set('held', '10');

        $user->setEnabledGames([Game::RETAIL]);

        $page->call('save')->assertHasErrors('correct')->assertSee('The game changed in another tab')->assertNoRedirect();
        $this->assertSame(0, Trade::whereIn('side', Trade::CORRECTIONS)->count());
    }
}
