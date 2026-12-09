@extends('layouts.public')

@section('title', 'Aikwarium | dobór ryb i roślin do akwarium')
@section('description', 'Doradca akwarystyczny: dobierz ryby i rośliny do wielkości zbiornika, temperatury i pH, sprawdź parametry i oferty sklepów zoologicznych.')

@php
    $jsonLd = \App\Domain\Seo\StructuredData::home(
        homeUrl: url('/'),
        logoUrl: asset('icons/aikwarium-512.png'),
        searchUrl: route('catalog.search'),
    );
@endphp

@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode($jsonLd) !!}</script>
@endpush
@section('main', 'home')

@php
    $pozycji = fn (int $n) => $n === 1 ? 'pozycja' : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'pozycje' : 'pozycji');
    $areas = [
        ['fauna', 'Fauna', 'Ryby i inne zwierzęta dobrane do wielkości zbiornika, temperatury i pH.', $advisorUrl, 'Dobierz gatunki'],
        ['flora', 'Flora', 'Rośliny z informacją o trudności, świetle i potrzebie CO₂.', route('catalog.search'), 'Szukaj roślin'],
        ['equipment', 'Sprzęt', 'Filtry, oświetlenie i grzałki pasujące do akwarium.', route('catalog.search'), 'Szukaj sprzętu'],
        ['care', 'Pielęgnacja', 'Środki i zadania do regularnej opieki nad wodą.', route('catalog.search'), 'Szukaj preparatów'],
    ];
    [$leadArea, $otherAreas] = [$areas[0], array_slice($areas, 1)];
@endphp

