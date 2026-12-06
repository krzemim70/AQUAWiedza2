@props(['name', 'label', 'as' => 'input', 'type' => 'text', 'hint' => null])
@php
    $id = 'f-'.str_replace('.', '-', $name);
    $hasError = isset($errors) && $errors->has($name);
    $describedBy = trim(implode(' ', array_filter([
        $hint ? $id.'-hint' : null,
        $hasError ? $id.'-error' : null,
        $attributes->get('aria-describedby'),
    ])));
    $inputAttributes = $attributes->except('aria-describedby');
@endphp
<div class="field">
    <label for="{{ $id }}">{{ $label }}</label>
    @if ($as === 'select')
        <select id="{{ $id }}" wire:model="{{ $name }}" @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif {{ $inputAttributes }}>{{ $slot }}</select>
    @elseif ($as === 'textarea')
        <textarea id="{{ $id }}" wire:model="{{ $name }}" @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif {{ $inputAttributes }}></textarea>
    @else
        <input id="{{ $id }}" type="{{ $type }}" wire:model="{{ $name }}" @if ($hasError) aria-invalid="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif {{ $inputAttributes }}>
    @endif
    @if ($hint)
        <small id="{{ $id }}-hint">{{ $hint }}</small>
    @endif
    @error($name)
        <p id="{{ $id }}-error" role="alert">{{ $message }}</p>
    @enderror
</div>
