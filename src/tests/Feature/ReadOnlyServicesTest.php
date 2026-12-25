<?php

namespace Tests\Feature;

use App\Models\Trade;
use App\Models\User;
use App\Models\WatchlistItem;
use App\Services\DeviceLinkService;
use App\Services\RecipesService;
use App\Services\ReconcileService;
use App\Services\TradesImportService;
use App\Services\TradesService;
use App\Services\WatchlistService;
use App\Support\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SeedsUserRows;
use Tests\TestCase;

/** The write services refuse a read-only user themselves, not only through attempt(). */
class ReadOnlyServicesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsUserRows;

    private const T = 1_791_823_860;

    /** @return array<string, array{callable(User): mixed}> */
    public static function writes(): array
    {
        $t = self::T;

        return [
            'trade add' => [fn (User $u) => app(TradesService::class)->add($u, 100, 1, 100, $t, null, game: Game::RETAIL)],
            'trade adjust' => [fn (User $u) => app(TradesService::class)->adjust($u, 100, 1, $t, null, game: Game::RETAIL)],
            'trade correctHeld' => [fn (User $u) => app(TradesService::class)->correctHeld($u, 100, 0, Trade::SIDE_ADJUST, null, game: Game::RETAIL)],
            'trade addCraft' => [fn (User $u) => app(TradesService::class)->addCraft($u, 400, 1, [['item' => 300, 'qty' => 1, 'vendor' => 5]], $t, null, game: Game::RETAIL)],
            'trade repeatCraft' => [fn (User $u) => app(TradesService::class)->repeatCraft($u, 1, 1, $t, Game::RETAIL)],
            'trade deleteCraft' => [fn (User $u) => app(TradesService::class)->deleteCraft($u, 1)],
            'trade updateCraftTime' => [fn (User $u) => app(TradesService::class)->updateCraftTime($u, 1, $t)],
            'trade update' => [fn (User $u) => app(TradesService::class)->update($u, 1, 100, 1, 100, $t, null)],
            'trade delete' => [fn (User $u) => app(TradesService::class)->delete($u, 1)],
            'trade deleteCorrection' => [fn (User $u) => app(TradesService::class)->deleteCorrection($u, 1)],
            'trade updateCorrection' => [fn (User $u) => app(TradesService::class)->updateCorrection($u, 1, 1, Trade::SIDE_ADJUST, null)],
            'trade addPasted' => [fn (User $u) => app(TradesService::class)->addPasted($u, 'You won an auction for [Ore] x2', $t, game: Game::RETAIL)],
            'recipe add' => [fn (User $u) => app(RecipesService::class)->add($u, 'Plans', 400, 100, $t, null, game: Game::RETAIL)],
            'recipe update' => [fn (User $u) => app(RecipesService::class)->update($u, 1, 'Plans', 400, 100, $t, null)],
            'recipe delete' => [fn (User $u) => app(RecipesService::class)->delete($u, 1)],
            'watch add' => [fn (User $u) => app(WatchlistService::class)->add($u, 100, null, game: Game::RETAIL)],
            'watch update' => [fn (User $u) => app(WatchlistService::class)->update($u, 1, '', '', null, null)],
            'watch remove' => [fn (User $u) => app(WatchlistService::class)->remove($u, 1)],
            'watch move' => [fn (User $u) => app(WatchlistService::class)->move($u, 1, 1)],
            'reconcile accept' => [fn (User $u) => app(ReconcileService::class)->accept($u, 1)],
            'reconcile acceptVendored' => [fn (User $u) => app(ReconcileService::class)->acceptVendored($u, 1, 5)],
            'reconcile acceptMany' => [fn (User $u) => app(ReconcileService::class)->acceptMany($u, [1])],
            'reconcile acceptVendoredMany' => [fn (User $u) => app(ReconcileService::class)->acceptVendoredMany($u, [1])],
            'reconcile ignore' => [fn (User $u) => app(ReconcileService::class)->ignore($u, 1)],
            'reconcile ignoreMany' => [fn (User $u) => app(ReconcileService::class)->ignoreMany($u, [1])],
            'reconcile reopen' => [fn (User $u) => app(ReconcileService::class)->reopen($u, Game::RETAIL, sha1('seeded'))],
            'pc approve' => [fn (User $u) => app(DeviceLinkService::class)->approve($u, 'AAAA-AAAA')],
            'pc cancel' => [fn (User $u) => app(DeviceLinkService::class)->cancel($u, 'AAAA-AAAA')],
            'pc disconnect' => [fn (User $u) => app(DeviceLinkService::class)->disconnect($u, 1)],
            'trades import' => [fn (User $u) => app(TradesImportService::class)->import($u, "item_id,qty,cost,time\n100,1,100,2026-10-01 00:00\n", game: Game::RETAIL)],
        ];
    }

    #[DataProvider('writes')]
    public function test_the_demo_user_is_refused_by_the_service(callable $write): void
    {
        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();

        $this->assertRefused($demo, $write, 'demo is read-only');
    }

    #[DataProvider('writes')]
    public function test_an_impersonated_user_is_refused_by_the_service(callable $write): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $session = new Store('test', new ArraySessionHandler(10));
        $session->put('impersonator_id', $admin->id);
        $request = Request::create('/');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        Auth::login($user);

        $this->assertTrue($user->readOnly());
        $this->assertRefused($user, $write, 'as an admin');
    }

    private function assertRefused(User $user, callable $write, string $message): void
    {
        $counts = fn () => [Trade::count(), WatchlistItem::count()];
        $before = $counts();

        try {
            $write($user);
            $this->fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertSame($before, $counts());
    }

    public function test_demo_seed_still_writes_the_demo_account(): void
    {
        $this->artisan('demo:seed')->assertSuccessful();

        $demo = User::where('is_demo', true)->sole();
        $this->assertTrue($demo->readOnly());
        $this->assertGreaterThan(0, Trade::ownedBy($demo)->count());
        $this->assertGreaterThan(0, WatchlistItem::ownedBy($demo)->count());
    }
}
