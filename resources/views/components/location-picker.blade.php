@props([
    'location' => null,
    'cities' => [],
    'radiusOptions' => [10, 25, 50],
    'canSaveAsUserCity' => false,
    'dialogId' => 'location-picker-dialog',
    'returnTo' => null,
])

@php
    $resolvedReturnTo = $returnTo ?? request()->getRequestUri();
    $chipText = $location !== null ? $location->chipLabel() : 'Wybierz okolicę';
    $defaultRadius = $location?->radiusKm ?? ($radiusOptions[1] ?? $radiusOptions[0] ?? 25);
    $pickerError = $errors->getBag('locationPicker')->first('city');
@endphp

<div class="location-picker-bar">
    <button
        type="button"
        class="location-chip"
        data-location-picker-open="{{ $dialogId }}"
        aria-haspopup="dialog"
        aria-controls="{{ $dialogId }}"
    >
        <x-heroicon-o-map-pin class="icon text-aqua-700" aria-hidden="true" />
        <span class="tabular-nums">{{ $chipText }}</span>
    </button>

    @if ($canSaveAsUserCity && $location !== null && $location->city !== null)
        <form method="POST" action="{{ route('account.city') }}" class="inline-flex">
            @csrf
            <input type="hidden" name="city" value="{{ $location->city }}">
            <x-button type="submit" variant="secondary" class="min-h-11">
                Zapisz jako moje miasto
            </x-button>
        </form>
    @endif
</div>

@if ($pickerError !== '')
    <x-alert type="info" class="mt-3">{{ $pickerError }}</x-alert>
@endif

<dialog
    id="{{ $dialogId }}"
    class="location-modal"
    aria-labelledby="{{ $dialogId }}-title"
    data-location-dialog
>
    <div class="location-modal-surface">
        <div class="location-modal-header">
            <h2 id="{{ $dialogId }}-title" class="!mb-0 text-xl font-semibold">Wybierz okolicę</h2>
            <button
                type="button"
                class="button button-ghost location-modal-close"
                data-location-dialog-close
                aria-label="Zamknij wybór okolicy"
            >
                <x-heroicon-o-x-mark class="icon" aria-hidden="true" />
            </button>
        </div>

        <div class="location-modal-body">
            <form
                method="POST"
                action="{{ route('home.location') }}"
                class="space-y-4"
                data-location-form
            >
                @csrf
                <input type="hidden" name="return_to" value="{{ $resolvedReturnTo }}">

                <div class="field !mb-0">
                    <label for="{{ $dialogId }}-city">Miasto</label>
                    <input
                        id="{{ $dialogId }}-city"
                        type="text"
                        name="city"
                        list="{{ $dialogId }}-cities"
                        value="{{ old('city', $location?->city ?? '') }}"
                        placeholder="Wpisz lub wybierz miasto"
                        autocomplete="address-level2"
                        class="min-h-11"
                    >
                    <datalist id="{{ $dialogId }}-cities">
                        @foreach ($cities as $cityOption)
                            <option value="{{ $cityOption }}"></option>
                        @endforeach
                    </datalist>
                </div>

                <div class="field !mb-0">
                    <label for="{{ $dialogId }}-radius">Promień wyszukiwania</label>
                    <select id="{{ $dialogId }}-radius" name="radius" class="min-h-11 tabular-nums" data-location-radius>
                        @foreach ($radiusOptions as $radiusOption)
                            <option value="{{ $radiusOption }}" @selected($defaultRadius === $radiusOption)>{{ $radiusOption }}&nbsp;km</option>
                        @endforeach
                    </select>
                </div>

                <p class="location-modal-error" role="alert" aria-live="polite" data-location-error @if ($pickerError === '') hidden @endif>{{ $pickerError }}</p>

                <x-button type="submit" variant="primary" class="w-full">Zastosuj okolicę</x-button>
            </form>

            <div class="location-modal-secondary">
                <x-button
                    type="button"
                    variant="secondary"
                    class="w-full"
                    data-location-geolocate
                    data-endpoint="{{ route('home.location') }}"
                    data-csrf="{{ csrf_token() }}"
                    data-return-to="{{ $resolvedReturnTo }}"
                >
                    <x-heroicon-o-map-pin class="icon" aria-hidden="true" />
                    Użyj mojej lokalizacji
                </x-button>

                <form method="POST" action="{{ route('home.location') }}" class="w-full">
                    @csrf
                    <input type="hidden" name="clear" value="1">
                    <input type="hidden" name="return_to" value="{{ $resolvedReturnTo }}">
                    <x-button type="submit" variant="secondary" class="w-full">Cała Polska</x-button>
                </form>
            </div>
        </div>
    </div>
</dialog>
