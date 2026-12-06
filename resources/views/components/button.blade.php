@props(['variant' => 'primary', 'size' => 'md', 'href' => null, 'loading' => false])
@php
    $classes = [
        'button',
        'button-secondary' => $variant === 'secondary',
        'button-danger' => $variant === 'danger',
        'button-ghost' => $variant === 'ghost',
        'button-light' => $variant === 'light',
        'button-outline-light' => $variant === 'outline-light',
        'button-lg' => $size === 'lg',
        'button-loading' => (bool) $loading,
    ];
    $extra = $loading
        ? ($href ? ['aria-busy' => 'true', 'aria-disabled' => 'true'] : ['aria-busy' => 'true', 'disabled' => true])
        : [];
@endphp
@if ($href)
<a href="{{ $href }}" {{ $attributes->merge($extra)->class($classes) }}>@if ($loading)<span class="button-spinner" aria-hidden="true"></span>@endif{{ $slot }}</a>
@else
<button {{ $attributes->merge($extra)->class($classes) }}>@if ($loading)<span class="button-spinner" aria-hidden="true"></span>@endif{{ $slot }}</button>
@endif
