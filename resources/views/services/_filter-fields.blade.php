@php
    $filter = $filterState->filter;
    $citySelected = $filterState->selectedCity ?? $filterState->allCitiesValue;
@endphp

@if ($filter->sort !== \App\Domain\Shops\Data\OfferSort::Relevance)
    <input type="hidden" name="sortuj" value="{{ $filter->sort->value }}">
@endif

<div class="listing-filter-group">
    <label for="{{ $idPrefix }}-city">Miasto</label>
    <input
        id="{{ $idPrefix }}-city"
        type="text"
        name="miasto"
        list="{{ $idPrefix }}-cities-list"
        value="{{ $filterState->selectedCity ?? '' }}"
        placeholder="Cała Polska"
        autocomplete="address-level2"
        class="min-h-11"
    >
    <datalist id="{{ $idPrefix }}-cities-list">
        @foreach ($filterState->cities as $city)
            <option value="{{ $city }}"></option>
        @endforeach
    </datalist>
</div>

<div class="listing-filter-group">
    <label for="{{ $idPrefix }}-radius">Promień (gdy wybrane miasto)</label>
    <select id="{{ $idPrefix }}-radius" name="promien" class="min-h-11">
        <option value="" @selected($filter->radiusKm === null)>Według obszaru dojazdu</option>
        @foreach ($filterState->radiusOptions as $radiusOption)
            <option value="{{ $radiusOption }}" @selected($filter->radiusKm === $radiusOption)>do {{ $radiusOption }}&nbsp;km</option>
        @endforeach
    </select>
</div>

<div class="listing-filter-group">
    <label for="{{ $idPrefix }}-mode">Tryb realizacji</label>
    <select id="{{ $idPrefix }}-mode" name="tryb" class="min-h-11">
        <option value="" @selected($filter->mode === null)>Wszystkie tryby</option>
        @foreach ($modes as $modeOption)
            <option value="{{ $modeOption->value }}" @selected($filter->mode === $modeOption)>{{ $modeOption->label() }}</option>
        @endforeach
    </select>
</div>

<fieldset class="listing-filter-group">
    <legend class="listing-filter-legend">Cena od (zł)</legend>
    <div class="listing-price-grid">
        <div>
            <label for="{{ $idPrefix }}-price-min">Cena od</label>
            <input
                id="{{ $idPrefix }}-price-min"
                type="text"
                inputmode="decimal"
                name="cena_od"
                value="{{ $filterState->minPriceInput }}"
                placeholder="0"
                autocomplete="off"
                class="tabular-nums"
            >
        </div>
        <div>
            <label for="{{ $idPrefix }}-price-max">Cena do</label>
            <input
                id="{{ $idPrefix }}-price-max"
                type="text"
                inputmode="decimal"
                name="cena_do"
                value="{{ $filterState->maxPriceInput }}"
                placeholder="np. 500"
                autocomplete="off"
                class="tabular-nums"
            >
        </div>
    </div>
</fieldset>
