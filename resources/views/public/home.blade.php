@extends('layouts.public')

@section('title', 'Aikwarium | dobór ryb i roślin do akwarium')
@section('description', 'Dobierz obsadę, zaplanuj akwarium i przeglądaj oferty sklepów.')
@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode(\App\Domain\Seo\StructuredData::home(homeUrl: url('/'), logoUrl: asset('icons/aikwarium-512.png'), searchUrl: route('catalog.search'))) !!}</script>
@endpush
@section('main', 'home')
@section('content')
<div class="container">
    <section class="section home-hero" aria-labelledby="hero-title">
        <div>
        <h1 id="hero-title">Sklepy akwarystyczne, dobór obsady i kreator akwarium</h1>
        <p class="lead">Dobierz obsadę, zaplanuj akwarium i przeglądaj oferty sklepów.</p>
        <div class="mt-6 flex flex-wrap items-center gap-4">
            <x-button size="lg" :href="$advisorUrl">Dobierz do mojego akwarium</x-button>
            @if ($creatorEnabled)<x-button size="lg" variant="secondary" :href="route('creator.show')">Otwórz kreator</x-button>@endif
        </div>
        </div>
        <img src="{{ asset('creator-materials/kadr-startowy.jpg') }}" alt="Podgląd akwarium w kreatorze" decoding="async" class="w-full rounded-lg">
    </section>
    @if (! $featuredOffers->isEmpty())
        <div class="section"><x-featured-offers-block :groups="$featuredOffers" title="Promowane oferty" heading-id="home-featured-title" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" /></div>
    @endif
    @foreach (['recentOffers' => 'Ostatnio oglądane', 'newOffers' => 'Nowe oferty'] as $key => $title)
        @if ($$key !== [])
            <section class="section" aria-labelledby="{{ $key }}-title">
                <div class="flex flex-wrap items-center justify-between gap-4"><h2 id="{{ $key }}-title">{{ $title }}</h2><a class="inline-flex min-h-11 items-center underline" href="{{ route('shop.index') }}">Zobacz wszystkie</a></div>
                <ul class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
                    @foreach ($$key as $card)
                        <x-offer-card :offer="$card->offer" :name="$card->recordName" :thumbnail-url="$card->thumbnailUrl" :thumbnail-is-fallback="$card->thumbnailIsFallback" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
    <section class="section" aria-labelledby="nearby-title">
        <h2 id="nearby-title">W okolicy</h2>
        <div class="home-location">
            <x-location-picker
                :location="$userLocation"
                :cities="$activeCities"
                :radius-options="$radiusOptions"
                :can-save-as-user-city="$canSaveAsUserCity"
                dialog-id="home-location-dialog"
                :return-to="route('home')"
            />
            @if (! $userLocation)
                <span>Pokażemy oferty z odbiorem w Twojej okolicy</span>
            @endif
        </div>
        @if ($unknownCityMessage !== null)
            <x-alert type="info" class="mt-4">{{ $unknownCityMessage }}</x-alert>
        @endif
        @if ($showCityAlert)
            <div class="mt-4">
                <x-city-shop-alert :city="$cityAlertCity" :already-requested="$cityAlertRequested" />
            </div>
        @endif
        @if ($nearbyCards !== [] || $shippingOffers !== [])
            <h3 class="mt-6">{{ $nearbyTitle }}</h3>
            <ul class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
                @foreach ($nearbyCards as $card)
                    <x-offer-card :offer="$card['offer']" :name="$card['name']" :thumbnail-url="$card['thumbnail']" :thumbnail-is-fallback="$card['thumbnail_is_fallback'] ?? false" :reason="$card['distance'] !== null ? round($card['distance']).' km' : null" heading-tag="h4" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
                @endforeach
                @foreach ($shippingOffers as $card)
                    <x-offer-card :offer="$card->offer" :name="$card->recordName" :thumbnail-url="$card->thumbnailUrl" :thumbnail-is-fallback="$card->thumbnailIsFallback" heading-tag="h4" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
                @endforeach
            </ul>
        @else
            <div class="empty-state mt-6">
                <p class="!mb-4 text-text-2">Obecnie brak dostępnych ofert. Skorzystaj z Doradcy, aby dobrać obsadę i zaplanować akwarium.</p>
                <x-button variant="secondary" :href="route('advisor')">Przejdź do Doradcy</x-button>
            </div>
        @endif
    </section>
    <x-ad-slot code="home_mid" class="my-8" />
    <section class="section" aria-labelledby="departments-title">
        @php
            $ofert = static fn (int $n): string => $n === 1 ? 'oferta' : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'oferty' : 'ofert');
            $uslug = static fn (int $n): string => $n === 1 ? 'usługa' : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'usługi' : 'usług');
        @endphp
        <div class="flex flex-wrap items-center justify-between gap-4"><h2 id="departments-title">Działy sklepu</h2><a class="inline-flex min-h-11 items-center underline" href="{{ route('shop.index') }}">Przejdź do sklepu</a></div>
        <ul class="home-shop-departments">
            @foreach ($shopDepartments as $department)
                @if ($department->offerCount > 0)
                <li><a href="{{ route('shop.department', $department->slug) }}" class="home-shop-department-card"><x-dynamic-component :component="match ($department->slug) { 'ryby' => 'heroicon-o-sparkles', 'rosliny' => 'heroicon-o-sun', 'sprzet' => 'heroicon-o-wrench-screwdriver', 'pielegnacja' => 'heroicon-o-beaker', 'dekoracje' => 'heroicon-o-squares-2x2', default => 'heroicon-o-shopping-bag' }" class="icon text-aqua-700" aria-hidden="true" /><span class="home-shop-department-name">{{ $department->name }}</span><span class="home-shop-department-count">{{ $department->offerCount."\u{00A0}".$ofert($department->offerCount) }}</span></a></li>
                @endif
            @endforeach
            @if ($totalServiceOffers > 0)<li><a href="{{ route('services.index') }}" class="home-shop-department-card"><x-heroicon-o-wrench-screwdriver class="icon text-aqua-700" aria-hidden="true" /><span class="home-shop-department-name">Usługi</span><span class="home-shop-department-count">{{ $totalServiceOffers."\u{00A0}".$uslug($totalServiceOffers) }}</span></a></li>@endif
        </ul>
        <ul class="home-trust"><li><x-heroicon-o-check-badge class="icon" aria-hidden="true" />Weryfikacja firm w Białej liście VAT</li><li><x-heroicon-o-star class="icon" aria-hidden="true" />Opinie tylko po odbiorze</li><li><x-heroicon-o-archive-box class="icon" aria-hidden="true" />Stany „Na stanie” aktualizowane przez sklep</li></ul>
    </section>
    <section class="section" aria-labelledby="plans-title">
        <h2 id="plans-title">Plany</h2>
        <div class="home-plans">
            <article class="home-plan"><h3>Free</h3><p class="home-plan-price">0&nbsp;zł</p><ul><li>{{ $planLimits['tank'] }} własny zbiornik</li><li>Historia pomiarów ({{ $planLimits['history_days'] }} dni)</li><li>{{ $planLimits['reminders'] }} przypomnienia i {{ $planLimits['supplies'] }} zapasów</li><li>Asystent ({{ $planLimits['assistant_daily'] }} pytania dziennie)</li></ul><x-button variant="secondary" :href="route('register')">Załóż konto</x-button></article>
            <article class="home-plan home-plan-pro"><h3>Pro</h3><p class="home-plan-price">{{ $price ?? 'brak danych' }}</p><ul><li>Nielimitowane zbiorniki, przypomnienia i zapasy</li><li>Pełna historia i trendy pomiarów</li><li>Podpowiedzi przypomnień i dziennik</li><li>{{ $planLimits['trial_days'] }} dni na próbę bez karty</li></ul><x-button :href="route('register')">Wypróbuj Pro</x-button></article>
        </div>
        <div class="overflow-x-auto"><table class="home-plan-table"><thead><tr><th scope="col">Funkcja</th><th scope="col">Free</th><th scope="col">Pro</th></tr></thead><tbody>
            @foreach ([
                ['Własne zbiorniki', (string) $planLimits['tank'], 'Bez limitu'],
                ['Historia pomiarów', $planLimits['history_days'].' dni', 'Bez limitu'],
                ['Trendy pomiarów', false, true],
                ['Przypomnienia', (string) $planLimits['reminders'], 'Bez limitu'],
                ['Podpowiedzi przypomnień', false, true],
                ['Zapasy (na zbiornik)', (string) $planLimits['supplies'], 'Bez limitu'],
                ['Asystent (pytania dziennie)', (string) $planLimits['assistant_daily'], 'Bez limitu'],
                ['Dziennik zbiornika', false, true],
                ['Prowadzony dobór', $guidedForTank, true],
            ] as [$label, $free, $pro])
                <tr class="border-b border-line"><th scope="row" class="py-4">{{ $label }}</th><td>@if (is_string($free)){{ $free }}@elseif ($free)<x-heroicon-o-check class="icon text-aqua-700" aria-hidden="true" /><span class="sr-only">tak</span>@else<x-heroicon-o-x-mark class="icon" aria-hidden="true" /><span class="sr-only">nie</span>@endif</td><td>@if (is_string($pro)){{ $pro }}@else<x-heroicon-o-check class="icon text-aqua-700" aria-hidden="true" /><span class="sr-only">tak</span>@endif</td></tr>
            @endforeach
            </tbody></table></div>
    </section>
    <section class="section" aria-labelledby="shops-title"><div class="home-shops"><div><h2 id="shops-title">Dla sklepów</h2><p>Dodaj oferty swojego sklepu i przyjmuj zamówienia.</p></div><x-button :href="route('register.create', 'sklep')">Zarejestruj sklep</x-button></div></section>
    <section class="section faq faq-prose" aria-labelledby="faq-title"><h2 id="faq-title">Pytania i odpowiedzi</h2>
        <details><summary>Czy muszę mieć konto?</summary><p>Nie. Jeden szybki dobór możesz wykonać bez konta.</p></details>
        <details><summary>Jak odebrać zamówienie?</summary><p>Warunki odbioru znajdziesz przy ofercie sklepu.</p></details>
        <details><summary>Co daje plan Pro?</summary><p>Między innymi historię i trendy pomiarów oraz sugestie przypomnień.</p></details>
    </section>
</div>
@endsection
