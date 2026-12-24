<?php

namespace App\Services;

use App\Models\Trade;
use App\Models\User;
use App\Support\AuctionHouse;
use App\Support\Bounds;
use App\Support\Bulk;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\Utc;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use InvalidArgumentException;

/**
 * Imports a trades CSV (`time,item,qty,cost,note`, and optionally `house`) as the user's buys. All-or-nothing: every
 * row is validated before anything is written, so a bad file never leaves a half-imported
 * ledger. Re-importing the same file, or the trades.csv export, adds nothing.
 *
 * A row's identity is game, time (to the second), item, quantity and cost (the note and
 * house are not part of it), plus how many identical rows came before it in the file. The nth identical row is a
 * duplicate when the user already has n or more such buys, however they were entered (hand,
 * paste, reconcile, import); craft vendor ingredients don't count, as the export leaves them out
 * and they go with their craft. So two identical lines in one file are two lots, and a later
 * file that lists the same lot twice adds exactly one more than a file that listed it once.
 * import_key stays as a backstop.
 */
class TradesImportService
{
    public const MAX_BYTES = 1024 * 1024;

    public const MAX_ROWS = 5000;

    /** Shown on the import page and offered as a download; a test keeps it importable. */
    public const TEMPLATE = <<<'CSV'
        time,item,qty,cost,note
        2026-10-12T10:51-06:00,i:238371,625,25231.25,Arcane Wyrmfish
        2026-10-24T09:34-06:00,i:242639,5351,"2,730g 82s",Practically Pork
        CSV;

    /** The same for a game with auction houses. */
    private const TEMPLATE_HOUSES = <<<'CSV'
        time,item,qty,cost,note,house
        2026-10-12T10:51-06:00,i:2770,20,1.25,Copper Ore,Horde
        2026-10-24T09:34-06:00,i:2589,40,"2g 82s",Linen Cloth,
        CSV;

    public static function template(string $game): string
    {
        return Game::market($game)->hasHouses() ? self::TEMPLATE_HOUSES : self::TEMPLATE;
    }

    public function __construct(private TradesCsvParser $parser) {}

    /**
     * @return array{new: int, duplicates: int}
     *
     * @throws InvalidArgumentException with a user-readable message
     */
    public function import(User $user, string $csv, string $game): array
    {
        $user->assertWritable();

        if (strlen($csv) > self::MAX_BYTES) {
            throw new InvalidArgumentException('That file is too large. Trade CSVs are limited to '.Number::fileSize(self::MAX_BYTES).'.');
        }

        // Excel's "CSV UTF-8" export starts with a BOM, which would corrupt the first header.
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);

        $trades = $this->parser->parse($csv, fn (array $names) => ItemName::candidates($user, $game, $names), new DateTimeZone($user->timezone), self::MAX_ROWS);

        $rows = [];
        $occurrence = [];
        $houses = Game::market($game)->hasHouses();
        $now = Utc::sql();

        foreach ($trades as $t) {
            $id = ItemName::numericId($t['item']);
            $problem = match (true) {
                $id === null => "only items (i:ID) can be traded, got \"{$t['item']}\"",
                // Most likely another game's file.
                $t['house'] !== AuctionHouse::UNKNOWN && ! $houses => Game::label($game).' has no separate auction houses, leave house empty',
                default => Bounds::tradeProblem($id, $t['qty'], $t['cost'], $t['ts']),
            };

            if ($problem !== null) {
                throw new InvalidArgumentException("line {$t['line']}: {$problem}.");
            }

            $base = $t['ts'].'|'.$t['item'].'|'.$t['qty'].'|'.$t['cost'];
            $n = $occurrence[$base] = ($occurrence[$base] ?? -1) + 1;

            $rows[] = [
                'user_id' => $user->id,
                'game' => $game,
                'item_id' => $id,
                'traded_at' => Utc::sql($t['ts']),
                'qty' => $t['qty'],
                'cost_copper' => $t['cost'],
                'side' => Trade::SIDE_BUY,
                'note' => Bounds::note($t['note']),
                'source' => Trade::SOURCE_CSV,
                'house' => $t['house'],
                'import_key' => sha1(Game::keyPrefix($game).$base.'|'.$n),
                'created_at' => $now,
                'updated_at' => $now,
                'match' => self::matchKey($t['ts'], $id, $t['qty'], $t['cost']),
                'nth' => $n,
            ];
        }

        $new = DB::transaction(function () use ($user, $game, $rows) {
            $held = $this->existing($user, $game, $rows);
            $fresh = array_values(array_filter($rows, fn (array $r) => $r['nth'] >= ($held[$r['match']] ?? 0)));

            return Bulk::insertOrIgnore('trades', array_map(fn (array $r) => array_diff_key($r, ['match' => 0, 'nth' => 0]), $fresh));
        });

        return ['new' => $new, 'duplicates' => count($rows) - $new];
    }

    /**
     * How many buys the user already has per match key (ts|item|qty|cost), in the file's span.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function existing(User $user, string $game, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $times = array_column($rows, 'traded_at');
        $span = [min($times), max($times)];
        $held = [];

        foreach (array_chunk(array_values(array_unique(array_column($rows, 'item_id'))), Bulk::CHUNK) as $items) {
            $found = Trade::ownedBy($user)->inGame($game)
                ->where('side', Trade::SIDE_BUY)
                ->whereNull('craft_id')
                ->whereIn('item_id', $items)
                ->whereBetween('traded_at', $span)
                ->toBase()
                ->get(['traded_at', 'item_id', 'qty', 'cost_copper']);

            foreach ($found as $t) {
                $key = self::matchKey(Utc::ts($t->traded_at), (int) $t->item_id, (int) $t->qty, (int) $t->cost_copper);
                $held[$key] = ($held[$key] ?? 0) + 1;
            }
        }

        return $held;
    }

    /** A buy's content key: the CSV line and the stored row it duplicates agree on it. */
    private static function matchKey(int $ts, int $item, int $qty, int $cost): string
    {
        return $ts.'|'.$item.'|'.$qty.'|'.$cost;
    }
}
