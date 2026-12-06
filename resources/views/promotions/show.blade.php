@extends('layouts.public')

@section('title', $campaign->name.' | Promocje | Aikwarium')

@section('description', $campaign->description !== null ? \Illuminate\Support\Str::limit($campaign->description, 160, '…', preserveWords: true) : $campaign->name.': aktualne oferty promocyjne sklepów akwarystycznych z najniższą ceną z 30 dni przed obniżką.')

@section('content')
    <nav aria-label="Ścieżka nawigacji" class="mb-6 text-sm text-muted">
        <ol class="m-0 flex list-none flex-wrap items-center gap-x-2 p-0">
            <li><a href="{{ route('home') }}" class="inline-flex min-h-11 items-center">Strona główna</a></li>
            <li><span aria-hidden="true">›</span> <a href="{{ route('promotions.index') }}" class="inline-flex min-h-11 items-center">Promocje</a></li>
            <li aria-current="page"><span aria-hidden="true">›</span> {{ $campaign->name }}</li>
        </ol>
    </nav>

    <div class="page-hero">
        <span class="eyebrow">{{ $campaign->badgeText }}</span>
        <h1>{{ $campaign->name }}</h1>
        @if ($campaign->description !== null)
            <p class="lead">{{ $campaign->description }}</p>
        @endif
        <p class="text-sm text-muted">
            Termin kampanii:
            {{ \Illuminate\Support\Carbon::instance($campaign->startsAt)->timezone($displayTimezone)->format('d.m.Y H:i') }}
            do
            {{ \Illuminate\Support\Carbon::instance($campaign->endsAt)->timezone($displayTimezone)->format('d.m.Y H:i') }}
        </p>
        <div class="mt-4">
            <x-button variant="secondary" :href="route('promotions.index')">
                <x-heroicon-o-arrow-left class="icon" aria-hidden="true" />
                Wszystkie promocje
            </x-button>
        </div>
    </div>

    @include('promotions._filters', [
        'action' => route('promotions.show', $campaign->slug),
        'cities' => $cities,
        'selectedCity' => $selectedCity,
        'selectedCityValue' => $selectedCityValue,
        'selectedArea' => $selectedArea,
        'areas' => $areas,
    ])

    @php
        $allPolandParams = ['miasto' => 'wszystkie'] + ($selectedArea !== null ? ['obszar' => $selectedArea->value] : []);
    @endphp
    @include('promotions._offers', [
        'heading' => 'Oferty w kampanii',
        'cards' => $cards,
        'selectedCity' => $selectedCity,
        'selectedArea' => $selectedArea,
        'canCart' => $canCart,
        'allPolandUrl' => route('promotions.show', ['campaign' => $campaign->slug] + $allPolandParams),
    ])
@endsection
