@props([
    'filterState',
    'areas' => [],
    'sorts',
    'adSlot',
    'action',
    'allCitiesValue' => '',
    'sidebarSubmitVariant' => 'primary',
    'drawerId' => 'listing-filters-dialog',
    'summaryText' => null,
    'showSort' => true,
    'showAreaFilter' => true,
    'showLocationPicker' => true,
    'adArea' => null,
])

@php
    $activeCount = $filterState->activeFilterCount();
    $resolvedAdArea = $adArea ?? ($filterState->filter instanceof \App\Domain\Shops\Data\OfferFilter ? $filterState->filter->area?->value : null);
@endphp

<div class="listing-layout mt-8">
    <aside class="listing-sidebar" aria-label="Filtry wyników">
        @isset($sidebarTop)
            {{ $sidebarTop }}
        @endisset
        <div class="card listing-sidebar-card">
            <h2 class="listing-sidebar-heading">Filtry</h2>
            <form method="GET" action="{{ $action }}" class="listing-filter-form">
                @isset($sidebarFilters)
                    {{ $sidebarFilters }}
                @else
                    <x-listing-filter-fields
                        :filter-state="$filterState"
                        :areas="$areas"
                        id-prefix="sidebar"
                        :all-cities-value="$allCitiesValue"
                        :show-area-filter="$showAreaFilter"
                    />
                @endisset
                <div class="listing-filter-actions">
                    <x-button type="submit" :variant="$sidebarSubmitVariant" class="w-full">
                        Pokaż wyniki
                    </x-button>
                    @if ($filterState->hasActiveFilters())
                        <x-button variant="secondary" :href="$filterState->clearUrl" class="w-full">
                            Wyczyść
                        </x-button>
                    @endif
                </div>
            </form>
        </div>
    </aside>

    <div class="listing-main min-w-0">
        <div class="listing-toolbar">
            <div class="listing-toolbar-left">
                <x-button
                    type="button"
                    variant="secondary"
                    class="listing-mobile-trigger"
                    :aria-controls="$drawerId"
                    aria-expanded="false"
                    data-filter-drawer-open="{{ $drawerId }}"
                >
                    <x-heroicon-o-funnel class="icon" aria-hidden="true" />
                    <span class="tabular-nums">Filtry ({{ $activeCount }})</span>
                </x-button>
                @if ($showLocationPicker)
                    <x-location-picker
                        :location="$filterState->location"
                        :cities="$filterState->cities"
                        :radius-options="$filterState->radiusOptions"
                        :can-save-as-user-city="$filterState->canSaveAsUserCity"
                        :dialog-id="$drawerId.'-location'"
                    />
                @endif
                @if ($summaryText !== null)
                    <p class="!mb-0 text-sm text-muted tabular-nums" aria-live="polite">{{ $summaryText }}</p>
                @endif
            </div>

            @if ($showSort)
                <form method="GET" action="{{ $action }}" class="listing-sort-form">
                    @foreach ($filterState->filterHiddenParams as $paramName => $paramValue)
                        <input type="hidden" name="{{ $paramName }}" value="{{ $paramValue }}">
                    @endforeach
                    <label for="listing-sort-select" class="listing-sort-label">Sortuj</label>
                    <select id="listing-sort-select" name="sortuj" class="listing-sort-select" data-auto-submit>
                        @foreach ($sorts as $sortOption)
                            <option value="{{ $sortOption->value }}" @selected($filterState->filter->sort === $sortOption)>
                                {{ $sortOption->label() }}
                            </option>
                        @endforeach
                    </select>
                    <x-button type="submit" variant="secondary" class="listing-sort-submit">Zastosuj</x-button>
                </form>
            @endif
        </div>

        @if ($filterState->hasActiveFilters())
            <div class="listing-active-filters" aria-label="Aktywne filtry">
                <ul class="listing-chip-list">
                    @foreach ($filterState->activeChips as $chip)
                        <li>
                            <a
                                href="{{ $chip['removeUrl'] }}"
                                class="listing-chip"
                                aria-label="Usuń filtr: {{ $chip['label'] }}"
                            >
                                <span>{{ $chip['label'] }}</span>
                                <x-heroicon-o-x-mark class="listing-chip-icon" aria-hidden="true" />
                            </a>
                        </li>
                    @endforeach
                </ul>
                <a href="{{ $filterState->clearUrl }}" class="listing-clear-link">Wyczyść filtry</a>
            </div>
        @endif

        @if (session('status'))
            <x-alert type="success" class="mb-6">{{ session('status') }}</x-alert>
        @endif

        @if ($filterState->unknownCityMessage !== null)
            <x-alert type="info" class="mb-6">{{ $filterState->unknownCityMessage }}</x-alert>
        @endif

        {{ $slot }}
    </div>

    <aside class="listing-ad-rail" data-ad-slot="{{ $adSlot }}" aria-label="Miejsce reklamowe"><x-ad-slot :code="$adSlot" :area="$resolvedAdArea" :city="$filterState->selectedCity" /></aside>
</div>

<dialog id="{{ $drawerId }}" class="filter-drawer" aria-labelledby="{{ $drawerId }}-title" data-filter-drawer>
    <div class="filter-drawer-surface">
        <div class="filter-drawer-header">
            <h2 id="{{ $drawerId }}-title" class="!mb-0 text-xl font-semibold">Filtry</h2>
            <button
                type="button"
                class="button button-ghost filter-drawer-close"
                data-filter-drawer-close
                aria-label="Zamknij panel filtrów"
            >
                <x-heroicon-o-x-mark class="icon" aria-hidden="true" />
            </button>
        </div>

        <form method="GET" action="{{ $action }}" class="filter-drawer-form">
            <div class="filter-drawer-body">
                @isset($drawerFilters)
                    {{ $drawerFilters }}
                @else
                    <x-listing-filter-fields
                        :filter-state="$filterState"
                        :areas="$areas"
                        id-prefix="drawer"
                        :all-cities-value="$allCitiesValue"
                        :show-area-filter="$showAreaFilter"
                    />
                @endisset
            </div>

            <div class="filter-drawer-footer">
                <x-button variant="secondary" :href="$filterState->clearUrl" class="flex-1">Wyczyść</x-button>
                <x-button type="submit" variant="primary" class="flex-1">Pokaż wyniki</x-button>
            </div>
        </form>
    </div>
</dialog>
