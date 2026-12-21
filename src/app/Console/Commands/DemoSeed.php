<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\GoldService;
use App\Services\IngestService;
use App\Services\TradesImportService;
use App\Services\TsmParser;
use App\Services\WatchlistService;
use App\Support\Bounds;
use App\Support\Bulk;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\Money;
use App\Support\Utc;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DemoSeed extends Command
{
    public const EMAIL = 'demo@demo.invalid';

    protected $signature = 'demo:seed';

    protected $description = 'Create (or reset) the read-only demo account from the anonymized sample data';

    public function handle(IngestService $ingest, TsmParser $parser, TradesImportService $trades, WatchlistService $watchlist, GoldService $gold): int
    {
        $lua = database_path('demo/TradeSkillMaster.lua');
        $csv = database_path('demo/trades.csv');

        if (! is_file($lua) || ! is_file($csv)) {
            $this->error('Sample data is missing from database/demo.');

            return self::FAILURE;
        }

        // The `.invalid` TLD cannot receive mail and the password is random and thrown away, so
        // nobody can sign in as the demo user except through the demo button.
        $user = DB::transaction(function () use ($lua, $csv, $ingest, $parser, $trades, $watchlist, $gold) {
            User::where('email', self::EMAIL)->get()->each->delete();

            $user = new User(['name' => 'Demo trader', 'email' => self::EMAIL, 'password' => Str::random(64), 'timezone' => 'UTC']);
            // Flagged demo (read-only) last: the services below refuse writes to a read-only user.
            $user->forceFill(['email_verified_at' => now()])->save();

            $contents = (string) file_get_contents($lua);

            // The shared catalog is Blizzard's alone, so the file's names become the demo user's own
            // (all of them, not just the items the upload touches): the demo reads the same before
            // the price fetch has named anything.
            $rows = [];

            foreach ($parser->parse($contents)->names as $base => $name) {
                $id = ItemName::numericId($base);
                $name = ItemName::sanitize($name);

                if ($id !== null && $name !== null && Bounds::validItemId($id)) {
                    $rows[] = ['user_id' => $user->id, 'game' => Game::RETAIL, 'item_id' => $id, 'name' => $name];
                }
            }

            Bulk::insertOrIgnore('user_item_names', $rows);

            $ingest->ingest($user, $contents, null, game: Game::RETAIL);
            $trades->import($user, (string) file_get_contents($csv), game: Game::RETAIL);

            // 90 days of gold so the dashboard chart has a line: a slow climb with some swing.
            $day = Utc::daysAgo(89);
            $gold->store($user, Game::RETAIL, array_map(fn (int $i) => [
                'time' => (string) ($day + $i * Utc::DAY),
                'copper' => (string) Money::round((180_000 + 1_400 * $i + 25_000 * sin($i / 6)) * Money::COPPER_PER_GOLD),
            ], range(0, 89)));

            $samples = DB::table('user_item_names')->ownedBy($user)->inGame(Game::RETAIL)
                ->whereIn('name', ['Arcane Wyrmfish', 'Void-Tempered Leather', 'Practically Pork'])->pluck('item_id');

            foreach ($samples as $id) {
                $watchlist->add($user, (int) $id, 'Sample', game: Game::RETAIL);
            }

            $user->forceFill(['is_demo' => true])->save();

            return $user;
        });

        $this->info('Demo account ready ('.self::EMAIL.'). Market numbers come from the shared price data.');

        return self::SUCCESS;
    }
}
