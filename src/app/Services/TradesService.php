<?php

namespace App\Services;

use App\Models\Recipe;
use App\Models\Trade;
use App\Models\User;
use App\Support\AuctionHouse;
use App\Support\Bounds;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\Money;
use App\Support\Sql;
use App\Support\Utc;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The user's hand-entered buys: add, edit, delete and the chat-line paste. Every write is
 * scoped to the user, so another user's trade id is simply "not found".
 */
class TradesService
{
    public const MAX_INGREDIENTS = 20;

    public function __construct(private TradesPasteParser $paste, private PositionsService $positions) {}

    /**
     * The trades page list: every trade row of the game, newest first, with the shown item name
     * (`name`) and `vendored` (a reconciled buy's vendor sales, for the delete warning). $search
     * matches the name; only a bare id ("242639", "i:242639") also matches by id, so "Tier 3"
     * doesn't match item 3.
     */
    public function list(User $user, string $game, string $search = ''): Builder
    {
        $q = trim($search);
        $id = ItemName::bareId($q);

        return ItemName::joinUser(
            DB::table('trades')
                ->ownedBy($user, 'trades.user_id')->inGame($game, 'trades.game')
                ->select('trades.id', 'trades.item_id', 'trades.traded_at', 'trades.qty', 'trades.cost_copper', 'trades.note', 'trades.source', 'trades.side', 'trades.craft_id', 'trades.house'),
            $user, $game, 'trades.item_id')
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereRaw(Sql::likeSql(ItemName::nameSql($game)), [Sql::like($q)])
                ->when($id !== null && Bounds::validItemId($id), fn ($w) => $w->orWhere('trades.item_id', $id))))
            ->orderByDesc('trades.traded_at')->orderByDesc('trades.id')
            // A reconciled buy with a vendor sale (same tsm_ref), so the delete warning can say so.
            ->selectSub(DB::table('trades as v')->whereColumn('v.user_id', 'trades.user_id')->whereColumn('v.game', 'trades.game')
                ->whereColumn('v.tsm_ref', 'trades.tsm_ref')->where('v.side', Trade::SIDE_VENDOR)->selectRaw('count(*)'), 'vendored');
    }

    /**
     * "i:242639", "242639" or an exact item name that matches exactly one item. With a user, by
     * the names that user's item boxes show in $game (ItemName::resolve()); without one
     * (the Retail watchlist), by $game's catalog alone.
     *
     * @throws InvalidArgumentException
     */
    public function resolveItem(string $text, ?User $user, string $game): int
    {
        // Range-checked by the write that uses it.
        return ItemName::resolve($user, $game, $text);
    }

    /**
     * @param  string  $house  the auction house it was bought from (AuctionHouse code; UNKNOWN when not said)
     *
     * @throws InvalidArgumentException
     */
    public function add(User $user, int $itemId, int $qty, int $cost, int $ts, ?string $note, string $game, string $source = Trade::SOURCE_MANUAL, ?string $tsmRef = null, string $house = AuctionHouse::UNKNOWN): Trade
    {
        $user->assertWritable();

        return $this->create($user, Trade::SIDE_BUY, $itemId, $qty, $cost, $ts, $note, $source, $tsmRef, $game, house: self::house($house, $game));
    }

    /**
     * Removes qty units at average cost with no P/L: a correction for stock the log counted but
     * the user never held (see LedgerService).
     *
     * @throws InvalidArgumentException
     */
    public function adjust(User $user, int $itemId, int $qty, int $ts, ?string $note, string $game): Trade
    {
        $user->assertWritable();

        return $this->create($user, Trade::SIDE_ADJUST, $itemId, $qty, 0, $ts, $note, Trade::SOURCE_SYSTEM, null, $game);
    }

    /**
     * Sells all of the buy $makeBuy returns (of $item in $game; recorded in this transaction, e.g.
     * reconcile's accept, or an existing one) to a vendor at $unitProceeds copper each, at the
     * buy's time: removed at average cost, the difference is realized P/L (see LedgerService). It
     * takes the buy's tsm_ref, so delete() of the buy takes this with it. One later-craft check
     * runs around both writes: the vendor row is backdated to the buy and can take units a later
     * craft used, but a new buy and its sale net to zero, so a check after the buy alone could
     * refuse a craft that was short anyway.
     *
     * @param  callable(): Trade  $makeBuy
     * @return Trade the vendor row
     *
     * @throws InvalidArgumentException
     */
    public function vendorBuy(User $user, string $game, int $item, callable $makeBuy, int $unitProceeds): Trade
    {
        $user->assertWritable();

        // MAX_PRICE x MAX_QTY fits in an int, so the total can't overflow; create() bounds it.
        if (! Bounds::validPrice($unitProceeds)) {
            throw new InvalidArgumentException('Enter what the vendor paid for each, at most '.Bounds::gold(Bounds::MAX_PRICE).' gold.');
        }

        return DB::transaction(function () use ($user, $game, $item, $makeBuy, $unitProceeds) {
            $this->lockStock($user);

            return $this->keepLaterCrafts($user, $game, [$item], function () use ($user, $game, $item, $makeBuy, $unitProceeds): Trade {
                $buy = $makeBuy();

                if ((int) $buy->item_id !== $item || $buy->game !== $game) {
                    throw new \LogicException('vendorBuy: the buy is not the item and game checked.');
                }

                return $this->create($user, Trade::SIDE_VENDOR, (int) $buy->item_id, (int) $buy->qty, $unitProceeds * (int) $buy->qty,
                    Utc::ts($buy->getRawOriginal('traded_at')), null, Trade::SOURCE_MANUAL, $buy->tsm_ref, $buy->game);
            });
        });
    }

    /**
     * Brings the ledger's held quantity down to $held now, by one correction ($side, one of
     * Trade::HOLDING_CORRECTIONS) for the difference. Stock can only be removed here; more stock is
     * a buy, and a vendor sale goes through vendorBuy().
     *
     * @throws InvalidArgumentException
     */
    public function correctHeld(User $user, int $itemId, int $held, string $side, ?string $note, string $game): Trade
    {
        $user->assertWritable();

        $this->holdingSide($side);

        return DB::transaction(function () use ($user, $itemId, $held, $side, $note, $game) {
            $this->lockStock($user);
            $current = $this->positions->held($user, $itemId, $game);

            if ($current === 0) {
                throw new InvalidArgumentException('The ledger holds none of this item.');
            }

            if ($held < 0 || $held >= $current) {
                throw new InvalidArgumentException('Held must be less than '.number_format($current).'. To add stock, add a buy.');
            }

            return $this->create($user, $side, $itemId, $current - $held, 0, time(), $note, Trade::SOURCE_MANUAL, null, $game);
        });
    }

    /**
     * Records a craft: each ingredient is used up at its average cost (no P/L) and $qtyMade of
     * $productId come in at the sum (see LedgerService). A vendor ingredient (a unit price in
     * copper) is bought in the same step; any other must already be held in full. All or nothing.
     *
     * @param  list<array{item: int, qty: int, vendor: ?int}>  $ingredients
     *
     * @throws InvalidArgumentException
     */
    public function addCraft(User $user, int $productId, int $qtyMade, array $ingredients, int $ts, ?string $note, string $game, ?int $recipeId = null): Trade
    {
        $user->assertWritable();

        if ($recipeId !== null && ! Recipe::ownedBy($user)->inGame($game)->where('item_id', $productId)->whereKey($recipeId)->exists()) {
            throw new InvalidArgumentException('Pick one of your recipes for this item.');
        }

        $problems = $this->craftProblems($productId, $qtyMade, $ingredients, $ts);
        $problem = $problems['form'] ?? array_values($problems['rows'])[0] ?? null;
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return DB::transaction(function () use ($user, $productId, $qtyMade, $ingredients, $ts, $note, $game, $recipeId) {
            $this->lockStock($user);
            $fromStock = array_column(array_filter($ingredients, fn (array $i): bool => $i['vendor'] === null), 'item');
            $stock = $fromStock === [] ? [] : $this->positions->stockForCraft($user, $ts, $game, $fromStock);
            foreach ($ingredients as $i) {
                if ($i['vendor'] === null && ($stock[$i['item']] ?? 0) < $i['qty']) {
                    throw new InvalidArgumentException('The ledger has fewer than '.number_format($i['qty']).' of item '.$i['item'].' at the craft time. Check when you recorded the ingredient buy, or enter the price if it came from a vendor.');
                }
            }

            return $this->keepLaterCrafts($user, $game, $fromStock, function () use ($user, $productId, $qtyMade, $ingredients, $ts, $note, $game, $recipeId): Trade {
                $made = $this->create($user, Trade::SIDE_CRAFTIN, $productId, $qtyMade, 0, $ts, $note, Trade::SOURCE_MANUAL, null, $game);
                $made->update(['craft_id' => $made->id, 'recipe_id' => $recipeId]);

                foreach ($ingredients as $i) {
                    if ($i['vendor'] !== null) {
                        $this->create($user, Trade::SIDE_BUY, $i['item'], $i['qty'], $i['vendor'] * $i['qty'], $ts, null, Trade::SOURCE_CRAFT, null, $game, $made->id);
                    }

                    $this->create($user, Trade::SIDE_CRAFTOUT, $i['item'], $i['qty'], 0, $ts, null, Trade::SOURCE_MANUAL, null, $game, $made->id);
                }

                return $made;
            });
        });
    }

    /**
     * Shared draft and save checks. Null item, quantity and time are unfinished draft fields.
     * Stock and recipe checks still run against the database when saving.
     *
     * @param  list<array{item: ?int, qty: ?int, vendor: ?int}>  $ingredients
     * @param  array<int, bool>  $vendorRows  draft rows that need a price even when it is unreadable
     * @return array{form: ?string, rows: array<int, string>}
     */
    public function craftProblems(?int $product, ?int $made, array $ingredients, ?int $ts, array $vendorRows = []): array
    {
        $time = $ts ?? time();
        $items = array_filter(array_column($ingredients, 'item'), static fn (?int $item): bool => $item !== null);
        $form = match (true) {
            $ingredients === [] => 'Add at least one ingredient.',
            count($ingredients) > self::MAX_INGREDIENTS => 'A craft can have at most '.self::MAX_INGREDIENTS.' ingredients.',
            in_array($product, $items, true), count($items) !== count(array_unique($items)) => 'List each ingredient once, and not the item you are making.',
            default => self::tradeProblem($product ?? 1, $made ?? 1, 0, $time),
        };

        $rows = [];
        foreach ($ingredients as $n => ['item' => $item, 'qty' => $qty, 'vendor' => $vendor]) {
            if ((($vendorRows[$n] ?? false) && $vendor === null) || ($vendor !== null && ! Bounds::validPrice($vendor))) {
                $rows[$n] = 'Enter the vendor price of each ingredient, at most '.Bounds::gold(Bounds::MAX_PRICE).' gold.';

                continue;
            }

            // Only multiply quantities that fit the trade bounds.
            $spend = $qty >= 1 && $qty <= Bounds::MAX_QTY ? ($vendor ?? 0) * $qty : 0;
            if (($problem = self::tradeProblem($item ?? 1, $qty ?? 1, $spend, $time)) !== null) {
                $rows[$n] = $problem;
            }
        }

        return ['form' => $form, 'rows' => $rows];
    }

    private static function tradeProblem(int $item, int $qty, int $spend, int $ts): ?string
    {
        $problem = Bounds::tradeProblem($item, $qty, $spend, $ts);

        return $problem === null ? null : ucfirst($problem).'.';
    }

    /**
     * Runs $write (inside the caller's transaction, after lockStock()) and refuses it when it
     * leaves another recorded craft shorter of one of $items than before: a backdated craft, or
     * a buy shrunk, moved or deleted, would otherwise take units a later craft already used, and
     * that craft's product would be costed low. Shortages that were already there don't block
     * it. When $write returns a craft row, that craft itself is not checked. Items no craft uses
     * skip both replays.
     *
     * @template T
     *
     * @param  list<int>  $items
     * @param  callable(): T  $write
     * @return T
     *
     * @throws InvalidArgumentException
     */
    private function keepLaterCrafts(User $user, string $game, array $items, callable $write): mixed
    {
        // Only another craft's own rows can go short; $write adds none of those.
        if ($items === [] || ! Trade::ownedBy($user)->inGame($game)->where('side', Trade::SIDE_CRAFTOUT)->whereIn('item_id', $items)->exists()) {
            return $write();
        }

        $before = $this->positions->craftShortages($user, $game, $items);
        $result = $write();
        $own = $result instanceof Trade ? (int) $result->craft_id : 0;
        $worse = [];

        foreach ($this->positions->craftShortages($user, $game, $items) as $id => $short) {
            foreach ($short as $item => $units) {
                if ($id !== $own && $units > ($before[$id][$item] ?? 0)) {
                    $worse[$id] ??= $item;
                }
            }
        }

        if ($worse !== []) {
            $made = Trade::ownedBy($user)->where('side', Trade::SIDE_CRAFTIN)->whereIn('craft_id', array_keys($worse))
                ->orderBy('traded_at')->orderBy('id')->firstOrFail();
            $item = $worse[(int) $made->craft_id];
            $names = ItemName::forUser($user, $game, [$item, (int) $made->item_id]);

            throw new InvalidArgumentException('That would leave your craft of '.ItemName::display($names[$made->item_id] ?? null, (int) $made->item_id)
                .' on '.$user->local($made->traded_at)->format('M j, Y H:i').' short of '.ItemName::display($names[$item] ?? null, $item)
                .'. Check the craft times, or record more of that ingredient first.');
        }

        return $result;
    }

    public function repeatCraft(User $user, int $craftId, int $qtyMade, int $ts, string $game): Trade
    {
        $user->assertWritable();

        $rows = Trade::ownedBy($user)->inGame($game)->where('craft_id', $craftId)->get();
        $product = $rows->firstWhere('side', Trade::SIDE_CRAFTIN);
        if ($product === null) {
            throw new InvalidArgumentException('That craft no longer exists.');
        }

        $buys = $rows->where('side', Trade::SIDE_BUY)->keyBy('item_id');
        $ingredients = [];
        foreach ($rows->where('side', Trade::SIDE_CRAFTOUT) as $used) {
            $scaled = $used->qty * $qtyMade;
            if ($scaled % $product->qty !== 0) {
                throw new InvalidArgumentException('Choose an output quantity that uses whole units of every ingredient.');
            }

            $buy = $buys->get($used->item_id);
            $ingredients[] = ['item' => (int) $used->item_id, 'qty' => intdiv($scaled, $product->qty), 'vendor' => $buy ? Money::unit($buy->cost_copper, $buy->qty) : null];
        }

        return $this->addCraft($user, $product->item_id, $qtyMade, $ingredients, $ts, $product->note, $game, $product->recipe_id);
    }

    /**
     * Takes the whole craft: what it made, what it used and the vendor buys it brought in. Refused
     * when another craft used its product and would go short (keepLaterCrafts()).
     *
     * @throws InvalidArgumentException
     */
    public function deleteCraft(User $user, int $craftId): void
    {
        $user->assertWritable();

        DB::transaction(function () use ($user, $craftId) {
            $this->lockStock($user);
            $rows = Trade::ownedBy($user)->where('craft_id', $craftId)->get();

            abort_if($rows->isEmpty(), 404);

            // All rows of a craft share its game. Only its product leaves stock when deleted: the
            // ingredients come back, and a vendor buy nets to zero with the use it was bought for.
            $product = $rows->firstWhere('side', Trade::SIDE_CRAFTIN);
            $this->keepLaterCrafts($user, $rows->first()->game, $product ? [(int) $product->item_id] : [],
                fn () => Trade::ownedBy($user)->where('craft_id', $craftId)->delete());
        });

        ScoreboardService::markStale($user);
    }

    /**
     * Moves a whole craft (product, ingredient use, vendor buys) to $ts. Held ingredients must
     * still be in stock just before the new time, and no other craft may end up shorter of an
     * ingredient or of the product (keepLaterCrafts()); all or nothing. Sales are not re-checked:
     * one the move leaves uncovered counts as own stock.
     *
     * @throws InvalidArgumentException
     */
    public function updateCraftTime(User $user, int $craftId, int $ts): void
    {
        $user->assertWritable();

        if (! Bounds::plausibleTime($ts)) {
            throw new InvalidArgumentException('Time is outside the plausible range.');
        }

        DB::transaction(function () use ($user, $craftId, $ts) {
            $this->lockStock($user);
            $rows = Trade::ownedBy($user)->where('craft_id', $craftId)->get();

            abort_if($rows->isEmpty(), 404);

            $game = $rows->first()->game;
            $vendored = $rows->where('side', Trade::SIDE_BUY)->map(fn (Trade $t): int => (int) $t->item_id)->all();
            $held = $rows->where('side', Trade::SIDE_CRAFTOUT)->reject(fn (Trade $t): bool => in_array((int) $t->item_id, $vendored, true));
            $product = $rows->firstWhere('side', Trade::SIDE_CRAFTIN);
            // The product too: a craft moved later can leave one that used its output short.
            $items = array_values(array_unique([...$held->map(fn (Trade $t): int => (int) $t->item_id)->all(), ...($product ? [(int) $product->item_id] : [])]));

            $this->keepLaterCrafts($user, $game, $items, function () use ($user, $craftId, $ts, $held, $game, $rows): Trade {
                Trade::ownedBy($user)->where('craft_id', $craftId)->update(['traded_at' => Utc::sql($ts)]);

                // One replay for every held ingredient.
                $stock = $held->isEmpty() ? [] : $this->positions->stockForCraft($user, $ts - 1, $game, $held->map(fn (Trade $t): int => (int) $t->item_id)->values()->all());

                foreach ($held as $out) {
                    $item = (int) $out->item_id;

                    if (($stock[$item] ?? 0) < $out->qty) {
                        $name = ItemName::display(ItemName::forUser($user, $game, [$item])[$item] ?? null, $item);

                        throw new InvalidArgumentException('The ledger has fewer than '.number_format($out->qty).' of '.$name.' before that time. Check when you recorded the ingredient buy.');
                    }
                }

                return $rows->first();
            });
        });
    }

    public function deleteCorrection(User $user, int $id): void
    {
        $user->assertWritable();

        Trade::ownedBy($user)->whereIn('side', Trade::CORRECTIONS)->findOrFail($id)->delete();
        ScoreboardService::markStale($user);
    }

    /**
     * Changes a holding correction's units removed, kind and note; its time stays. It can remove
     * at most what the ledger would hold now without it. Vendor sales follow their buy instead.
     *
     * @throws InvalidArgumentException
     */
    public function updateCorrection(User $user, int $id, int $qty, string $side, ?string $note): Trade
    {
        $user->assertWritable();

        $this->holdingSide($side);

        return DB::transaction(function () use ($user, $id, $qty, $side, $note) {
            $this->lockStock($user);
            $trade = Trade::ownedBy($user)->whereIn('side', Trade::HOLDING_CORRECTIONS)->lockForUpdate()->findOrFail($id);

            if ($qty < 1) {
                throw new InvalidArgumentException('Removed must be at least 1. To remove none, undo the correction.');
            }

            $item = (int) $trade->item_id;
            $ts = Utc::ts($trade->getRawOriginal('traded_at'));

            // Removing no more than before always fits. More must have been held at its time (the
            // replay removes only what is there) and must not take the holding below zero now.
            if ($qty > (int) $trade->qty) {
                $max = min($this->positions->heldForCraft($user, $item, $ts, $trade->game),
                    $this->positions->held($user, $item, $trade->game) + (int) $trade->qty);

                if ($qty > $max) {
                    throw new InvalidArgumentException('Removed must be at most '.number_format($max).'.');
                }
            }

            // Removing more at its time can take units a later craft used; less or a new kind cannot.
            return $this->keepLaterCrafts($user, $trade->game, $qty > (int) $trade->qty ? [$item] : [], function () use ($trade, $item, $qty, $ts, $note, $side): Trade {
                $trade->update($this->attributes($item, $qty, 0, $ts, $note) + ['side' => $side]);

                return $trade;
            });
        });
    }

    /**
     * Serializes a user's writes that check or remove held stock, so two of them can't both claim
     * the same units. Call first inside the transaction: the reads after it then see the last
     * holder's commit. Always the user row, before any other row lock (reconcile locks its
     * candidate first, but nothing holding this lock then waits on a candidate). Ingest takes no
     * part: a sale uploaded mid-write is the same as one uploaded just after, which later checks
     * never revisit either.
     */
    private function lockStock(User $user): void
    {
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
    }

    /** @throws InvalidArgumentException */
    private function holdingSide(string $side): void
    {
        if (! Trade::isHoldingCorrection($side)) {
            throw new InvalidArgumentException('Pick what happened to the rest.');
        }
    }

    /**
     * A vendored buy's vendor sale follows it (item, qty, time; same price each), so it never
     * sells stock the buy no longer brings in.
     *
     * @param  string|null  $house  an AuctionHouse code, UNKNOWN to clear it; null keeps the stored one
     *
     * @throws InvalidArgumentException
     */
    public function update(User $user, int $id, int $itemId, int $qty, int $cost, int $ts, ?string $note, ?string $house = null): Trade
    {
        $user->assertWritable();

        $attributes = $this->attributes($itemId, $qty, $cost, $ts, $note);

        return DB::transaction(function () use ($user, $id, $attributes, $itemId, $qty, $ts, $house) {
            $this->lockStock($user);
            $trade = Trade::ownedBy($user)->findOrFail($id);

            if ($trade->side !== Trade::SIDE_BUY) {
                throw new InvalidArgumentException('Only buys can be edited.');
            }

            if ($trade->craft_id !== null) {
                throw new InvalidArgumentException('This belongs to a craft. Delete the whole craft.');
            }

            if ($house !== null) {
                $attributes['house'] = self::house($house, $trade->game);
            }

            // Fewer units, a later time or another item can leave a later craft short.
            return $this->keepLaterCrafts($user, $trade->game, array_values(array_unique([(int) $trade->item_id, $itemId])), function () use ($user, $trade, $attributes, $itemId, $qty, $ts): Trade {
                if (($vendor = $this->vendorOf($user, $trade)) !== null) {
                    // vendorBuy() stored unit x qty, so this division is exact.
                    $unit = Money::unit((int) $vendor->cost_copper, (int) $vendor->qty);
                    $vendor->update($this->attributes($itemId, $qty, $unit * $qty, $ts, $vendor->note));
                }

                $trade->update($attributes);

                return $trade;
            });
        });
    }

    /**
     * A buy takes the vendor sale booked with it: left alone it would sell other stock. A
     * reconciled buy puts its candidate back to pending, so reconcile offers it again and undo
     * of its upload is no longer blocked.
     */
    public function delete(User $user, int $id): void
    {
        $user->assertWritable();

        DB::transaction(function () use ($user, $id) {
            $this->lockStock($user);
            $trade = Trade::ownedBy($user)->findOrFail($id);

            if ($trade->craft_id !== null) {
                throw new InvalidArgumentException('This belongs to a craft. Delete the whole craft.');
            }
            // Only a buy brings in stock a later craft may have used.
            $this->keepLaterCrafts($user, $trade->game, $trade->side === Trade::SIDE_BUY ? [(int) $trade->item_id] : [], function () use ($user, $trade): void {
                $this->vendorOf($user, $trade)?->delete();
                $trade->delete();
            });

            if ($trade->side === Trade::SIDE_BUY && $trade->tsm_ref !== null) {
                // Resolved here: ReconcileService depends on this service.
                app(ReconcileService::class)->reopen($user, $trade->game, $trade->tsm_ref);
            }
        });

        ScoreboardService::markStale($user);
    }

    /** The vendor sale booked with a reconciled buy (same tsm_ref), if any. */
    private function vendorOf(User $user, Trade $trade): ?Trade
    {
        return $trade->side === Trade::SIDE_BUY && $trade->tsm_ref !== null
            ? Trade::ownedBy($user)->inGame($trade->game)->where('side', Trade::SIDE_VENDOR)->where('tsm_ref', $trade->tsm_ref)->first()
            : null;
    }

    /**
     * Adds every "You won an auction" line in the pasted text, all or nothing. Names must match
     * one known item unless the line carries an item link. Pasted lines have no time: $ts is used.
     *
     * @return int trades added
     *
     * @throws InvalidArgumentException
     */
    public function addPasted(User $user, string $text, int $ts, string $game): int
    {
        $user->assertWritable();

        if (strlen($text) > 256 * 1024) {
            throw new InvalidArgumentException('That paste is too large.');
        }

        $lines = $this->paste->parse($text);

        if ($lines === []) {
            throw new InvalidArgumentException('No "You won an auction for ..." lines found.');
        }

        // A throw rolls back the lines already added.
        // Every distinct name in one lookup; a line without exactly one match is reported in order.
        $named = array_values(array_filter($lines, fn (array $l): bool => ($l['id'] ?? null) === null));
        $candidates = $named === [] ? [] : ItemName::candidates($user, $game, array_column($named, 'name'));

        DB::transaction(function () use ($user, $lines, $ts, $game, $candidates) {
            foreach ($lines as $l) {
                try {
                    $id = $l['id'] ?? $this->pastedId($user, $game, $l['name'], $candidates);
                    $this->add($user, $id, $l['qty'], $l['cost'], $ts, null, $game, Trade::SOURCE_PASTE);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException("line {$l['line']}: ".$e->getMessage());
                }
            }
        });

        return count($lines);
    }

    /**
     * A pasted name's id from ItemName::candidates(); ItemName::resolve() reads an id typed as
     * the name and words the error when a name is not exactly one item.
     *
     * @param  array<string, list<int>>  $candidates
     *
     * @throws InvalidArgumentException
     */
    private function pastedId(User $user, string $game, string $name, array $candidates): int
    {
        $ids = $candidates[mb_strtolower(trim($name))] ?? [];

        return count($ids) === 1 && ItemName::bareId(trim($name)) === null ? $ids[0] : $this->resolveItem($name, $user, $game);
    }

    /** @throws InvalidArgumentException */
    private function create(User $user, string $side, int $itemId, int $qty, int $cost, int $ts, ?string $note, string $source, ?string $tsmRef, string $game, ?int $craftId = null, string $house = AuctionHouse::UNKNOWN): Trade
    {
        return Trade::create($this->attributes($itemId, $qty, $cost, $ts, $note) + [
            'craft_id' => $craftId,
            'tsm_ref' => $tsmRef,
            'user_id' => $user->id,
            'game' => $game,
            'side' => $side,
            'source' => $source,
            'house' => $house,
        ]);
    }

    /**
     * A house as stored: always UNKNOWN in a game without houses.
     *
     * @throws InvalidArgumentException
     */
    private static function house(string $house, string $game): string
    {
        if (! AuctionHouse::storable($house)) {
            throw new InvalidArgumentException('Pick Alliance, Horde or Neutral, or leave the auction house unknown.');
        }

        return Game::market($game)->hasHouses() ? $house : AuctionHouse::UNKNOWN;
    }

    /**
     * The columns hand entry sets, checked.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function attributes(int $itemId, int $qty, int $cost, int $ts, ?string $note): array
    {
        if (($problem = self::tradeProblem($itemId, $qty, $cost, $ts)) !== null) {
            throw new InvalidArgumentException($problem);
        }

        return ['item_id' => $itemId, 'traded_at' => Utc::sql($ts), 'qty' => $qty, 'cost_copper' => $cost, 'note' => Bounds::note($note)];
    }
}
