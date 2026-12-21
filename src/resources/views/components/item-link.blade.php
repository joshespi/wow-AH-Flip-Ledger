{{-- An item's name (or "Item #id" while it has none), linked to its page. --}}
@props(['id', 'name' => null, 'game' => null])

<a href="{{ route('items.show', array_filter(['item' => $id, 'game' => $game])) }}" {{ $attributes->class(['font-medium text-ink hover:text-accent-text']) }}>{{ \App\Support\ItemName::display($name, (int) $id) }}</a>
