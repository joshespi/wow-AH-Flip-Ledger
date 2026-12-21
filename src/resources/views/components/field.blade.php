{{--
    A labelled text box (.field): the label, then the input with every other attribute
    (wire:model, type, inputmode, placeholder, maxlength...). `class` goes on the wrapper. The
    slot, if any, comes under the input (a hint); `error` (an array of messages, e.g.
    `$errors->get('email')`) comes last.
--}}
@props(['id', 'label', 'type' => 'text', 'error' => null])

<div {{ $attributes->only('class') }}>
    <x-input-label :for="$id" :value="$label" />
    <input id="{{ $id }}" type="{{ $type }}" {{ $attributes->except('class') }} class="mt-1 block w-full field text-sm">
    {{ $slot }}
    <x-input-error :messages="$error" class="mt-2" />
</div>
