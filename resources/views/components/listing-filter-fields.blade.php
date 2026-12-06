@props([
    'filterState',
    'areas',
    'idPrefix' => 'filter',
    'allCitiesValue' => '',
    'showAreaFilter' => true,
])

@php
    $filter = $filterState->filter;
    $citySelected = $filterState->selectedCity ?? $allCitiesValue;
@endphp

@if ($filterState->query !== '')
    <input type="hidden" name="q" value="{{ $filterState->query }}">
@endif

@if ($filter->sort !== \App\Domain\Shops\Data\OfferSort::Relevance)
    <input type="hidden" name="sortuj" value="{{ $filter->sort->value }}">
@endif

<div class="listing-filter-group">
    <label for="{{ $idPrefix }}-city">Miasto</label>
    <select id="{{ $idPrefix }}-city" name="miasto" class="min-h-11">
        <option value="{{ $allCitiesValue }}" @selected($filterState->selectedCity === null)>Cała Polska</option>
        @foreach ($filterState->cities as $city)
            <option value="{{ $city }}" @selected($citySelected === $city)>{{ $city }}</option>
        @endforeach
    </select>
</div>

@if ($showAreaFilter)
    <div class="listing-filter-group">
        <label for="{{ $idPrefix }}-area">Obszar katalogu</label>
        <select id="{{ $idPrefix }}-area" name="obszar" class="min-h-11">
            <option value="" @selected($filter->area === null)>Wszystkie obszary</option>
            @foreach ($areas as $area)
                <option value="{{ $area->value }}" @selected($filter->area === $area)>{{ $area->label() }}</option>
            @endforeach
        </select>
    </div>
@endif

<fieldset class="listing-filter-group">
    <legend class="listing-filter-legend">Dostępność i odbiór</legend>
    <label class="listing-checkbox" for="{{ $idPrefix }}-in-stock">
        <input
            id="{{ $idPrefix }}-in-stock"
            type="checkbox"
            name="na_stanie"
            value="1"
            @checked($filter->inStockOnly)
        >
        <span>Na stanie</span>
    </label>
    <label class="listing-checkbox" for="{{ $idPrefix }}-delivery">
        <input
            id="{{ $idPrefix }}-delivery"
            type="checkbox"
            name="dowoz"
            value="1"
            @checked($filter->deliveryOnly)
        >
        <span>Z dowozem lokalnym</span>
    </label>
    <label class="listing-checkbox" for="{{ $idPrefix }}-shipping">
        <input
            id="{{ $idPrefix }}-shipping"
            type="checkbox"
            name="wysylka"
            value="1"
            @checked($filter->shippingOnly)
        >
        <span>Wysyłka</span>
    </label>
</fieldset>

<fieldset class="listing-filter-group">
    <legend class="listing-filter-legend">Zakres cen (zł)</legend>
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
                placeholder="np. 150"
                autocomplete="off"
                class="tabular-nums"
            >
        </div>
    </div>
</fieldset>
