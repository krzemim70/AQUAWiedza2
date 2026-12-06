@props(['icon' => null])
<div {{ $attributes->class(['empty-state']) }}>
    @if ($icon)
        <x-dynamic-component :component="$icon" class="empty-state-icon" aria-hidden="true" />
    @endif
    {{ $slot }}
</div>
