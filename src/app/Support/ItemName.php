<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ItemName
{
    private const MAX_LENGTH = 120;

    // items.name_source. The shared catalog shows Blizzard's names only: uploads name items per user
    // (user_item_names), and an older upload-written 'tsm' name is ignored until prices:names replaces it.
    public const SOURCE_NONE = 'none';

    public const SOURCE_TSM = 'tsm';

    public const SOURCE_BLIZZARD = 'blizzard';

    /** `i:238511::1:6710` -> `i:238511`; pets (`p:2843:1:3` -> `p:2843`) work the same way. */
    public static function baseId(string $itemString): string
    {
        $parts = explode(':', $itemString, 3);

        return count($parts) >= 2 ? $parts[0].':'.$parts[1] : $parts[0];
    }

    /** Numeric id for `i:123`, null for pets and anything else. */
    public static function numericId(string $baseId): ?int
    {
        return preg_match('/^i:(\d+)$/D', $baseId, $m) ? (int) $m[1] : null;
    }

    /** Id for text that is just an id ("242639" or "i:242639"), else null. Not range-checked. */
    public static function bareId(string $text): ?int
    {
        return preg_match('/^(?:i:)?(\d+)$/Di', $text, $m) ? (int) $m[1] : null;
    }

    /** What to show for an item whose name is not known yet. */
    public static function display(?string $name, int $id): string
    {
        return $name ?? 'Item #'.$id;
    }

    /**
     * Join the user's own learned names (and, retail only, the catalog) onto a query and select the
     * result as `name` (see nameSql()). Same precedence as forUser().
     */
    public static function joinUser(Builder $query, User $user, string $game, string $itemColumn, string $as = 'name'): Builder
    {
        return $query
            ->when(Game::market($game)->sharedCatalog(), fn ($q) => $q->leftJoin('items', fn ($j) => $j->on('items.id', '=', $itemColumn)
                ->where('items.name_source', self::SOURCE_BLIZZARD)))
            ->leftJoin('user_item_names as uin', fn ($j) => $j->on('uin.item_id', '=', $itemColumn)
                ->where('uin.user_id', $user->id)->where('uin.game', $game))
            ->selectRaw(self::nameSql($game).' as '.$as);
    }

    /**
     * joinUser() for rows of mixed games: the game comes from each row's $gameColumn. The catalog
     * joins only for rows whose game has the shared catalog. Adds the name as $as.
     */
    public static function joinUserByColumn(Builder $query, User $user, string $gameColumn, string $itemColumn, string $as = 'name'): Builder
    {
        $catalogGames = array_values(array_filter(Game::GAMES, fn (string $g) => Game::market($g)->sharedCatalog()));

        return $query
            ->leftJoin('items', fn ($j) => $j->on('items.id', '=', $itemColumn)
                ->where('items.name_source', self::SOURCE_BLIZZARD)->whereIn($gameColumn, $catalogGames))
            ->leftJoin('user_item_names as uin', fn ($j) => $j->on('uin.item_id', '=', $itemColumn)
                ->where('uin.user_id', $user->id)->on('uin.game', '=', $gameColumn))
            ->selectRaw('coalesce(uin.name, items.name) as '.$as);
    }

    /** The name column after joinUser(): the user's own first, then the retail catalog's Blizzard name (no catalog for other games). */
    public static function nameSql(string $game): string
    {
        return Game::market($game)->sharedCatalog() ? 'coalesce(uin.name, items.name)' : 'uin.name';
    }

    /**
     * Names for items: the user's own upload-learned names for the game first, then (retail only)
     * the shared catalog's Blizzard names. Ids without a name are absent.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function forUser(User $user, string $game, array $ids): array
    {
        $names = Game::market($game)->sharedCatalog() ? self::catalogNames($ids) : [];

        foreach (array_chunk(array_values(array_unique($ids)), Bulk::CHUNK) as $chunk) {
            foreach (DB::table('user_item_names')->ownedBy($user)->inGame($game)->whereIn('item_id', $chunk)->pluck('name', 'item_id') as $id => $name) {
                $names[(int) $id] = $name;
            }
        }

        return $names;
    }

    /**
     * Whose names the watchlist (list and add box) and alert mails use: null for the shared catalog
     * alone (Retail), never the user's own; the user's own in a game without a catalog.
     */
    public static function watchlistNamer(User $user, string $game): ?User
    {
        return Game::market($game)->sharedCatalog() ? null : $user;
    }

    /**
     * The catalog's names alone (Retail watchlist and alert mails). Ids without a name are absent.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function catalogNames(array $ids): array
    {
        $names = [];

        foreach (array_chunk(array_values(array_unique($ids)), Bulk::CHUNK) as $chunk) {
            foreach (self::catalog()->whereIn('id', $chunk)->whereNotNull('name')->pluck('name', 'id') as $id => $name) {
                $names[(int) $id] = $name;
            }
        }

        return $names;
    }

    /**
     * Items whose shown name (forUser()'s: the user's own for the game, else the retail catalog)
     * contains $query, case-insensitively, by name then id. The rule every item box suggests by.
     *
     * @return array<int, string>
     */
    public static function search(User $user, string $game, string $query, int $limit): array
    {
        $pattern = Sql::like(trim($query));
        $personal = DB::table('user_item_names')->ownedBy($user)->inGame($game);
        $matches = (clone $personal)->whereRaw(Sql::likeSql('name'), [$pattern])
            ->selectRaw('item_id as id, name');

        if (Game::market($game)->sharedCatalog()) {
            $matches->unionAll(self::catalog()->whereRaw(Sql::likeSql('name'), [$pattern])
                ->whereNotIn('id', $personal->select('item_id'))->select('id', 'name'));
        }

        $found = [];

        foreach ($matches->orderBy('name')->orderBy('id')->limit($limit)->get() as $row) {
            $found[(int) $row->id] = $row->name;
        }

        return $found;
    }

    /**
     * The item typed into an item box: an id ("242639", "i:242639") or an exact shown name (see
     * search()) that exactly one item has. Retail also takes a catalog name the user's own name
     * replaced, when no item shows that name and only one catalog item has it. Without a user, the
     * retail catalog alone. Not range-checked.
     *
     * @throws InvalidArgumentException
     */
    public static function resolve(?User $user, string $game, string $text): int
    {
        $text = trim($text);

        if (($id = self::bareId($text)) !== null) {
            return $id;
        }

        $ids = self::candidates($user, $game, [$text])[mb_strtolower($text)];

        if (count($ids) !== 1) {
            throw new InvalidArgumentException($ids === []
                ? "No item named \"{$text}\" is known yet. Use its item id."
                : "\"{$text}\" matches several items. Use its item id.");
        }

        return $ids[0];
    }

    /**
     * resolve()'s rule for many names at once: the ids each name could mean (exactly one is a
     * match; callers check, never guess). A few queries per chunk of names, whatever their number.
     *
     * @param  list<string>  $names
     * @return array<string, list<int>> lowercased trimmed name => ids
     */
    public static function candidates(?User $user, string $game, array $names): array
    {
        $names = array_values(array_unique(array_map(fn (string $n) => mb_strtolower(trim($n)), $names)));
        $personal = fn (): ?Builder => $user === null ? null : DB::table('user_item_names')->ownedBy($user)->inGame($game);
        $mine = $user === null ? [] : self::ownIdsByName($user, $game, $names);

        $catalog = Game::market($game)->sharedCatalog() ? self::idsByName($names) : [];
        $renamed = [];

        if ($user !== null && $catalog !== []) {
            foreach (array_chunk(array_merge(...array_values($catalog)), Bulk::CHUNK) as $chunk) {
                foreach ($personal()->whereIn('item_id', $chunk)->pluck('item_id') as $id) {
                    $renamed[(int) $id] = true;
                }
            }
        }

        $out = [];

        foreach ($names as $name) {
            $cat = $catalog[$name] ?? [];
            // The shown names: the user's own, else the catalog's. A catalog name the user's own
            // replaced still counts when nothing shows it and only one catalog item has it.
            $shown = array_values(array_unique([...$mine[$name] ?? [], ...array_filter($cat, fn (int $id) => ! isset($renamed[$id]))]));
            $out[$name] = $shown === [] && count($cat) === 1 ? $cat : $shown;
        }

        return $out;
    }

    /**
     * Catalog ids per Blizzard name, matched case-insensitively (lowercased on both sides, `name_lower` = lower(name), indexed: MariaDB's
     * collation ignores case already, SQLite's does not). A name is only usable when it maps to
     * exactly one id; callers check that, never guess.
     *
     * @param  list<string>  $names
     * @return array<string, list<int>> lowercased name => ids
     */
    public static function idsByName(array $names, bool $commoditiesOnly = false): array
    {
        $ids = [];

        foreach (array_chunk(array_values(array_unique(array_map('mb_strtolower', $names))), Bulk::CHUNK) as $chunk) {
            $q = self::catalog()->whereIn('name_lower', $chunk);

            foreach (($commoditiesOnly ? $q->where('is_commodity', 1) : $q)->get(['id', 'name']) as $item) {
                $ids[mb_strtolower($item->name)][] = (int) $item->id;
            }
        }

        return $ids;
    }

    /**
     * The shared catalog as every user sees it: Blizzard's names only. Anyone can upload, so a
     * name from an upload must never reach another user or claim an id.
     */
    public static function catalog(): Builder
    {
        return DB::table('items')->where('name_source', self::SOURCE_BLIZZARD);
    }

    /**
     * Ids an addon sale's item name could mean for its uploader (retail): the user's own names
     * plus Blizzard's commodity names. Exactly one is a match; callers never guess.
     *
     * @param  list<string>  $names
     * @return array<string, list<int>> lowercased name => ids
     */
    public static function saleIds(User $user, string $game, array $names): array
    {
        $names = array_values(array_unique(array_map('mb_strtolower', $names)));
        $ids = self::idsByName($names, commoditiesOnly: true);

        foreach (self::ownIdsByName($user, $game, $names) as $name => $own) {
            $ids[$name] = [...$ids[$name] ?? [], ...$own];
        }

        return array_map(fn (array $found) => array_values(array_unique($found)), $ids);
    }

    /**
     * The user's own ids per name for the game, matched on lower(name). $names come lowercased.
     *
     * @param  list<string>  $names
     * @return array<string, list<int>> lowercased name => ids
     */
    private static function ownIdsByName(User $user, string $game, array $names): array
    {
        $ids = [];

        foreach (array_chunk($names, Bulk::CHUNK) as $chunk) {
            foreach (DB::table('user_item_names')->ownedBy($user)->inGame($game)
                ->whereRaw('lower(name) in ('.Sql::placeholders(count($chunk)).')', $chunk)->get(['item_id', 'name']) as $r) {
                $ids[mb_strtolower($r->name)][] = (int) $r->item_id;
            }
        }

        return $ids;
    }

    /** Names arrive from user uploads, so they are untrusted. Null means "not a usable name". */
    public static function sanitize(string $name): ?string
    {
        return Bounds::text($name, self::MAX_LENGTH);
    }
}
