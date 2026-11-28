{{-- Green confirmation box. The slot is the message; extra content goes after it. --}}
<div {{ $attributes->class(['p-4 rounded-md bg-success-surface border border-success-border text-sm font-medium text-success']) }} role="status">
    {{ $slot }}
</div>
