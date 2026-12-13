<?php

namespace App\Livewire;

use App\Livewire\Concerns\PicksItems;
use App\Livewire\Concerns\ReportsErrors;
use App\Models\Recipe;
use App\Models\Trade;
use App\Models\User;
use App\Services\CraftSnapshot;
use App\Services\PositionsService;
use App\Services\TradesService;
use App\Services\VendorPrices;
use App\Support\Bounds;
use App\Support\ItemName;
use App\Support\Money;
use App\Support\Sql;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Trades extends Component
{
    use PicksItems;
    use ReportsErrors { attempt as private attemptAction; }
    use WithPagination;

    private const PER_PAGE = 25;

    // Add / edit form. `editing` is a trade id while editing a row, null while adding.
    public ?int $editing = null;

    public string $item = '';

    public string $qty = '';

    public string $cost = '';

    public string $time = '';

    public string $note = '';

    public string $pasted = '';

    // Record-a-craft form: what is made, and each ingredient (a vendor one has a unit price in gold).
    public string $product = '';

    public string $made = '';

    public string $craftTime = '';

    public ?int $editingCraft = null;

    public string $craftEditTime = '';

    public ?int $repeatingCraft = null;

    public string $repeatQty = '';

    public string $repeatTime = '';

    public string $craftNote = '';

    /** '' picks the one recipe for the product, if any; 'none', or a recipe id. */
    public string $craftRecipe = '';

    /** @var list<array{item: string, qty: string, vendor: bool, price: string}> */
    public array $ingredients = [];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(): void
    {
        $user = auth()->user();
        $this->time = $user->inputTime();
        $this->craftTime = $user->inputTime(seconds: true);
        $this->ingredients = [self::blankIngredient()];

        $recipeParam = request()->query('recipe');
        $recipeId = is_string($recipeParam) ? Bounds::wholeNumber($recipeParam) : null;
        if ($recipeId === null) {
            return;
        }

        $recipe = Recipe::ownedBy($user)->inGame($user->activeGame())->find($recipeId);
        if ($recipe !== null) {
            $this->product = 'i:'.$recipe->item_id;
            $this->craftRecipe = (string) $recipe->id;
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    /** Per-unit price of the lot being typed, or null until qty and cost both read. */
    #[Computed]
    public function unitCopper(): ?int
    {
        $qty = Bounds::wholeNumber($this->qty);
        $cost = Money::tryParseGold($this->cost);

        return $qty > 0 && $cost !== null ? intdiv($cost * 2 + $qty, $qty * 2) : null;
    }

    public function save(TradesService $trades): void
    {
        $user = auth()->user();

        $saved = $this->attempt('form', function () use ($trades, $user) {
            $itemId = $trades->resolveItem($this->item, $user);
            $qty = Bounds::quantityInput($this->qty);
            $cost = Money::parseGold($this->cost);
            $ts = $user->parseInputTime($this->time);

            if ($this->editing === null) {
                $trades->add($user, $itemId, $qty, $cost, $ts, $this->note, game: $user->activeGame());
                $this->message = __('Buy added.');
            } else {
                $trades->update($user, $this->editing, $itemId, $qty, $cost, $ts, $this->note);
                $this->message = __('Buy updated.');
            }
        });

        if ($saved) {
            $this->resetForm();
        }
    }

    public function edit(int $id): void
    {
        $t = Trade::ownedBy(auth()->id())->where('side', Trade::SIDE_BUY)->whereNull('craft_id')->findOrFail($id);

        $this->resetErrorBag();
        $this->message = null;
        $this->editing = $t->id;
        $this->item = 'i:'.$t->item_id;
        $this->qty = (string) $t->qty;
        $this->cost = Money::fmt($t->cost_copper);
        $this->time = auth()->user()->inputTime($t->traded_at);
        $this->note = (string) $t->note;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function delete(int $id, TradesService $trades): void
    {
        if (! $this->attempt('form', fn () => $trades->delete(auth()->user(), $id))) {
            return;
        }

        if ($this->editing === $id) {
            $this->resetForm();
        }

        $this->message = __('Deleted.');
    }

    public function addCraftRow(): void
    {
        $this->attempt('craft', function () {
            if (count($this->ingredients) >= TradesService::MAX_INGREDIENTS) {
                throw new InvalidArgumentException('A craft can have at most '.TradesService::MAX_INGREDIENTS.' ingredients.');
            }

            $this->ingredients[] = self::blankIngredient();
        });
    }

    /**
     * Stock at the craft time for the ingredient boxes and estimate; null while the time does not
     * read. Kept 5 minutes, dropped when the time changes or this page writes (only a hint:
     * saveCraft checks the real stock).
     */
    #[Computed(persist: true, seconds: 300)]
    public function craftSnapshot(): ?CraftSnapshot
    {
        $user = auth()->user();
        $ts = $this->craftTimestamp($user);

        return $ts === null ? null : app(PositionsService::class)->craftSnapshot($user, $ts, $user->activeGame());
    }

    /** @return array<int, array{inv: int, cost: int}> */
    private function craftHoldings(): array
    {
        return $this->craftSnapshot === null ? [] : $this->craftSnapshot->holdings;
    }

    private function craftTimestamp(User $user): ?int
    {
        try {
            $ts = $user->parseInputTime($this->craftTime);
        } catch (InvalidArgumentException) {
            return null;
        }

        return Bounds::plausibleTime($ts) ? $ts : null;
    }

    /**
     * What the ledger would book for the batch, with partial totals while the form is filled in.
     *
     * @return array{rows: array<int, array{each: ?int, total: ?int}>, total: ?int, missing: int, per: ?int, problem: ?string}
     */
    #[Computed]
    public function craftEstimate(): array
    {
        $user = auth()->user();
        $trades = app(TradesService::class);
        $ingredients = array_map(fn (array $i): array => $this->readIngredient($i, $user, $trades, strict: false), $this->ingredients);
        $vendors = array_map(static fn (array $i): bool => (bool) ($i['vendor'] ?? false), $this->ingredients);
        $snapshot = $this->craftSnapshot;
        $made = Bounds::wholeNumber($this->made);
        $product = self::readField(fn () => $trades->resolveItem($this->product, $user), strict: false);
        $problems = $trades->craftProblems($product, $made, $ingredients, $snapshot?->ts, $vendors);

        return app(PositionsService::class)->estimateCraft($user, $snapshot, $ingredients, $vendors, $problems, $made);
    }

    /**
     * One ingredient row as saveCraft reads it, so the estimate and the save agree. Strict throws
     * the first field that does not read; otherwise that field is null.
     *
     * @return array{item: ?int, qty: ?int, vendor: ?int}
     */
    private function readIngredient(array $i, User $user, TradesService $trades, bool $strict): array
    {
        $i += self::blankIngredient();
        $read = static fn (callable $parse): ?int => self::readField($parse, $strict);

        return [
            'item' => $read(fn () => $trades->resolveItem((string) $i['item'], $user)),
            'qty' => $read(fn () => Bounds::quantityInput((string) $i['qty'])),
            'vendor' => $i['vendor'] ? $read(fn () => Money::parseGold((string) $i['price'])) : null,
        ];
    }

    /** One parsed field: strict throws when it does not read, otherwise null. */
    private static function readField(callable $parse, bool $strict): ?int
    {
        try {
            return $parse();
        } catch (InvalidArgumentException $e) {
            return $strict ? throw $e : null;
        }
    }

    /** The latest unit price paid per vendor ingredient in this user's recorded crafts. */
    #[Computed]
    public function craftVendorPrices(): array
    {
        $user = auth()->user();
        $buys = DB::table('trades')->ownedBy($user)->inGame($user->activeGame())
            ->where('side', Trade::SIDE_BUY)->where('source', Trade::SOURCE_CRAFT)
            ->select('item_id', 'qty', 'cost_copper', 'traded_at', 'id')
            ->selectRaw('row_number() over (partition by item_id order by traded_at desc, id desc) as price_rank');

        return DB::query()->fromSub($buys, 'vendor_buys')->where('price_rank', 1)
            ->orderByDesc('traded_at')->orderByDesc('id')->get()
            ->mapWithKeys(fn ($buy) => [(int) $buy->item_id => Money::unit((int) $buy->cost_copper, (int) $buy->qty)])
            ->all();
    }

    /**
     * pickerFor() with stock at the craft time (a held ingredient) or the last price paid (a
     * vendor one) offered first, and that number for an entered id.
     */
    public function craftItemPicker(string $value, ?bool $vendor = null): array
    {
        $stock = $vendor === false ? array_map(fn (array $h): int => $h['inv'], $this->craftHoldings()) : [];
        $prices = $vendor === true ? $this->craftVendorPrices : [];
        $picker = $this->pickerFor($value, $stock + $prices);
        $id = $picker['id'];

        if ($picker['selected'] !== null) {
            $listed = $vendor === true && ! isset($prices[$id]) ? $this->listedVendorPrice($id) : null;
            $picker['selected'] += ['stock' => $stock[$id] ?? 0, 'price' => $prices[$id] ?? $listed, 'listed' => $listed !== null];
        }

        return $picker + compact('stock', 'prices');
    }

    /** What Blizzard lists a vendor charging for the item, when none of the user's crafts used it. */
    private function listedVendorPrice(int $id): ?int
    {
        return app(VendorPrices::class)->buy($id, (string) auth()->user()->region);
    }

    public function pickCraftItem(int $id, ?int $row = null): void
    {
        if (! Bounds::validItemId($id)) {
            return;
        }

        if ($row === null) {
            $product = 'i:'.$id;
            $this->clearRecipeForProductChange($product);
            $this->product = $product;

            return;
        }

        if (! isset($this->ingredients[$row])) {
            return;
        }

        $ingredient = &$this->ingredients[$row];
        $ingredient['item'] = 'i:'.$id;
        $price = $ingredient['vendor'] ? ($this->craftVendorPrices[$id] ?? $this->listedVendorPrice($id)) : null;
        $ingredient['price'] = $price === null ? '' : Money::fmt($price);
    }

    protected function pickerBoxes(): array
    {
        $boxes = ['item' => $this->item, 'product' => $this->product];

        foreach ($this->ingredients as $n => $ingredient) {
            $boxes["ingredients.{$n}.item"] = $ingredient['item'] ?? '';
        }

        return $boxes;
    }

    public function updatedCraftTime(): void
    {
        unset($this->craftSnapshot);
    }

    /** ReportsErrors::attempt(), then drops the kept stock: the action may have changed it. */
    protected function attempt(string $errorKey, callable $action): bool
    {
        try {
            return $this->attemptAction($errorKey, $action);
        } finally {
            unset($this->craftSnapshot);
        }
    }

    public function updatingIngredients(mixed $value, ?string $key): void
    {
        // A price entered or picked for one item must not follow a different item.
        if ($key !== null && preg_match('/^(\d+)\.item$/D', $key, $parts) && is_array($this->ingredients[$parts[1]] ?? null)) {
            $this->ingredients[$parts[1]]['price'] = '';
        }
    }

    /** Rows come from the client: keep whole rows only, up to the craft limit. */
    public function updatedIngredients(): void
    {
        $rows = array_values(array_filter($this->ingredients, 'is_array'));
        $this->ingredients = array_map(fn (array $i): array => $i + self::blankIngredient(), array_slice($rows, 0, TradesService::MAX_INGREDIENTS)) ?: [self::blankIngredient()];
    }

    public function updatingProduct(string $value): void
    {
        $this->clearRecipeForProductChange($value);
    }

    private function clearRecipeForProductChange(string $value): void
    {
        $current = trim($this->product);
        $next = trim($value);

        if (Bounds::wholeNumber($this->craftRecipe) !== null
            && (ItemName::bareId($current) ?? $current) !== (ItemName::bareId($next) ?? $next)) {
            $this->craftRecipe = '';
        }
    }

    public function removeCraftRow(int $i): void
    {
        $this->attempt('craft', function () use ($i) {
            unset($this->ingredients[$i]);
            $this->ingredients = array_values($this->ingredients ?: [self::blankIngredient()]);
        });
    }

    public function saveCraft(TradesService $trades): void
    {
        $user = auth()->user();

        $saved = $this->attempt('craft', function () use ($trades, $user) {
            $rows = [];

            foreach ($this->ingredients as $n => $i) {
                try {
                    $rows[] = $this->readIngredient((array) $i, $user, $trades, strict: true);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException('Ingredient '.($n + 1).': '.$e->getMessage());
                }
            }

            $productId = $trades->resolveItem($this->product, $user);
            $recipeId = match ($this->craftRecipe) {
                'none' => null,
                '' => $this->onlyRecipeFor($user, $productId),
                default => Bounds::wholeNumber($this->craftRecipe) ?? throw new InvalidArgumentException('Pick one of your recipes.'),
            };

            $trades->addCraft($user, $productId, Bounds::quantityInput($this->made), $rows,
                $user->parseInputTime($this->craftTime), $this->craftNote, $user->activeGame(), $recipeId);
            $this->message = __('Craft recorded.');
        });

        if ($saved) {
            $this->reset('product', 'made', 'craftNote', 'craftRecipe');
            $this->ingredients = [self::blankIngredient()];
            $this->craftTime = $user->inputTime(seconds: true);
        }
    }

    public function startRepeatCraft(int $craftId): void
    {
        $user = auth()->user();
        $qty = Trade::ownedBy($user)->inGame($user->activeGame())->where('side', Trade::SIDE_CRAFTIN)->whereKey($craftId)->valueOrFail('qty');
        $this->resetErrorBag('repeat');
        $this->repeatingCraft = $craftId;
        $this->repeatQty = (string) $qty;
        $this->repeatTime = $user->inputTime(seconds: true);
    }

    public function cancelRepeatCraft(): void
    {
        $this->reset('repeatingCraft', 'repeatQty', 'repeatTime');
        $this->resetErrorBag('repeat');
    }

    public function saveRepeatCraft(TradesService $trades): void
    {
        $user = auth()->user();
        $this->resetErrorBag('repeat');
        if ($this->repeatingCraft !== null && $this->attempt('repeat', fn () => $trades->repeatCraft(
            $user, $this->repeatingCraft, Bounds::quantityInput($this->repeatQty), $user->parseInputTime($this->repeatTime)
        ))) {
            $this->message = __('Craft recorded.');
            $this->cancelRepeatCraft();
            $this->resetPage();
        }
    }

    public function editCraftTime(int $craftId): void
    {
        $user = auth()->user();
        $t = Trade::ownedBy($user)->where('craft_id', $craftId)->firstOrFail();

        $this->editingCraft = $craftId;
        $this->craftEditTime = $user->inputTime($t->traded_at, seconds: true);
    }

    public function cancelCraftTime(): void
    {
        $this->reset('editingCraft', 'craftEditTime');
    }

    public function saveCraftTime(TradesService $trades): void
    {
        $user = auth()->user();

        if ($this->editingCraft !== null && $this->attempt('form', fn () => $trades->updateCraftTime($user, $this->editingCraft, $user->parseInputTime($this->craftEditTime)))) {
            $this->message = __('Craft time updated.');
            $this->reset('editingCraft', 'craftEditTime');
        }
    }

    public function deleteCraft(int $craftId, TradesService $trades): void
    {
        if ($this->attempt('form', fn () => $trades->deleteCraft(auth()->user(), $craftId))) {
            $this->message = __('Craft deleted.');
        }
    }

    /** The user's recipe for the product when there is exactly one in this game, else null. */
    private function onlyRecipeFor(User $user, int $productId): ?int
    {
        $ids = Recipe::ownedBy($user)->inGame($user->activeGame())->where('item_id', $productId)->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids[0] : null;
    }

    private static function blankIngredient(): array
    {
        return ['item' => '', 'qty' => '', 'vendor' => false, 'price' => ''];
    }

    public function addPasted(TradesService $trades): void
    {
        $added = 0;

        if (! $this->attempt('pasted', function () use ($trades, &$added) {
            $added = $trades->addPasted(auth()->user(), $this->pasted, time(), auth()->user()->activeGame());
        })) {
            return;
        }

        $this->pasted = '';
        $this->message = trans_choice(':n buy added from your paste.|:n buys added from your paste.', $added, ['n' => $added]);
    }

    public function render(): View
    {
        $user = auth()->user();
        $q = trim($this->search);
        // Only a bare id ("242639", "i:242639") searches by id, so "Tier 3" doesn't match item 3.
        $id = ItemName::bareId($q);

        $game = $user->activeGame();

        $rows = ItemName::joinUser(
            DB::table('trades')
                ->leftJoin('items', 'items.id', '=', 'trades.item_id')
                ->ownedBy($user, 'trades.user_id')->inGame($game, 'trades.game')
                ->select('trades.id', 'trades.item_id', 'trades.traded_at', 'trades.qty', 'trades.cost_copper', 'trades.note', 'trades.source', 'trades.side', 'trades.craft_id'),
            $user, $game, 'trades.item_id')
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereRaw(Sql::likeSql(ItemName::nameSql($game)), [Sql::like($q)])
                ->when($id !== null && Bounds::validItemId($id), fn ($w) => $w->orWhere('trades.item_id', $id))))
            ->orderByDesc('trades.traded_at')->orderByDesc('trades.id')
            // A reconciled buy with a vendor sale (same tsm_ref), so the delete warning can say so.
            ->selectSub(DB::table('trades as v')->whereColumn('v.user_id', 'trades.user_id')->whereColumn('v.game', 'trades.game')
                ->whereColumn('v.tsm_ref', 'trades.tsm_ref')->where('v.side', Trade::SIDE_VENDOR)->selectRaw('count(*)'), 'vendored')
            ->paginate(self::PER_PAGE);

        $recipes = Recipe::ownedBy($user)->inGame($game)->orderBy('name')->get(['id', 'name']);

        $this->primeCraftPickerNames();

        return view('livewire.trades', ['rows' => $rows, 'user' => $user, 'recipes' => $recipes]);
    }

    /** One name lookup for every item box on the page: entered ids and what the craft boxes offer. */
    private function primeCraftPickerNames(): void
    {
        $ids = array_map(fn ($v) => ItemName::bareId(trim((string) $v)), array_values($this->pickerBoxes()));
        $vendor = array_filter(array_column($this->ingredients, 'vendor'));

        $this->primePickerNames([
            ...$ids,
            ...array_keys($this->craftHoldings()),
            ...($vendor === [] ? [] : array_keys($this->craftVendorPrices)),
        ]);
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->reset('editing', 'item', 'qty', 'cost', 'note');
        $this->time = auth()->user()->inputTime();
    }
}
