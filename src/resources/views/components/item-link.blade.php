{{-- An item's name (or "Item #id" while it has none), linked to its page. --}}
@props(['id', 'name' => null])

<a href="{{ route('items.show', $id) }}" {{ $attributes->class(['font-medium text-ink hover:text-accent-text']) }}>{{ \App\Support\ItemName::display($name, (int) $id) }}</a>
