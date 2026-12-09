@extends('layouts.public')

@section('title', 'Oferta nie jest już dostępna | Aikwarium')
@section('robots', 'noindex')

@section('content')
    <x-card class="max-w-3xl space-y-4">
        <h1 class="!mb-0">Ta oferta nie jest już dostępna</h1>
        <p class="lead !mb-0">
            @if ($recordName !== null)
                Oferta na „{{ $recordName }}” wygasła, została wycofana przez sklep albo wstrzymana.
            @else
                Oferta wygasła, została wycofana przez sklep albo wstrzymana.
            @endif
        </p>

        <div class="flex flex-wrap items-center gap-3 pt-2">
            @if ($catalogUrl !== null)
                <x-button variant="primary" :href="$catalogUrl">Porównaj wszystkie sklepy</x-button>
                <x-button variant="secondary" :href="route('shop.index')">Przejdź do sklepu</x-button>
            @else
                <x-button variant="primary" :href="route('shop.index')">Przejdź do sklepu</x-button>
            @endif
            <x-button variant="secondary" :href="route('catalog.search')">Szukaj w katalogu</x-button>
        </div>

        <p class="!mb-0 border-t border-line pt-4 text-sm text-muted tabular-nums">Kod odpowiedzi: 410</p>
    </x-card>

    <x-recommendation-section
        :items="$similarCards"
        title="Podobne"
        subtitle="Pozycje z tego samego obszaru o zgodnych parametrach w bazie wiedzy."
        heading-id="offer-gone-similar-title"
        section-key="similar"
        :can-cart="$canCart"
        :guest="$guest"
        :login-url="$loginUrl"
    />
@endsection
