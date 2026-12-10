@extends('layouts.public')

@section('title', $result->query !== '' ? 'Wyniki wyszukiwania: '.$result->query.' | Aikwarium' : 'Szukaj produktu lub kodu kreskowego | Aikwarium')
@section('description', 'Wyszukaj ryby, rośliny, sprzęt lub preparaty akwarystyczne po nazwie, ID rekordu albo kodzie kreskowym EAN-13, EAN-8 i UPC-A.')
@if ($filterState->hasExplicitFiltersOrSort)
    @section('robots', 'noindex,follow')
@else
    @section('canonical', $filterState->canonicalUrl)
@endif
@section('main', 'page-shell advisor-shell')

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

    <header class="page-hero">
        <h1>Wyszukaj produkt lub kod kreskowy</h1>
        <p class="lead">
            Wpisz nazwę gatunku, rośliny, sprzętu, identyfikator katalogu albo zeskanuj kod kreskowy z opakowania (EAN-13, EAN-8, UPC-A).
        </p>
    </header>

    <section class="card" aria-labelledby="public-search-heading">
        <h2 id="public-search-heading" class="sr-only">Formularz wyszukiwania</h2>
        <form method="GET" action="{{ route('catalog.search') }}" class="flex flex-wrap items-end gap-3" role="search">
            @foreach ($filterState->queryHiddenParams as $paramName => $paramValue)
                <input type="hidden" name="{{ $paramName }}" value="{{ $paramValue }}">
            @endforeach
            <div class="min-w-60 flex-1">
                <label for="public-search-q">Nazwa produktu, ID katalogu lub kod kreskowy (8, 12 lub 13 cyfr)</label>
                <input
                    id="public-search-q"
                    type="search"
                    name="q"
                    value="{{ $result->query }}"
                    autocomplete="off"
                    placeholder="np. Neon Innesa, SP0046 lub 5901234567893"
                    aria-describedby="public-search-hint"
                >
            </div>
            <x-button type="submit">Szukaj produktów</x-button>
        </form>
        <p id="public-search-hint" class="!mb-0 mt-2 text-sm text-muted">
            Poprawny kod kreskowy EAN-13, EAN-8 lub UPC-A dopasowujemy dokładnie do zweryfikowanych kart katalogu i aktywnych ofert sklepów.
        </p>
    </section>

    @php
        $summaryText = $hasSearchActivity && ! $result->tooShort
            ? 'Liczba wyników: '.$totalHits
            : null;
    @endphp

    <x-listing-shell
        :filter-state="$filterState"
        :areas="$areas"
        :sorts="$sorts"
        ad-slot="search_sidebar"
        :action="route('catalog.search')"
        sidebar-submit-variant="secondary"
        drawer-id="search-filters-dialog"
        :summary-text="$summaryText"
        :show-sort="$hasSearchActivity && ! $result->tooShort"
    >
        @if ($hasSearchActivity)
            <section class="space-y-6" aria-labelledby="search-results-heading">
                <div role="status" aria-live="polite" aria-atomic="true">
                    @if ($result->tooShort)
                        <h2 id="search-results-heading" class="sr-only">Komunikat wyszukiwania</h2>
                        <x-alert type="info">
                            Wpisz co najmniej {{ $result->minChars }} znaki nazwy, identyfikator rekordu albo poprawny kod kreskowy.
                        </x-alert>
                    @elseif (! empty($shippingFallback) && ! empty($fallbackHits))
                        <h2 id="search-results-heading">W Twojej okolicy brak ofert, oto oferty z wysyłką</h2>
                    @elseif ($result->isBarcode && $hits === [])
                        <h2 id="search-results-heading" class="sr-only">Brak wyników dla kodu kreskowego</h2>
                        <x-alert type="info">
                            @if ($filterState->hasActiveFilters())
                                Nie znaleziono produktu o tym kodzie dla wybranych filtrów.
                            @else
                                Nie znaleziono produktu o tym kodzie.
                            @endif
                        </x-alert>
                    @elseif ($hits === [])
                        <h2 id="search-results-heading" class="sr-only">Brak wyników wyszukiwania</h2>
                        <x-alert type="info">
                            @if ($result->query !== '' && $filterState->hasActiveFilters())
                                Brak wyników dla frazy „{{ $result->query }}” przy wybranych filtrach.
                            @elseif ($result->query !== '')
                                Brak wyników dla frazy „{{ $result->query }}”. Spróbuj innej nazwy lub pełnego identyfikatora rekordu.
                            @else
                                Brak wyników dla wybranych filtrów.
                            @endif
                        </x-alert>
                    @else
                        <h2 id="search-results-heading" class="tabular-nums">
                            @if ($result->isBarcode)
                                Wyniki dla kodu {{ $barcodeFormat }} {{ $result->query }} ({{ $totalHits }})
                            @elseif ($result->query !== '')
                                Wyniki wyszukiwania ({{ $totalHits }})
                            @else
                                Dopasowane produkty ({{ $totalHits }})
                            @endif
                        </h2>
                    @endif
                </div>

                @if (! empty($showCityAlert))
                    <x-city-shop-alert :city="$cityAlertCity ?? null" :already-requested="$cityAlertRequested ?? false" />
                @endif

                @if (! $result->tooShort && $hits === [] && ! empty($shippingFallback) && ! empty($fallbackHits))
                    <ul class="m-0 list-none space-y-6 p-0" aria-label="Oferty z wysyłką">
                        @foreach ($fallbackHits as $hit)
                            <li class="card">
                                <div class="flex flex-wrap items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <p class="!mb-1 text-xs font-medium text-muted">
                                            {{ $hit->entry->area->label() }} · {{ $hit->entry->id }}
                                        </p>
                                        <h3 class="!mb-1">
                                            <a href="{{ route('catalog.show', [$hit->entry->area->value, $hit->entry->id]) }}" class="inline-flex min-h-11 items-center">
                                                {{ $hit->entry->name }}
                                            </a>
                                        </h3>
                                        @if ($hit->entry->nameLatin)
                                            <p class="latin-name !mb-0 text-sm" lang="la">{{ $hit->entry->nameLatin }}</p>
                                        @endif
                                    </div>
                                    <x-button variant="secondary" :href="route('catalog.show', [$hit->entry->area->value, $hit->entry->id])">
                                        Zobacz w bazie wiedzy
                                    </x-button>
                                </div>

                                @if ($canOffers)
                                    <div class="mt-4 border-t border-line pt-4">
                                        <x-advisor-card-actions
                                            :area="$hit->entry->area"
                                            :id="$hit->entry->id"
                                            :name="$hit->entry->name"
                                            variant="offers"
                                            :offers="$hit->offers"
                                            :thumbnail-url="$thumbnails[$hit->entry->area->value.':'.$hit->entry->id] ?? ''"
                                        />
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @elseif (! $result->tooShort && $hits === [])
                    <div class="card">
                        @if ($filterState->hasActiveFilters())
                            <h3 class="text-lg font-semibold">Zmień kryteria filtrowania</h3>
                            <p class="mt-2 text-sm text-text-2">Wyczyść aktywne filtry albo skorzystaj z Doradcy akwarystycznego.</p>
                            <div class="mt-4 flex flex-wrap gap-3">
                                <x-button variant="secondary" :href="route('advisor')">Przejdź do Doradcy</x-button>
                                <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                            </div>
                        @else
                            <h3 class="text-lg font-semibold">Sprawdź inne narzędzia</h3>
                            <p class="mt-2 text-sm text-text-2">Możesz wyczyścić wyszukiwanie albo przejść bezpośrednio do wybranych sekcji serwisu:</p>
                            <ul class="mt-4 flex list-none flex-wrap gap-3 p-0">
                                <li><x-button variant="secondary" :href="route('advisor')">Doradca akwarystyczny</x-button></li>
                                <li><x-button variant="secondary" :href="route('catalog.search')">Wyczyść filtry</x-button></li>
                                @if ((bool) app(\App\Domain\Settings\Settings::class)->get(\App\Domain\Settings\SettingKey::CreatorEnabled))
                                    <li><x-button variant="secondary" :href="route('creator.show')">Kreator akwarium</x-button></li>
                                @endif
                                <li><x-button variant="secondary" :href="route('calculators.index')">Kalkulatory</x-button></li>
                                <li><x-button variant="secondary" :href="route('promotions.index')">Promocje</x-button></li>
                            </ul>
                        @endif
                    </div>
                @endif

                @if ($hits !== [])
                    <ul class="m-0 list-none space-y-6 p-0" aria-label="Znalezione produkty">
                        @foreach ($hits as $hit)
                            <li class="card">
                                <div class="flex flex-wrap items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <p class="!mb-1 text-xs font-medium text-muted">
                                            {{ $hit->entry->area->label() }} · {{ $hit->entry->id }}
                                        </p>
                                        <h3 class="!mb-1">
                                            <a href="{{ route('catalog.show', [$hit->entry->area->value, $hit->entry->id]) }}" class="inline-flex min-h-11 items-center">
                                                {{ $hit->entry->name }}
                                            </a>
                                        </h3>
                                        @if ($hit->entry->nameLatin)
                                            <p class="latin-name !mb-0 text-sm" lang="la">{{ $hit->entry->nameLatin }}</p>
                                        @endif
                                    </div>
                                    <x-button variant="secondary" :href="route('catalog.show', [$hit->entry->area->value, $hit->entry->id])">
                                        Zobacz w bazie wiedzy
                                    </x-button>
                                </div>

                                @if ($canOffers)
                                    <div class="mt-4 border-t border-line pt-4">
                                        <x-advisor-card-actions
                                            :area="$hit->entry->area"
                                            :id="$hit->entry->id"
                                            :name="$hit->entry->name"
                                            variant="offers"
                                            :offers="$hit->offers"
                                            :thumbnail-url="$thumbnails[$hit->entry->area->value.':'.$hit->entry->id] ?? ''"
                                        />
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    <x-listing-pagination :paginator="$paginator" />
                @endif
            </section>
        @else
            <div class="card">
                <h2 class="text-lg font-semibold">Zacznij wyszukiwanie</h2>
                <p class="!mb-0 mt-2 text-sm text-text-2">
                    Wpisz nazwę produktu, ID katalogu lub kod kreskowy powyżej, albo zawęź listę ofert za pomocą filtrów w panelu bocznym.
                </p>
            </div>
        @endif
    </x-listing-shell>
@endsection
