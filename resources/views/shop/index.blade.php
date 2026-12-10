@extends('layouts.public')

@section('title', $seoTitle)
@section('description', $seoDescription)

@if ($filterState->hasExplicitFiltersOrSort)
    @section('robots', 'noindex,follow')
@else
    @section('canonical', $filterState->canonicalUrl)
@endif

@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode($jsonLd) !!}</script>
@endpush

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
            <nav class="shop-subcats" aria-label="{{ $department !== null ? 'Podkategorie działu '.$department->name : 'Działy sklepu' }}">
                <ul class="shop-subcats-list">
                    @foreach ($chips as $chip)
                        @php
                            $chipUrl = $chip->parentSlug !== null
                                ? route('shop.subcategory', [$chip->parentSlug, $chip->slug])
                                : route('shop.department', $chip->slug);
                            $isCurrent = $activeCategory !== null && $activeCategory->id === $chip->id;
                        @endphp
                        <li>
                            <a
                                href="{{ $chipUrl }}"
                                @class(['shop-subcat-pill', 'shop-subcat-pill-active' => $isCurrent])
                                @if ($isCurrent) aria-current="page" @endif
                            >
                                <span>{{ $chip->name }}</span>
                                <span class="shop-subcat-count tabular-nums">{{ $chip->offerCount }}</span>
                            </a>
                        </li>
                    @endforeach
                    @if ($department === null)
                        <li>
                            <a href="{{ route('services.index') }}" class="shop-subcat-pill">
                                <span>Usługi</span>
                                <span class="shop-subcat-count tabular-nums">{{ $totalServiceOffers ?? 0 }}</span>
                            </a>
                        </li>
                    @endif
                </ul>
            </nav>
        @endif
    </div>

    @php
        $summaryPrefix = $filterState->selectedCity !== null ? 'Miasto: '.$filterState->selectedCity : 'Cała Polska';
        $summaryText = $summaryPrefix.' · Liczba ofert: '.$paginator->total();
    @endphp

    <x-listing-shell
        :filter-state="$filterState"
        :areas="$areas"
        :sorts="$sorts"
        ad-slot="shop_sidebar"
        :ad-area="$adArea"
        :action="$action"
        sidebar-submit-variant="primary"
        drawer-id="shop-filters-dialog"
        :summary-text="$summaryText"
        :show-area-filter="$activeCategory === null"
    >
        <x-slot:sidebarTop>
            @include('shop._category-tree', [
                'tree' => $tree,
                'totalShopOffers' => $totalShopOffers,
                'department' => $department,
                'subcategory' => $subcategory,
                'serviceCategories' => $serviceCategories ?? [],
                'totalServiceOffers' => $totalServiceOffers ?? 0,
            ])
        </x-slot:sidebarTop>

        @include('shop._featured-in-category')

        <section aria-labelledby="shop-offers-heading">
            <h2 id="shop-offers-heading" class="sr-only">Oferty w kategorii {{ $heading }}</h2>

            @if ($cards === [] && ! empty($shippingFallback) && ! empty($shippingFallbackCards))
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
                            :can-cart="$canCart"
                            :guest="$guest"
                            :login-url="$loginUrl"
                        />
                    @endforeach
                </ul>
            @elseif ($cards === [])
                @if (! empty($showCityAlert))
                    <div class="mb-6">
                        <x-city-shop-alert :city="$cityAlertCity ?? null" :already-requested="$cityAlertRequested ?? false" />
                    </div>
                @endif

                <div class="empty-state">
                    <x-heroicon-o-shopping-bag aria-hidden="true" />
                    <h3 class="!mb-2">
                        @if ($filterState->hasActiveFilters())
                            Brak ofert dla wybranych filtrów.
                        @else
                            Brak dostępnych ofert w tej kategorii.
                        @endif
                    </h3>
                    <p class="!mb-4 text-text-2">
                        Sprawdź propozycje dopasowania obsady w Doradcy albo zmień kryteria wyszukiwania.
                    </p>
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="secondary" :href="route('advisor')">Przejdź do Doradcy</x-button>
                        @if ($filterState->hasActiveFilters())
                            <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                        @endif
                        @if ($activeCategory !== null)
                            <x-button variant="secondary" :href="route('shop.index')">Wszystkie oferty sklepu</x-button>
                        @endif
                    </div>
                </div>
            @else
                <ul class="offer-card-grid">
                    @foreach ($cards as $card)
                        <x-offer-card
                            :offer="$card->offer"
                            :name="$card->recordName"
                            :thumbnail-url="$card->thumbnailUrl"
                            :thumbnail-is-fallback="$card->thumbnailIsFallback"
                            :can-cart="$canCart"
                            :guest="$guest"
                            :login-url="$loginUrl"
                        />

                        @if ($loop->iteration === 8)
                            <li class="col-span-full shop-inline-slot" data-ad-slot="shop_inline"><x-ad-slot code="shop_inline" :area="$adArea" :city="$filterState->selectedCity" /></li>
                        @endif
                    @endforeach
                </ul>

                <x-listing-pagination :paginator="$paginator" />
            @endif
        </section>

        @if ($description !== null && $description !== '')
            <section class="mt-8 border-t border-line pt-6" aria-label="Opis kategorii">
                <div class="max-w-prose whitespace-pre-line text-sm leading-relaxed text-text-2">{{ $description }}</div>
            </section>
        @endif
    </x-listing-shell>
@endsection
