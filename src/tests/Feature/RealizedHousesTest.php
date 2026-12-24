<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CombinedService;
use App\Services\PositionsService;
use App\Services\RealizedHousesService;
use App\Services\ScoreboardService;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** Realized P/L by auction house: a label on the ledger's events that never changes the ledger. */
class RealizedHousesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsUserRows;

    private const T = 1_791_823_860;

    private const TITLE = 'Realized by auction house';

    private function player(string $games = 'forever'): User
    {
        $user = $this->utcUser();
        $user->forceFill(['enabled_games' => $games])->save();

        return $user;
    }

    /** 1000 units at 100 each, then one of everything that books P/L; $houses false leaves every row unknown. */
    private function ledger(User $user, bool $houses = true, string $game = Game::FOREVER): void
    {
        $h = fn (string $house): string => $houses ? $house : '';
        $this->seedBuy($user, 100, 1000, 100_000, self::T, $game, ['house' => $h('h')]);
        $this->seedSale($user, 100, 10, 150, self::T + 10, $game, house: $h('h'));    // +500
        $this->seedSale($user, 100, 10, 130, self::T + 20, $game, house: $h('h'));    // +300
        $this->seedSale($user, 100, 10, 90, self::T + 30, $game, house: $h('a'));     // -100
        $this->seedSale($user, 100, 10, 107, self::T + 40, $game);                    // +70, unknown
        $this->seedDeposit($user, 100, 33, self::T + 50, $game, $h('h'));
        $this->seedDeposit($user, 100, 44, self::T + 50, $game, $h('n'));
        $this->seedDeposit($user, 100, 5, self::T + 50, $game);
        $this->seedBuy($user, 100, 10, 0, self::T + 60, $game, ['side' => 'writeoff']);     // -1000
        $this->seedBuy($user, 100, 10, 1_600, self::T + 70, $game, ['side' => 'vendor']);   // +600
        DB::table('recipes')->insert(['user_id' => $user->id, 'game' => $game, 'item_id' => 100, 'name' => 'Recipe', 'cost_copper' => 7,
            'bought_at' => Utc::sql(self::T + 80), 'created_at' => now(), 'updated_at' => now()]);
        // The same sale in two houses with stock for one of them only.
        $this->seedBuy($user, 200, 5, 500, self::T, $game);
        $this->seedSale($user, 200, 5, 200, self::T + 90, $game, house: $h('n'));     // +500
        $this->seedSale($user, 200, 5, 200, self::T + 90, $game, house: $h('a'));     // own stock
    }

    public function test_the_split_adds_up_to_realized(): void
    {
        $user = $this->player();
        $this->ledger($user);
        $p = app(PositionsService::class)->forUser($user, Game::FOREVER);
        $rows = app(RealizedHousesService::class)->split(Game::FOREVER, $p->realizedEvents);

        $this->assertSame([
            ['house' => 'a', 'pnl' => -100, 'sales' => 1],
            ['house' => 'h', 'pnl' => 500 + 300 - 33, 'sales' => 2],
            ['house' => 'n', 'pnl' => 500 - 44, 'sales' => 1],
            ['house' => '', 'pnl' => 70 - 5 - 1000 + 600 - 7, 'sales' => 1],
        ], $rows);
        $this->assertSame($p->summary['realized'], array_sum(array_column($rows, 'pnl')));
        $this->assertSame([[self::T + 10, 500, true, 'h'], [self::T + 20, 300, true, 'h']], array_slice($p->realizedEvents, 0, 2));
    }

    public function test_houses_never_change_the_ledger_the_all_view_or_the_scoreboard(): void
    {
        $now = self::T + Utc::DAY;
        $seen = [];

        foreach ([true, false] as $houses) {
            $user = $this->player('forever,classic');
            $user->forceFill(['scoreboard_opt_in' => true, 'scoreboard_nickname' => $houses ? 'With' : 'Without'])->save();
            $this->ledger($user, $houses);
            $p = app(PositionsService::class)->forUser($user, Game::FOREVER);
            app(ScoreboardService::class)->rebuildFor($user, $now);
            $combined = app(CombinedService::class)->forUser($user, $now);

            $seen[] = [
                $p->positions, $p->summary, $p->recent,
                array_map(fn (array $e): array => array_slice($e, 0, 3), $p->realizedEvents),
                $combined['summary'], $combined['compare'], $combined['ranges'],
                DB::table('scoreboard_entries')->ownedBy($user)->orderBy('game')->orderBy('period')
                    ->get(['game', 'period', 'pnl_copper', 'sales_copper', 'units', 'flips'])->all(),
            ];
        }

        $this->assertEquals($seen[1], $seen[0]);
        $this->assertNotSame(0, $seen[0][1]['realized']);
    }

    public function test_the_dashboard_card(): void
    {
        $user = $this->player();
        $this->ledger($user);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder([self::TITLE, 'Alliance', 'Horde', 'Neutral', 'Unknown or not an auction', 'write-offs, vendor sales and recipes']);
    }

    public function test_the_last_row_and_its_note_go_when_every_event_has_a_house(): void
    {
        $user = $this->player();
        $this->seedBuy($user, 100, 10, 1_000, self::T, Game::FOREVER);
        $this->seedSale($user, 100, 1, 500, self::T + 10, Game::FOREVER, house: 'n');

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee(self::TITLE)->assertDontSee('Unknown or not an auction')->assertDontSee('The last row holds');
    }

    public function test_the_card_is_hidden_without_a_known_house_and_for_retail(): void
    {
        $user = $this->player();
        $this->ledger($user, houses: false);
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Realized over time')->assertDontSee(self::TITLE);

        $retail = $this->player('retail');
        $this->ledger($retail, game: Game::RETAIL);
        $this->actingAs($retail)->get(route('dashboard'))->assertOk()->assertSee('Realized over time')->assertDontSee(self::TITLE);
        $this->assertSame([], app(RealizedHousesService::class)->split(Game::FOREVER, []));
    }

    public function test_another_users_houses_stay_out(): void
    {
        $this->ledger($this->player());
        $user = $this->player();
        $this->ledger($user, houses: false);

        $this->assertSame([''], array_values(array_unique(array_column(app(PositionsService::class)->realizedEvents($user, Game::FOREVER), 3))));
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee(self::TITLE);
    }
}
