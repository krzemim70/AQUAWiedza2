@extends('layouts.public')

@section('title', $result->query !== '' ? 'Wyniki wyszukiwania: '.$result->query.' — Aikwarium' : 'Szukaj produktu lub kodu kreskowego — Aikwarium')
@section('description', 'Wyszukaj ryby, rośliny, sprzęt lub preparaty akwarystyczne po nazwie, ID rekordu albo kodzie kreskowym EAN-13, EAN-8 i UPC-A.')
@if ($result->query !== '')
    @section('noindex', '1')
@endif
@section('main', 'page-shell advisor-shell')

@section('content')
    <nav aria-label="Ścieżka nawigacji" class="mb-6 text-sm text-muted">
        <ol class="m-0 flex list-none flex-wrap items-center gap-x-2 p-0">
            <li><a href="{{ route('home') }}" class="inline-flex min-h-11 items-center">Strona główna</a></li>
            <li aria-current="page"><span aria-hidden="true">›</span> Szukaj</li>
        </ol>
    </nav>

    <header class="page-hero">
        <p class="eyebrow">Baza wiedzy i oferty</p>
        <h1>Wyszukaj produkt lub kod kreskowy</h1>
        <p class="lead">
            Wpisz nazwę gatunku, rośliny, sprzętu, identyfikator katalogu albo zeskanuj kod kreskowy z opakowania (EAN-13, EAN-8, UPC-A).
        </p>
    </header>

    <section class="card" aria-labelledby="public-search-heading">
        <h2 id="public-search-heading" class="sr-only">Formularz wyszukiwania</h2>
        <form method="GET" action="{{ route('catalog.search') }}" class="flex flex-wrap items-end gap-3" role="search">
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
            <x-button type="submit">Szukaj</x-button>
        </form>
        <p id="public-search-hint" class="!mb-0 mt-2 text-sm text-muted">
            Poprawny kod kreskowy EAN-13, EAN-8 lub UPC-A dopasowujemy dokładnie do zweryfikowanych kart katalogu i aktywnych ofert sklepów.
        </p>
    </section>

    @if ($result->query !== '')
        <section class="mt-8 space-y-6" aria-labelledby="search-results-heading">
            <div role="status" aria-live="polite" aria-atomic="true">
                @if ($result->tooShort)
                    <x-alert type="info">
                        Wpisz co najmniej {{ $result->minChars }} znaki nazwy, identyfikator rekordu albo poprawny kod kreskowy.
                    </x-alert>
                @elseif ($result->isBarcode && $result->hits === [])
                    <x-alert type="info">
                        Nie znaleziono produktu o tym kodzie.
                    </x-alert>
                @elseif ($result->hits === [])
                    <x-alert type="info">
                        Brak wyników dla frazy „{{ $result->query }}”. Spróbuj innej nazwy lub pełnego identyfikatora rekordu.
                    </x-alert>
                @else
                    <h2 id="search-results-heading">
                        @if ($result->isBarcode)
                            Wyniki dla kodu {{ $barcodeFormat }} {{ $result->query }} ({{ count($result->hits) }})
                        @else
                            Wyniki wyszukiwania ({{ count($result->hits) }})
                        @endif
                    </h2>
                @endif
            </div>

            @if ($result->hits !== [])
                <ul class="m-0 list-none space-y-6 p-0" aria-label="Znalezione produkty">
                    @foreach ($result->hits as $hit)
                        <li class="card">
                            <div class="flex flex-wrap items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <p class="!mb-1 text-xs font-semibold uppercase tracking-wide text-muted">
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
                                    />
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
@endsection
