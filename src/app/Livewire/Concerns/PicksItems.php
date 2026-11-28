<?php

namespace App\Livewire\Concerns;

use App\Support\Bounds;
use App\Support\ItemName;

/**
 * Data for `<x-item-picker>`: what the box suggests and the name of an entered id, by the
 * active game's shown names (ItemName::search(), ItemName::resolve() on save).
 */
trait PicksItems
{
    private const PICKER_LIMIT = 8;

    /** @var array<int, ?string> item id => name (null: none), for this request */
    private array $pickerNames = [];

    /** A plain item box: suggestions by name, or the name of the entered id. Public so views can call it. */
    public function itemPicker(string $value): array
    {
        return $this->pickerFor($value);
    }

    /** A choice in the plain box (`$item`). */
    public function pick(int $id): void
    {
        $this->item = 'i:'.$id;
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

            $remaining = self::PICKER_LIMIT - count($choices);

            if ($remaining > 0 && mb_strlen($query) >= 2) {
                $user = auth()->user();
                $choices += ItemName::search($user, $user->activeGame(), $query, $remaining, array_keys($choices));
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
