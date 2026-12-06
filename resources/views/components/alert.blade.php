@props(['type' => 'info'])
@php
    $icon = match ($type) {
        'error' => 'heroicon-o-exclamation-circle',
        'warning' => 'heroicon-o-exclamation-triangle',
        'success' => 'heroicon-o-check-circle',
        default => 'heroicon-o-information-circle',
    };
    $role = $type === 'error' ? 'alert' : 'status';
@endphp
<div {{ $attributes->merge(['role' => $role])->class(['alert', 'alert-'.$type]) }}>
    <x-dynamic-component :component="$icon" class="alert-icon" aria-hidden="true" />
    <div class="alert-body">{{ $slot }}</div>
</div>
