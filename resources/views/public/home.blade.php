@extends('layouts.public')

@section('title', 'Aikwarium | dobór ryb i roślin do akwarium')
@section('description', 'Dobierz obsadę, zaplanuj akwarium i przeglądaj oferty sklepów.')
@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode(\App\Domain\Seo\StructuredData::home(homeUrl: url('/'), logoUrl: asset('icons/aikwarium-512.png'), searchUrl: route('catalog.search'))) !!}</script>
@endpush
@section('main', 'home')
@section('content')
<div class="container">
    <section class="section" aria-labelledby="hero-title">
        <h1 id="hero-title">Sklepy akwarystyczne, dobór obsady i kreator akwarium</h1>
        <p class="lead">Dobierz obsadę, zaplanuj akwarium i przeglądaj oferty sklepów.</p>
        <div class="mt-6 flex flex-wrap items-end gap-4">
            <x-button size="lg" :href="$advisorUrl">Dobierz do mojego akwarium</x-button>
            <form action="{{ route('catalog.search') }}" method="get" class="flex flex-wrap items-end gap-2">
                <label class="block">Szukaj ofert <input class="block min-h-11 rounded border border-line px-4" type="search" name="q"></label>
                <x-button type="submit" variant="secondary">Szukaj</x-button>
            </form>
        </div>
        @if ($creatorEnabled)<a class="inline-flex min-h-11 items-center underline" href="{{ route('creator.show') }}">Kreator akwarium</a>@endif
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
                        <x-offer-card :offer="$card->offer" :name="$card->recordName" :thumbnail-url="$card->thumbnailUrl" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
    <section class="section" aria-labelledby="nearby-title" x-data="{ error: '', locate() { if (!navigator.geolocation) { this.error = 'Lokalizacja jest niedostępna.'; return; } navigator.geolocation.getCurrentPosition(async position => { try { const response = await fetch('{{ route('home.location') }}', { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }, body: JSON.stringify({ lat: Number(position.coords.latitude.toFixed(2)), lng: Number(position.coords.longitude.toFixed(2)) }) }); if (!response.ok) throw new Error(); location.reload(); } catch { this.error = 'Nie udało się zapisać lokalizacji.'; } }, () => { this.error = 'Nie udało się ustalić lokalizacji.'; }); } }">
        <h2 id="nearby-title">W okolicy</h2>
        @if ($location)
            <form method="post" action="{{ route('home.location') }}" class="flex items-center gap-2">@csrf<input type="hidden" name="clear" value="1"><span>Twoja okolica: {{ $location['label'] }} ·</span><button class="min-h-11 underline" type="submit">Zmień</button></form>
        @else
            <button type="button" class="inline-flex min-h-11 items-center gap-2 underline" @click="locate()"><x-heroicon-o-map-pin class="icon" aria-hidden="true" />Podaj moją lokalizację</button>
            <p>Pokażemy oferty z odbiorem w Twojej okolicy</p>
        @endif
        <p aria-live="polite" x-text="error"></p>
        <h3>{{ $nearbyTitle }}</h3>
        <ul class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach ($nearbyCards as $card)
                <x-offer-card :offer="$card['offer']" :name="$card['name']" :thumbnail-url="$card['thumbnail']" :reason="round($card['distance']).' km'" heading-tag="h4" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
            @endforeach
            @foreach ($shippingOffers as $card)
                <x-offer-card :offer="$card->offer" :name="$card->recordName" :thumbnail-url="$card->thumbnailUrl" heading-tag="h4" :can-cart="$canCart" :guest="$guest" :login-url="$loginUrl" />
            @endforeach
        </ul>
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
                <li><a href="{{ route('shop.department', $department->slug) }}" class="home-shop-department-card"><span class="home-shop-department-name">{{ $department->name }}</span><span class="home-shop-department-count">{{ $department->offerCount."\u{00A0}".$ofert($department->offerCount) }}</span></a></li>
            @endforeach
            <li><a href="{{ route('services.index') }}" class="home-shop-department-card"><span class="home-shop-department-name">Usługi</span><span class="home-shop-department-count">{{ $totalServiceOffers."\u{00A0}".$uslug($totalServiceOffers) }}</span></a></li>
        </ul>
        <ul class="mt-8 grid gap-4 md:grid-cols-3"><li>Weryfikacja firm w Białej liście VAT</li><li>Opinie tylko po odbiorze</li><li>Stany „Na stanie” aktualizowane przez sklep</li></ul>
    </section>
    @if ($creatorEnabled)
        <section class="section grid items-center gap-8 md:grid-cols-2" aria-labelledby="creator-title">
            <div><h2 id="creator-title">Kreator akwarium</h2><p>Zaplanuj swój zbiornik i wybierz jego wyposażenie. Dodaj rośliny oraz zwierzęta do projektu.</p><x-button :href="route('creator.show')">Otwórz kreator</x-button></div>
            <img src="{{ asset('creator-materials/kadr-startowy.jpg') }}" alt="Podgląd akwarium w kreatorze" loading="lazy" decoding="async" class="w-full rounded-lg">
        </section>
    @endif
    <section class="section" aria-labelledby="plans-title">
        <h2 id="plans-title">Plany</h2>
        <div class="overflow-x-auto"><table class="mt-6 w-full min-w-80 text-left tabular-nums"><thead><tr><th scope="col">Funkcja</th><th scope="col">Free<br>0&nbsp;zł</th><th scope="col">Pro<br>{{ $price ?? 'brak danych' }}</th></tr></thead><tbody>
            @foreach ([['Własne akwarium', true], ['Ranking gatunków', true], ['Pomiary', true], ['Kalkulator Redfielda', true], ['Historia pomiarów', false], ['Trendy pomiarów', false], ['Sugestie przypomnień', false], ['Prowadzony dobór', $guidedForTank]] as [$label, $free])
                <tr class="border-b border-line"><th scope="row" class="py-4">{{ $label }}</th><td>{{ $free ? '✓' : 'brak' }}</td><td>✓</td></tr>
            @endforeach
            </tbody><tfoot><tr><td></td><td class="py-4"><x-button variant="secondary" :href="route('register')">Załóż konto</x-button></td><td><x-button :href="route('register')">Wybierz Pro</x-button></td></tr></tfoot></table></div>
    </section>
    <section class="section" aria-labelledby="shops-title"><h2 id="shops-title">Dla sklepów</h2><p>Dodaj oferty swojego sklepu i przyjmuj zamówienia.</p><a class="inline-flex min-h-11 items-center underline" href="{{ route('register.create', 'sklep') }}">Zarejestruj sklep</a></section>
    <section class="section faq faq-prose" aria-labelledby="faq-title"><h2 id="faq-title">Pytania i odpowiedzi</h2>
        <details><summary>Czy muszę mieć konto?</summary><p>Nie. Jeden szybki dobór możesz wykonać bez konta.</p></details>
        <details><summary>Jak odebrać zamówienie?</summary><p>Warunki odbioru znajdziesz przy ofercie sklepu.</p></details>
        <details><summary>Co daje plan Pro?</summary><p>Między innymi historię i trendy pomiarów oraz sugestie przypomnień.</p></details>
    </section>
</div>
@endsection
