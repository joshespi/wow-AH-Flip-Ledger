<?php

namespace App\Livewire\Concerns;

use App\Support\Bounds;
use App\Support\ItemName;
use Livewire\Attributes\Locked;

/**
 * Data for `<x-item-picker>`: what the box suggests and the name of an entered id, by the
 * active game's shown names (ItemName::search(), ItemName::resolve() on save).
 *
 * The catalog search runs only for the box the user just typed into (updatedPicksItems), and its
 * result is kept by query while some box still holds that text (pruned on dehydrate), so other
 * round trips (another field, paging) search nothing. Names of entered and offered ids are
 * fetched once per request (primePickerNames()).
 */
trait PicksItems
{
    private const PICKER_LIMIT = 8;

    /** @var array<string, array<int, string>> trimmed query => choices */
    #[Locked]
    public array $pickerSearches = [];

    /** @var array<int, ?string> item id => name (null: none), for this request */
    private array $pickerNames = [];

    /** A plain item box (`$item`): suggestions by name, or the name of the entered id. Public so views can call it. */
    public function itemPicker(string $value): array
    {
        return $this->pickerFor($value);
    }

    /** A choice in the plain box (`$item`). */
    public function pick(int $id): void
    {
        $this->item = 'i:'.$id;
    }

    /** Livewire trait hook: a picker box changed, so search the catalog for it (and only it). */
    public function updatedPicksItems(string $name, mixed $value): void
    {
        if (! is_string($value) || ! array_key_exists($name, $this->pickerBoxes())) {
            return;
        }

        $query = trim($value);

        if (ItemName::bareId($query) === null && mb_strlen($query) >= 2 && ! isset($this->pickerSearches[$query])) {
            $user = auth()->user();
            $this->pickerSearches[$query] = ItemName::search($user, $user->activeGame(), $query, self::PICKER_LIMIT);
        }
    }

    /** Livewire trait hook: keep only searches some box still shows (boxes are also set server-side). */
    public function dehydratePicksItems(): void
    {
        $live = array_map(fn ($v) => trim((string) $v), $this->pickerBoxes());
        $this->pickerSearches = array_intersect_key($this->pickerSearches, array_flip($live));
    }

    /** @return array<string, mixed> the component's item boxes: wire:model name => text */
    protected function pickerBoxes(): array
    {
        return ['item' => $this->item];
    }

    /** Fetches the names of these ids in one query, ahead of the pickers that show them. */
    protected function primePickerNames(array $ids): void
    {
        $this->pickerNames(array_values(array_unique(array_filter($ids, fn ($id) => $id !== null && Bounds::validItemId($id)))));
    }

    /**
     * @param  array<int, int>  $offered  item id => stock or price; matching ones are listed first, with the number
     * @return array{id: ?int, selected: ?array{name: string}, choices: array<int, string>}
     */
    protected function pickerFor(string $value, array $offered = []): array
    {
        $query = trim($value);
        $id = ItemName::bareId($query);
        $choices = [];
        $selected = null;

        if ($id !== null && Bounds::validItemId($id)) {
            $selected = ['name' => ItemName::display($this->pickerNames([$id])[$id], $id)];
        } elseif ($id === null) {
            $needle = mb_strtolower($query);

            foreach ($this->pickerNames(array_keys($offered)) as $candidate => $name) {
                $name = ItemName::display($name, $candidate);

                if (str_contains(mb_strtolower($name), $needle)) {
                    $choices[$candidate] = $name;
                }

                if (count($choices) === self::PICKER_LIMIT) {
                    break;
                }
            }

            // The catalog search made when this text was typed; none for other text.
            if (isset($this->pickerSearches[$query])) {
                $choices = array_slice($choices + $this->pickerSearches[$query], 0, self::PICKER_LIMIT, true);
            }
        }

        return ['id' => $id, 'selected' => $selected, 'choices' => $choices];
    }

    /**
     * Names in the given order, fetched once per request.
     *
     * @param  list<int>  $ids
     * @return array<int, ?string>
     */
    private function pickerNames(array $ids): array
    {
        $missing = array_values(array_diff($ids, array_keys($this->pickerNames)));

        if ($missing !== []) {
            $user = auth()->user();
            $found = ItemName::forUser($user, $user->activeGame(), $missing);

            foreach ($missing as $id) {
                $this->pickerNames[$id] = $found[$id] ?? null;
            }
        }

        $names = [];

        foreach ($ids as $id) {
            $names[$id] = $this->pickerNames[$id];
        }

        return $names;
    }
}
