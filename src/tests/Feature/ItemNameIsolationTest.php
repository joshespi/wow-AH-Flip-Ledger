<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\IngestService;
use App\Services\WatchlistService;
use App\Support\Game;
use App\Support\ItemName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AddonFile;
use Tests\Support\SeedsMarketData;
use Tests\Support\TsmFile;
use Tests\TestCase;

/** The shared catalog is Blizzard's: one user's upload never changes the names another user sees or resolves. */
class ItemNameIsolationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMarketData;

    private User $alice;

    private User $mallory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedItem(100, 'Arcane Wyrmfish');                 // Blizzard
        $this->seedItem(200);                                     // created by a price snapshot, unnamed
        $this->seedItem(300, 'Planted Before The Fix', 'tsm');   // an older upload's name in the catalog

        $this->alice = User::factory()->create();
        $this->mallory = User::factory()->create();

        // Mallory copies a real item's name onto the unnamed one and renames the real one.
        app(IngestService::class)->ingest($this->mallory, TsmFile::make(
            sales: [['i:100', 1, 100, TsmFile::T0, 'Auction'], ['i:200', 1, 100, TsmFile::T0, 'Auction']],
            inventory: ['i:300' => 1],
            names: ['i:100' => 'Junk', 'i:200' => 'Arcane Wyrmfish', 'i:300' => 'Planted Before The Fix'],
        ), null, game: Game::RETAIL);
    }

    public function test_another_users_upload_does_not_change_shown_names(): void
    {
        $this->assertSame([100 => 'Arcane Wyrmfish'], ItemName::forUser($this->alice, Game::RETAIL, [100, 200, 300]));
        $this->assertSame([100 => 'Arcane Wyrmfish'], ItemName::search($this->alice, Game::RETAIL, 'Arcane', 10));
        $this->assertSame([], ItemName::search($this->alice, Game::RETAIL, 'Planted', 10));

        $this->assertDatabaseHas('items', ['id' => 200, 'name' => null]);
        $this->assertDatabaseHas('items', ['id' => 100, 'name' => 'Arcane Wyrmfish', 'name_source' => 'blizzard']);

        // The uploader sees their own names, and only they do.
        $this->assertSame([100 => 'Junk', 200 => 'Arcane Wyrmfish', 300 => 'Planted Before The Fix'], ItemName::forUser($this->mallory, Game::RETAIL, [100, 200, 300]));
    }

    public function test_another_users_upload_does_not_change_what_resolves(): void
    {
        $this->assertSame(100, ItemName::resolve($this->alice, Game::RETAIL, 'Arcane Wyrmfish'));
        $this->assertSame(100, ItemName::resolve(null, Game::RETAIL, 'arcane wyrmfish'));
        $this->assertSame(['arcane wyrmfish' => [100]], ItemName::candidates($this->alice, Game::RETAIL, ['Arcane Wyrmfish']));

        $this->expectException(InvalidArgumentException::class);
        ItemName::resolve($this->alice, Game::RETAIL, 'Planted Before The Fix');
    }

    public function test_another_users_upload_does_not_change_sale_name_matching(): void
    {
        $upload = app(IngestService::class)->ingest($this->alice, AddonFile::make([], [], unresolved: [
            'sale|'.TsmFile::T0.'|Whisperwind|Arcane Wyrmfish|2|166000|8300',
            'sale|'.TsmFile::T0.'|Whisperwind|Planted Before The Fix|1|1000|50',
        ]), null, game: Game::RETAIL);

        $this->assertSame(1, $upload->counts['sales']['new']);
        $this->assertSame([100], DB::table('tsm_sales')->where('user_id', $this->alice->id)->pluck('item_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_watchlist_and_its_alerts_show_only_blizzard_names(): void
    {
        $watchlist = app(WatchlistService::class);

        foreach ([100, 200, 300] as $id) {
            $watchlist->add($this->alice, $id, null, game: Game::RETAIL);
            $watchlist->add($this->mallory, $id, null, game: Game::RETAIL);
        }

        $this->assertSame(['Arcane Wyrmfish', 'Item #200', 'Item #300'], array_column($watchlist->rows($this->alice, Game::RETAIL), 'name'));
        $this->assertSame(['Arcane Wyrmfish', 'Item #200', 'Item #300'], array_column($watchlist->rows($this->mallory, Game::RETAIL), 'name'), 'not even the uploader\'s own');

        $this->actingAs($this->alice)->get('/market')->assertOk()
            ->assertSee('Item #200')->assertDontSee('Planted Before The Fix')->assertDontSee('Junk');
    }

    public function test_sale_ids_use_own_names_for_the_game_and_blizzard_commodity_names(): void
    {
        $this->seedItem(400, 'Gear Piece', commodity: false);
        DB::table('user_item_names')->insert([
            ['user_id' => $this->alice->id, 'item_id' => 500, 'game' => Game::RETAIL, 'name' => 'Own Herb'],
            ['user_id' => $this->alice->id, 'item_id' => 100, 'game' => Game::RETAIL, 'name' => 'Arcane Wyrmfish'],
            ['user_id' => $this->alice->id, 'item_id' => 600, 'game' => Game::RETAIL, 'name' => 'gear piece'],
            ['user_id' => $this->alice->id, 'item_id' => 700, 'game' => Game::FOREVER, 'name' => 'Forever Only'],
            ['user_id' => $this->mallory->id, 'item_id' => 800, 'game' => Game::RETAIL, 'name' => 'Own Herb'],
        ]);

        $ids = ItemName::saleIds($this->alice, Game::RETAIL, ['OWN HERB', 'Arcane Wyrmfish', 'Gear Piece', 'Forever Only', 'Planted Before The Fix']);

        $this->assertSame([500], $ids['own herb'], 'own name, case-insensitive; another user\'s is ignored');
        $this->assertSame([100], $ids['arcane wyrmfish'], 'an own name for the catalog\'s id counts once');
        $this->assertSame([600], $ids['gear piece'], 'a non-commodity catalog name is no sale match');
        $this->assertArrayNotHasKey('forever only', $ids, 'another game\'s own name is not used');
        $this->assertArrayNotHasKey('planted before the fix', $ids, 'a non-Blizzard catalog name is not used');
    }
}