@section('content')
    <section class="hero !py-8 md:!py-12" aria-labelledby="hero-title">
        <div class="container hero-grid">
            <div class="hero-copy">
                <h1 id="hero-title">Obsada akwarium dobrana do Twojego zbiornika</h1>
                <p class="lead">Podaj wielkość akwarium. Zobaczysz gatunek, który do niego pasuje.</p>
                <div class="hero-actions mt-6 items-center gap-4">
                    <x-button size="lg" :href="$advisorUrl">Dobierz obsadę <x-heroicon-o-arrow-right aria-hidden="true" class="icon" /></x-button>
                    <x-button size="lg" variant="secondary" :href="route('shop.index')">Przejdź do sklepu</x-button>
                    @if ($creatorEnabled ?? false)
                        <a class="inline-flex min-h-11 items-center text-base font-medium text-aqua underline underline-offset-4 hover:no-underline" href="{{ route('creator.show') }}">Kreator akwarium</a>
                    @endif
                    @guest
                        <a class="inline-flex min-h-11 items-center text-base font-medium text-aqua underline underline-offset-4 hover:no-underline" href="{{ route('register') }}">Załóż konto</a>
                    @else
                        <a class="inline-flex min-h-11 items-center text-base font-medium text-aqua underline underline-offset-4 hover:no-underline" href="{{ route('aquarium.index') }}">Moje akwarium</a>
                    @endguest
                </div>
            </div>
            <img class="hero-image max-h-80 lg:max-h-96" src="{{ asset('images/aikwarium-akwarium-1600.jpg') }}"
                srcset="{{ asset('images/aikwarium-akwarium-800.jpg') }} 800w, {{ asset('images/aikwarium-akwarium-1600.jpg') }} 1600w"
                sizes="(min-width: 960px) 540px, 100vw" width="1600" height="1000" fetchpriority="high" decoding="async"
                alt="Akwarium z roślinami, korzeniem i jasnymi promieniami światła w wodzie">
        </div>
    </section>

    @if (($shopDepartments ?? []) !== [])
        @php
            $ofert = static fn (int $n): string => $n === 1
                ? 'oferta'
                : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'oferty' : 'ofert');
            $uslug = static fn (int $n): string => $n === 1
                ? 'usługa'
                : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'usługi' : 'usług');
        @endphp
        <section class="section section-tint" aria-labelledby="home-shop-departments-title">
            <div class="container">
                <div class="flex flex-wrap items-baseline justify-between gap-4">
                    <div>
                        <h2 id="home-shop-departments-title" class="!mb-1">Działy sklepu</h2>
                        <p class="!mb-0 text-text-2">Przeglądaj oferty lokalnych sklepów akwarystycznych według działu.</p>
                    </div>
                    <a href="{{ route('shop.index') }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-medium text-aqua underline underline-offset-4 hover:no-underline">
                        Wszystkie oferty ({{ number_format($totalShopOffers ?? 0, 0, ',', "\u{00A0}") }})
                        <x-heroicon-o-arrow-right class="icon" aria-hidden="true" />
                    </a>
                </div>
                <ul class="home-shop-departments" aria-label="Działy sklepu akwarystycznego">
                    @foreach ($shopDepartments as $department)
                        <li>
                            <a href="{{ route('shop.department', $department->slug) }}" class="home-shop-department-card">
                                <span class="home-shop-department-name">{{ $department->name }}</span>
                                <span class="home-shop-department-count tabular-nums">
                                    {{ number_format($department->offerCount, 0, ',', "\u{00A0}")."\u{00A0}".$ofert($department->offerCount) }}
                                </span>
                            </a>
                        </li>
                    @endforeach
                    <li>
                        <a href="{{ route('services.index') }}" class="home-shop-department-card">
                            <span class="home-shop-department-name">Usługi</span>
                            <span class="home-shop-department-count tabular-nums">
                                {{ number_format($totalServiceOffers ?? 0, 0, ',', "\u{00A0}")."\u{00A0}".$uslug($totalServiceOffers ?? 0) }}
                            </span>
                        </a>
                    </li>
                </ul>
            </div>
        </section>
    @endif

    @foreach (['recentOffers' => 'Ostatnio oglądane', 'newOffers' => 'Nowe oferty'] as $key => $title)
        @if ($$key !== [])
            <section class="section border-b border-line" aria-labelledby="{{ $key }}-title">
                <div class="container">
                    <h2 id="{{ $key }}-title">{{ $title }}</h2>
                    <ul class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        @foreach ($$key as $card)
                            <x-offer-card :offer="$card->offer" :name="$card->recordName" :thumbnail-url="$card->thumbnailUrl" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
                        @endforeach
                    </ul>
                </div>
            </section>
        @endif
    @endforeach

    <section class="section section-tint" aria-labelledby="trust-title">
        <div class="container">
            <h2 id="trust-title">Zakupy w Aikwarium</h2>
            <ul class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <li>Weryfikacja firm w Białej liście VAT</li>
                <li>Opinie tylko po odbiorze</li>
                <li>„Na stanie” w czasie rzeczywistym</li>
                <li>Parametry z bazy wiedzy</li>
            </ul>
        </div>
    </section>

    @if (($featuredOffers ?? null) !== null && ! $featuredOffers->isEmpty())
        <div class="section border-b border-line">
            <div class="container">
                <x-featured-offers-block
                    :groups="$featuredOffers"
                    title="Promowane oferty"
                    heading-id="home-featured-title"
                    :can-cart="$canCart ?? false"
                    :guest="$guest ?? true"
                    :login-url="$loginUrl ?? route('login')"
                />
            </div>
        </div>
    @endif

    <section class="section" aria-labelledby="steps-title">
        <div class="container">
            <h2 id="steps-title">Jak to działa</h2>
            <ol class="mt-6 max-w-3xl list-none divide-y divide-line border-y border-line p-0">
                <li class="flex items-start gap-4 py-4">
                    <span class="w-6 shrink-0 text-lg font-semibold text-aqua tabular-nums" aria-hidden="true">1.</span>
                    <div>
                        <h3 class="mb-1 text-lg font-semibold">Opisz akwarium</h3>
                        <p class="!mb-0 text-text-2">Wybierz wielkość. Temperaturę, pH i wielkość ryby możesz dodać, jeśli je znasz.</p>
                    </div>
                </li>
                <li class="flex items-start gap-4 py-4">
                    <span class="w-6 shrink-0 text-lg font-semibold text-aqua tabular-nums" aria-hidden="true">2.</span>
                    <div>
                        <h3 class="mb-1 text-lg font-semibold">Zobacz dopasowanie</h3>
                        <p class="!mb-0 text-text-2">Doradca porównuje wymagania gatunków z Twoim zbiornikiem i podaje wynik w procentach.</p>
                    </div>
                </li>
                <li class="flex items-start gap-4 py-4">
                    <span class="w-6 shrink-0 text-lg font-semibold text-aqua tabular-nums" aria-hidden="true">3.</span>
                    <div>
                        <h3 class="mb-1 text-lg font-semibold">Kup w lokalnym sklepie</h3>
                        <p class="!mb-0 text-text-2">Wybierz ofertę sklepu w okolicy i odbierz zakup osobiście.</p>
                    </div>
                </li>
            </ol>
        </div>
    </section>

    <section class="section section-tint" aria-labelledby="areas-title">
        <div class="container">
            <h2 id="areas-title">Cztery obszary doradcy</h2>
            <p class="lead">Jedna baza wiedzy dla całego akwarium.</p>
            <div class="mt-8 grid gap-6 lg:grid-cols-12 lg:items-start">
                <div class="flex flex-col justify-between gap-4 rounded-lg border border-line bg-white p-6 lg:col-span-5">
                    <div>
                        <h3 class="mb-2 text-xl font-semibold">
                            <a href="{{ $leadArea[3] }}" class="inline-flex min-h-11 items-center text-ink underline underline-offset-4 hover:text-aqua">{{ $leadArea[1] }}</a>
                        </h3>
                        <p class="text-text-2">{{ $leadArea[2] }}</p>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                        <p class="!mb-0 text-sm font-semibold text-aqua-700 tabular-nums">@if ($counts[$leadArea[0]] > 0){{ number_format($counts[$leadArea[0]], 0, ',', "\u{00a0}") }} {{ $pozycji($counts[$leadArea[0]]) }}@else Katalog w przygotowaniu @endif</p>
                        <a href="{{ $leadArea[3] }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-medium text-aqua underline underline-offset-4 hover:no-underline">
                            {{ $leadArea[4] }} <x-heroicon-o-arrow-right class="icon" aria-hidden="true" />
                        </a>
                    </div>
                </div>
                <ul class="m-0 list-none divide-y divide-line border-y border-line p-0 lg:col-span-7">
                    @foreach ($otherAreas as [$key, $label, $text, $url, $cta])
                        <li class="flex flex-wrap items-baseline justify-between gap-4 py-4">
                            <div class="min-w-0 flex-1">
                                <h3 class="mb-1 text-lg font-semibold">
                                    <a href="{{ $url }}" class="inline-flex min-h-11 items-center text-ink underline underline-offset-4 hover:text-aqua">{{ $label }}</a>
                                </h3>
                                <p class="!mb-0 text-sm text-text-2">{{ $text }}</p>
                            </div>
                            <p class="!mb-0 shrink-0 text-sm font-semibold text-aqua-700 tabular-nums">@if ($counts[$key] > 0){{ number_format($counts[$key], 0, ',', "\u{00a0}") }} {{ $pozycji($counts[$key]) }}@else Katalog w przygotowaniu @endif</p>
                        </li>
                    @endforeach
                    <li>
                        <a href="{{ route('services.index') }}" class="home-shop-department-card">
                            <span class="home-shop-department-name">Usługi</span>
                            <span class="home-shop-department-count tabular-nums">
                                {{ number_format($totalServiceOffers ?? 0, 0, ',', "\u{00A0}")."\u{00A0}".$uslug($totalServiceOffers ?? 0) }}
                            </span>
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </section>

    <section class="section" aria-labelledby="tank-title">
        <div class="container split split-top">
            <div>
                <h2 id="tank-title">Moje akwarium</h2>
                <p class="lead">Prywatny panel, w którym trzymasz dane swoich zbiorników.</p>
                <div class="mt-6">
                    @auth
                        <x-button variant="secondary" :href="route('aquarium.index')">Otwórz panel</x-button>
                    @else
                        <x-button variant="secondary" :href="route('register')">Załóż konto</x-button>
                    @endauth
                </div>
            </div>
            <ul class="home-features">
                <li><x-heroicon-o-chart-bar aria-hidden="true" /><div><h3>Pomiary</h3><p>Zapisuj parametry wody i sprawdzaj je z zalecanymi zakresami.</p></div></li>
                <li><x-heroicon-o-book-open aria-hidden="true" /><div><h3>Dziennik</h3><p>Notuj zmiany wody, zakupy i obserwacje.</p></div></li>
                <li><x-heroicon-o-bell aria-hidden="true" /><div><h3>Przypomnienia</h3><p>Ustaw cykliczne zadania, na przykład podmiany wody.</p></div></li>
                <li><x-heroicon-o-calculator aria-hidden="true" /><div><h3>Kalkulator Redfielda</h3><p>Podaj azotany i fosforany, a zobaczysz stosunek N:P.</p></div></li>
            </ul>
        </div>
    </section>

    <x-ad-slot code="home_mid" class="container my-8" />

    <section class="section border-t border-line" aria-labelledby="shops-title">
        <div class="container split split-top">
            <div>
                <h2 id="shops-title">Sklepy w okolicy</h2>
                <p class="lead">Oferty lokalnych sklepów akwarystycznych w jednym miejscu.</p>
            </div>
            <ul class="home-features">
                <li><div><h3>Blisko Ciebie</h3><p>Zobacz, które sklepy mają potrzebny gatunek lub sprzęt.</p></div></li>
                <li><div><h3>Odbiór osobisty</h3><p>Wyślij koszyk do sklepu i odbierz zamówienie na miejscu.</p></div></li>
            </ul>
        </div>
    </section>

    <section class="section section-tint" aria-labelledby="plans-title">
        <div class="container">
            <h2 id="plans-title">Plany</h2>
            <div class="mt-8 grid gap-6 lg:grid-cols-12 lg:items-start">
                <article class="flex flex-col items-start gap-4 rounded-lg border-2 border-aqua bg-white p-6 lg:col-span-5">
                    <h3 class="!mb-0 text-xl font-semibold">Tank</h3>
                    <p class="!mb-0 text-2xl font-semibold text-ink">Bezpłatnie</p>
                    <p class="!mb-0 text-text-2">Konto z jednym zbiornikiem, rankingiem gatunków i kalkulatorem Redfielda.</p>
                    <x-button variant="secondary" :href="route('register')">Załóż konto</x-button>
                </article>
                <ul class="m-0 list-none divide-y divide-line border-y border-line p-0 lg:col-span-7">
                    <li class="flex flex-wrap items-center justify-between gap-4 py-6">
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-baseline gap-3">
                                <h3 class="!mb-0 text-lg font-semibold">Drop</h3>
                                <p class="!mb-0 text-base font-semibold text-ink">Bez konta</p>
                            </div>
                            <p class="!mb-0 text-sm text-text-2">Jeden szybki dobór dla gościa.</p>
                        </div>
                        <x-button variant="secondary" :href="route('drop.show')">Wypróbuj szybki dobór</x-button>
                    </li>
                    <li class="flex flex-wrap items-center justify-between gap-4 py-6">
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-baseline gap-3">
                                <h3 class="!mb-0 text-lg font-semibold">Fishroom</h3>
                                <p class="!mb-0 text-base font-semibold text-ink tabular-nums">{{ $price ?? 'Płatny' }}</p>
                            </div>
                            <p class="!mb-0 text-sm text-text-2">Historia i trendy pomiarów, dziennik, przypomnienia i prowadzony dobór.</p>
                        </div>
                        <x-button variant="secondary" :href="route('register')">Zacznij od konta</x-button>
                    </li>
                </ul>
            </div>
        </div>
    </section>

    <section class="section" aria-labelledby="forshops-title">
        <div class="container">
            <div class="cta-band cta-band-plain">
                <div>
                    <h2 id="forshops-title">Masz sklep akwarystyczny?</h2>
                    <p>Dodaj ofertę, pokaż ją klientom z okolicy i przyjmuj zamówienia do odbioru osobistego. Zgłoszenie weryfikujemy przed publikacją.</p>
                </div>
                <x-button size="lg" variant="secondary" :href="route('register.create', 'sklep')">Zarejestruj sklep</x-button>
            </div>
        </div>
    </section>

    <section class="section section-tint" aria-labelledby="faq-title">
        <div class="container">
            <div class="faq faq-prose">
                <h2 id="faq-title">Pytania i odpowiedzi</h2>
                <details><summary>Czy muszę mieć konto?</summary><p>Nie. Jeden szybki dobór możesz wykonać bez konta. Konto Tank jest bezpłatne i daje własny zbiornik.</p></details>
                <details><summary>Czy kupuję przez Aikwarium?</summary><p>Nie. Zamówienie trafia do lokalnego sklepu, a płatność i odbiór odbywają się w sklepie.</p></details>
                <details><summary>Skąd są dane o gatunkach?</summary><p>Z katalogu Aikwarium: każdy gatunek ma zakresy temperatury i pH oraz wymagania co do zbiornika.</p></details>
                <details><summary>Co daje plan Fishroom?</summary><p>Historię pomiarów z trendami, dziennik, przypomnienia i prowadzony dobór obsady.</p></details>
            </div>
        </div>
    </section>
@endsection
