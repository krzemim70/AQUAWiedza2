@extends('layouts.public')

@section('title', $seoTitle)
@section('description', $seoDescription)

@if ($filterState->hasExplicitFiltersOrSort)
    @section('robots', 'noindex,follow')
@else
    @section('canonical', $filterState->canonicalUrl)
@endif

@section('content')
    <nav aria-label="Ścieżka nawigacji" class="mb-6 text-sm text-muted">
        <ol class="m-0 flex list-none flex-wrap items-center gap-x-2 p-0">
            @foreach ($breadcrumbs as $crumb)
                @if ($loop->first)
                    <li><a href="{{ $crumb['url'] }}" class="inline-flex min-h-11 items-center">{{ $crumb['name'] }}</a></li>
                @elseif ($loop->last)
                    <li aria-current="page"><span aria-hidden="true">›</span> {{ $crumb['name'] }}</li>
                @else
                    <li><span aria-hidden="true">›</span> <a href="{{ $crumb['url'] }}" class="inline-flex min-h-11 items-center">{{ $crumb['name'] }}</a></li>
                @endif
            @endforeach
        </ol>
    </nav>

    <div class="page-hero">
        <h1>{{ $heading }}</h1>
        @if ($intro !== null && $intro !== '')
            <p class="lead">{{ $intro }}</p>
        @endif

        @if ($chips !== [])
            <nav class="shop-subcats" aria-label="{{ $activeCategory !== null ? 'Kategorie usług' : 'Kategorie działu Usługi' }}">
                <ul class="shop-subcats-list">
                    @foreach ($chips as $chip)
                        @php
                            $isCurrent = $activeCategory !== null && $activeCategory->id === $chip->id;
                        @endphp
                        <li>
                            <a
                                href="{{ route('services.category', $chip->slug) }}"
                                @class(['shop-subcat-pill', 'shop-subcat-pill-active' => $isCurrent])
                                @if ($isCurrent) aria-current="page" @endif
                            >
                                <span>{{ $chip->name }}</span>
                                <span class="shop-subcat-count tabular-nums">{{ $chip->offerCount }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </div>

    @php
        $summaryPrefix = $filterState->selectedCity !== null
            ? 'Okolica: '.$filterState->selectedCity.($filterState->filter->radiusKm !== null ? ' (do '.$filterState->filter->radiusKm.' km)' : '')
            : 'Cała Polska';
        $summaryText = $summaryPrefix.' · Liczba usług: '.$paginator->total();
    @endphp

    <x-listing-shell
        :filter-state="$filterState"
        :sorts="$sorts"
        ad-slot="shop_sidebar"
        :action="$action"
        :all-cities-value="$filterState->allCitiesValue"
        sidebar-submit-variant="primary"
        drawer-id="services-filters-dialog"
        :summary-text="$summaryText"
        :show-area-filter="false"
    >
        <x-slot:sidebarTop>
            @include('shop._category-tree', [
                'tree' => $shopTree,
                'totalShopOffers' => $totalShopOffers,
                'department' => null,
                'subcategory' => null,
                'serviceCategories' => $serviceTree,
                'totalServiceOffers' => $totalServiceOffers,
                'inServices' => true,
                'activeServiceCategory' => $activeCategory,
            ])
        </x-slot:sidebarTop>

        <x-slot:sidebarFilters>
            @include('services._filter-fields', [
                'filterState' => $filterState,
                'modes' => $modes,
                'idPrefix' => 'sidebar-service',
            ])
        </x-slot:sidebarFilters>

        <x-slot:drawerFilters>
            @include('services._filter-fields', [
                'filterState' => $filterState,
                'modes' => $modes,
                'idPrefix' => 'drawer-service',
            ])
        </x-slot:drawerFilters>

        <section aria-labelledby="services-list-heading">
            <h2 id="services-list-heading" class="sr-only">Oferty usług: {{ $heading }}</h2>

            @if ($services === [] && ! empty($shippingFallback) && ! empty($shippingFallbackCards))
                <h3 class="mb-4 text-lg font-semibold">W Twojej okolicy brak ofert, oto oferty z wysyłką</h3>

                @if (! empty($showCityAlert))
                    <div class="mb-6">
                        <x-city-shop-alert :city="$cityAlertCity ?? null" :already-requested="$cityAlertRequested ?? false" />
                    </div>
                @endif

                <ul class="offer-card-grid">
                    @foreach ($shippingFallbackCards as $card)
                        <x-offer-card
                            :offer="$card->offer"
                            :name="$card->recordName"
                            :thumbnail-url="$card->thumbnailUrl"
                            :can-cart="$canCart ?? false"
                            :guest="$guest ?? true"
                            :login-url="$loginUrl ?? null"
                        />
                    @endforeach
                </ul>
            @elseif ($services === [])
                @if (! empty($showCityAlert))
                    <div class="mb-6">
                        <x-city-shop-alert :city="$cityAlertCity ?? null" :already-requested="$cityAlertRequested ?? false" />
                    </div>
                @endif

                <div class="empty-state">
                    <x-heroicon-o-wrench-screwdriver aria-hidden="true" />
                    <h3 class="!mb-2">
                        @if ($filterState->hasActiveFilters())
                            Brak usług dla wybranych filtrów.
                        @else
                            Brak dostępnych usług w tej kategorii.
                        @endif
                    </h3>
                    <p class="!mb-4 text-text-2">
                        Pokazujemy wyłącznie aktywne oferty usług zweryfikowanych firm akwarystycznych.
                    </p>
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="secondary" :href="route('advisor')">Przejdź do Doradcy</x-button>
                        @if ($filterState->hasActiveFilters())
                            <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                        @endif
                        @if ($activeCategory !== null)
                            <x-button variant="secondary" :href="route('services.index')">Wszystkie usługi</x-button>
                        @endif
                    </div>
                </div>
            @else
                <ul class="offer-card-grid">
                    @foreach ($services as $service)
                        <x-offer-card :service="$service" />

                        @if ($loop->iteration === 8)
                            <li class="col-span-full shop-inline-slot" data-ad-slot="shop_inline"><x-ad-slot code="shop_inline" :city="$filterState->selectedCity" /></li>
                        @endif
                    @endforeach
                </ul>

                <x-listing-pagination :paginator="$paginator" />
            @endif
        </section>

        @if ($description !== null && $description !== '')
            <section class="mt-8 border-t border-line pt-6" aria-label="Opis kategorii usług">
                <div class="max-w-prose whitespace-pre-line text-sm leading-relaxed text-text-2">{{ $description }}</div>
            </section>
        @endif
    </x-listing-shell>
@endsection
