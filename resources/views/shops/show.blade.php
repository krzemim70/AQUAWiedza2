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

@php
    $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
    $nb = "\u{00A0}";
    $summaryPrefix = $filterState->selectedCity !== null ? 'Miasto: '.$filterState->selectedCity.' · ' : '';
    $summaryText = $summaryPrefix.'Liczba ofert: '.$paginator->total();
@endphp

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

    <header class="card space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-2">
                <h1 class="!mb-0 wrap-break-word">{{ $shop->name }}</h1>
                <x-shop-rating
                    :average="$shop->rating->average"
                    :count="$shop->rating->count"
                    :shop-slug="$shop->slug"
                    :shop-name="$shop->name"
                />
            </div>
        </div>

        <section aria-labelledby="shop-locations-heading" class="border-t border-line pt-6">
            <h2 id="shop-locations-heading" class="!mb-4 text-lg font-semibold">Placówki i sposoby dostawy</h2>
            @if ($shop->locations === [])
                <p class="!mb-0 text-sm text-muted">brak danych</p>
            @else
                <ul class="m-0 grid list-none gap-4 p-0 sm:grid-cols-2">
                    @foreach ($shop->locations as $location)
                        @php
                            $city = trim($location->city) !== '' ? $location->city : 'brak danych';
                        @endphp
                        <li class="space-y-2 rounded-lg border border-line bg-tint/50 p-4 text-sm">
                            <p class="!mb-0 font-semibold text-ink">
                                {{ $location->name !== '' ? $location->name : 'Placówka' }}, {{ $city }}
                            </p>
                            @if ($location->address !== null)
                                <p class="!mb-0 text-text-2">{{ $location->address }}, {{ $city }}</p>
                            @endif
                            @if ($location->openingHours !== null)
                                <p class="!mb-0 text-text-2">Godziny otwarcia: {{ $location->openingHours }}</p>
                            @endif
                            @if ($location->phone !== null)
                                <p class="!mb-0 text-text-2">
                                    Telefon:
                                    <a href="tel:{{ preg_replace('/\s+/', '', $location->phone) }}" class="inline-flex min-h-11 items-center underline">{{ $location->phone }}</a>
                                </p>
                            @endif
                            <ul class="m-0 list-none space-y-1 border-t border-line px-0 pb-0 pt-2 text-text-2">
                                <li class="flex items-start gap-2">
                                    <x-heroicon-o-building-storefront class="mt-1 h-4 w-4 shrink-0 text-aqua-700" aria-hidden="true" />
                                    <span>Odbiór osobisty w placówce ({{ $city }})</span>
                                </li>
                                @if ($location->offersDelivery && $location->deliveryRadiusKm !== null)
                                    <li class="flex items-start gap-2 tabular-nums">
                                        <x-heroicon-o-truck class="mt-1 h-4 w-4 shrink-0 text-aqua-700" aria-hidden="true" />
                                        <span>
                                            Dowóz lokalny do {{ $location->deliveryRadiusKm }}{{ $nb }}km od {{ $city }}:
                                            @if ($location->deliveryFeeGrosze === 0)
                                                darmowy
                                            @else
                                                {{ $money($location->deliveryFeeGrosze) }}@if ($location->deliveryFreeFromGrosze !== null), darmowy od {{ $money($location->deliveryFreeFromGrosze) }}@endif
                                            @endif
                                        </span>
                                    </li>
                                @endif
                                @foreach ($location->shippingMethods as $method)
                                    <li class="flex items-start gap-2 tabular-nums">
                                        <x-heroicon-o-truck class="mt-1 h-4 w-4 shrink-0 text-aqua-700" aria-hidden="true" />
                                        <span>
                                            Wysyłka: {{ $method->name }}:
                                            @if ($method->feeGrosze === 0)
                                                darmowa
                                            @else
                                                {{ $money($method->feeGrosze) }}@if ($method->freeFromGrosze !== null), darmowa od {{ $money($method->freeFromGrosze) }}@endif
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <x-seller-omnibus-card :seller="$shop->seller" :open="false" :framed="false" class="!mt-0" />
    </header>

    <x-listing-shell
        :filter-state="$filterState"
        :areas="$areas"
        :sorts="$sorts"
        ad-slot="shop_sidebar"
        :action="$action"
        sidebar-submit-variant="primary"
        drawer-id="shop-profile-filters-dialog"
        :summary-text="$summaryText"
        :show-area-filter="true"
        :show-location-picker="false"
    >
        <section aria-labelledby="shop-profile-offers-heading">
            <h2 id="shop-profile-offers-heading" class="sr-only">Oferty sklepu {{ $shop->name }}</h2>

            @if ($cards === [])
                <div class="empty-state">
                    <x-heroicon-o-shopping-bag aria-hidden="true" />
                    <h3 class="!mb-2">
                        @if ($filterState->hasActiveFilters())
                            Brak ofert dla wybranych filtrów.
                        @else
                            Ten sklep nie ma obecnie aktywnych ofert.
                        @endif
                    </h3>
                    <p class="!mb-4 text-text-2">
                        Pokazujemy wyłącznie aktywne oferty powiązane z bazą wiedzy Aikwarium.
                    </p>
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="secondary" :href="route('advisor')">Przejdź do Doradcy</x-button>
                        @if ($filterState->hasActiveFilters())
                            <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                        @endif
                        <x-button variant="secondary" :href="route('shop.index')">Wszystkie oferty sklepu</x-button>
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
                    @endforeach
                </ul>

                <x-listing-pagination :paginator="$paginator" />
            @endif
        </section>
    </x-listing-shell>

    @if ($services !== [])
        <section class="mt-12 border-t border-line pt-8" aria-labelledby="shop-profile-services-heading">
            <h2 id="shop-profile-services-heading">Usługi firmy {{ $shop->name }}</h2>
            <ul class="offer-card-grid">
                @foreach ($services as $service)
                    <x-offer-card :service="$service" />
                @endforeach
            </ul>
        </section>
    @endif
@endsection
