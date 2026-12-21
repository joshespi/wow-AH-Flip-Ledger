<?php

namespace App\Livewire;

use App\Livewire\Concerns\LocksGame;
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
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The trades page's "Record a craft" form. The trades list (and its per-craft row actions) is
 * Trades; a recorded craft tells it to refresh ('craft-recorded'), and its writes tell this form
 * its kept stock is stale ('stock-changed').
 */
class Crafts extends Component
{
    use LocksGame;
    use PicksItems;
    use ReportsErrors;

    // What is made, and each ingredient (a vendor one has a unit price in gold).
    public string $product = '';

    public string $made = '';

    public string $craftTime = '';

    public string $craftNote = '';

    /** '' picks the one recipe for the product, if any; 'none', or a recipe id. */
    public string $craftRecipe = '';

    /** @var list<array{item: string, qty: string, vendor: bool, price: string}> */
    public array $ingredients = [];

    public function mount(): void
    {
        $this->lockGame();
        $user = auth()->user();
        $this->craftTime = $user->inputTime(seconds: true);
        $this->ingredients = [self::blankIngredient()];

        $recipeParam = request()->query('recipe');
        $recipeId = is_string($recipeParam) ? Bounds::wholeNumber($recipeParam) : null;
        if ($recipeId === null) {
            return;
        }

        $recipe = Recipe::ownedBy($user)->inGame($this->game)->find($recipeId);
        if ($recipe !== null) {
            $this->product = 'i:'.$recipe->item_id;
            $this->craftRecipe = (string) $recipe->id;
        }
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
     * read. Kept 5 minutes, dropped when the time changes or the page writes (only a hint:
     * saveCraft checks the real stock).
     */
    #[Computed(persist: true, seconds: 300)]
    public function craftSnapshot(): ?CraftSnapshot
    {
        $user = auth()->user();
        $ts = $this->craftTimestamp($user);

        return $ts === null ? null : app(PositionsService::class)->craftSnapshot($user, $ts, $this->game);
    }

    /**
     * Something is typed into the form: until then no replay runs (snapshot, estimate), since the
     * form sits on every trades page load.
     */
    private function inUse(): bool
    {
        if (trim($this->product) !== '' || trim($this->made) !== '') {
            return true;
        }

        foreach ($this->ingredients as $i) {
            if (trim((string) ($i['item'] ?? '')) !== '' || trim((string) ($i['qty'] ?? '')) !== '' || ($i['vendor'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array{inv: int, cost: int}> */
    private function craftHoldings(): array
    {
        return ! $this->inUse() || $this->craftSnapshot === null ? [] : $this->craftSnapshot->holdings;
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
     * Blank until the form is in use.
     *
     * @return array{rows: array<int, array{each: ?int, total: ?int}>, total: ?int, missing: int, per: ?int, problem: ?string}
     */
    #[Computed]
    public function craftEstimate(): array
    {
        if (! $this->inUse()) {
            return ['rows' => array_fill(0, count($this->ingredients), ['each' => null, 'total' => null]), 'total' => null, 'missing' => 0, 'per' => null, 'problem' => null];
        }

        $user = auth()->user();
        $trades = app(TradesService::class);
        $ingredients = array_map(fn (array $i): array => $this->readIngredient($i, $user, $trades, strict: false), $this->ingredients);
        $vendors = array_map(static fn (array $i): bool => (bool) ($i['vendor'] ?? false), $this->ingredients);
        $snapshot = $this->craftSnapshot;
        $made = Bounds::wholeNumber($this->made);
        $product = self::readField(fn () => $trades->resolveItem($this->product, $user, $this->game), strict: false);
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
            'item' => $read(fn () => $trades->resolveItem((string) $i['item'], $user, $this->game)),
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
        $buys = DB::table('trades')->ownedBy(auth()->user())->inGame($this->game)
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
        $ingredient['price'] = Money::fmtOrEmpty($price);
    }

    protected function pickerBoxes(): array
    {
        $boxes = ['product' => $this->product];

        foreach ($this->ingredients as $n => $ingredient) {
            $boxes["ingredients.{$n}.item"] = $ingredient['item'] ?? '';
        }

        return $boxes;
    }

    public function updatedCraftTime(): void
    {
        $this->forgetStock();
    }

    /** Trades wrote (a buy, a delete, a repeated craft): the kept stock may be wrong. */
    #[On('stock-changed')]
    public function stockChanged(): void
    {
        $this->forgetStock();
    }

    /** Every action may have changed the stock: drop the kept one. */
    protected function afterAttempt(bool $ok): void
    {
        $this->forgetStock();
    }

    /** Drops the kept craftSnapshot; the next read builds it again. */
    private function forgetStock(): void
    {
        unset($this->craftSnapshot);
    }

    public function updatingIngredients(mixed $value, ?string $key): void
    {
        // A price entered or picked for one item must not follow a different item.
        if ($key !== null && preg_match('/^(\d+)\.item$/D', $key, $parts) && is_array($this->ingredients[$parts[1]] ?? null)) {
            $this->ingredients[$parts[1]]['price'] = '';
        }
    }

    /** Rows come from the client: keep whole rows only, up to the craft limit, each field of its own type. */
    public function updatedIngredients(): void
    {
        $rows = array_values(array_filter($this->ingredients, 'is_array'));
        $this->ingredients = array_map(self::cleanIngredient(...), array_slice($rows, 0, TradesService::MAX_INGREDIENTS)) ?: [self::blankIngredient()];
    }

    /** @return array{item: string, qty: string, vendor: bool, price: string} */
    private static function cleanIngredient(array $i): array
    {
        $text = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';

        return ['item' => $text($i['item'] ?? ''), 'qty' => $text($i['qty'] ?? ''), 'vendor' => (bool) ($i['vendor'] ?? false), 'price' => $text($i['price'] ?? '')];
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
            $game = $this->writeGame();
            $rows = [];

            foreach ($this->ingredients as $n => $i) {
                try {
                    $rows[] = $this->readIngredient((array) $i, $user, $trades, strict: true);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException('Ingredient '.($n + 1).': '.$e->getMessage());
                }
            }

            $productId = $trades->resolveItem($this->product, $user, $game);
            $recipeId = match ($this->craftRecipe) {
                'none' => null,
                '' => $this->onlyRecipeFor($user, $productId),
                default => Bounds::wholeNumber($this->craftRecipe) ?? throw new InvalidArgumentException('Pick one of your recipes.'),
            };

            $trades->addCraft($user, $productId, Bounds::quantityInput($this->made), $rows,
                $user->parseInputTime($this->craftTime), $this->craftNote, $game, $recipeId);
            $this->message = __('Craft recorded.');
        });

        if ($saved) {
            $this->reset('product', 'made', 'craftNote', 'craftRecipe');
            $this->ingredients = [self::blankIngredient()];
            $this->craftTime = $user->inputTime(seconds: true);
            $this->dispatch('craft-recorded')->to(Trades::class);
        }
    }

    /** The user's recipe for the product when there is exactly one in this game, else null. */
    private function onlyRecipeFor(User $user, int $productId): ?int
    {
        $ids = Recipe::ownedBy($user)->inGame($this->game)->where('item_id', $productId)->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids[0] : null;
    }

    private static function blankIngredient(): array
    {
        return ['item' => '', 'qty' => '', 'vendor' => false, 'price' => ''];
    }

    public function render(): View
    {
        $user = auth()->user();
        $recipes = Recipe::ownedBy($user)->inGame($this->game)->orderBy('name')->get(['id', 'name']);

        $this->primeCraftPickerNames();

        return view('livewire.crafts', ['user' => $user, 'recipes' => $recipes]);
    }

    /** One name lookup for every item box on the form: entered ids and what the boxes offer. */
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
}
