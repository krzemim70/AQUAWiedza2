@extends('layouts.public')

@section('title', 'Zamów usługę: '.$offer->title.' | Aikwarium')

@section('content')
    @php
        $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $priceText = $offer->price_to_grosze !== null && $offer->price_to_grosze > $offer->price_from_grosze
            ? $money($offer->price_from_grosze).' do '.$money($offer->price_to_grosze).' / '.$offer->price_unit->unitSuffix()
            : 'od '.$money($offer->price_from_grosze).' / '.$offer->price_unit->unitSuffix();
    @endphp

    <div class="mx-auto max-w-3xl space-y-6">
        <header class="space-y-2">
            <h1>Zamów usługę</h1>
            <p class="text-muted">Wyślij zgłoszenie bezpośrednio do firmy {{ $offer->shop->name }}.</p>
        </header>

        <x-card>
            <h2>{{ $offer->title }}</h2>
            <p class="mb-2"><strong>Usługodawca:</strong> {{ $offer->shop->name }} ({{ $offer->location->city ?: 'brak danych' }})</p>
            <p class="mb-2"><strong>Cena orientacyjna:</strong> <span class="tabular-nums">{{ $priceText }}</span></p>
            <p class="mb-0">
                <strong>Tryb realizacji:</strong> {{ $offer->service_mode->label() }}@if ($offer->service_mode->includesOnsite() && $offer->service_radius_km !== null) (dojazd do {{ $offer->service_radius_km }}&nbsp;km)@endif
            </p>
        </x-card>

        <x-card>
            <h2>Formularz zgłoszenia</h2>
            @include('services._request-form', [
                'offer' => $offer,
                'formToken' => $formToken,
                'guestEnabled' => $guestEnabled,
                'isOwnShop' => $isOwnShop,
            ])
        </x-card>
    </div>
@endsection
