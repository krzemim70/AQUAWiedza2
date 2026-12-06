@extends('layouts.public')

@section('title', 'Cm ryby na litr | Aikwarium')
@section('description', 'Policz orientacyjny wskaźnik centymetrów dorosłej ryby na litr wody na podstawie litrażu netto i wpisanych długości ryb.')

@section('content')
    <div class="page-hero">
        <p><a class="inline-flex min-h-11 items-center" href="{{ route('calculators.index') }}">&larr; Kalkulatory</a></p>
        <h1>Cm ryby na litr</h1>
        <p class="lead">Policz orientacyjny wskaźnik z litrażu netto i podanych przez Ciebie długości dorosłych ryb.</p>
    </div>
    @include('calculators._errors')
    @auth
        @if ($tanks !== [])
            <form class="profile-form" method="GET" action="{{ route('calculators.stocking') }}">
                <x-calc-field as="select" name="tank" label="Wczytaj obsadę i litraż zbiornika (opcjonalnie)">
                    <option value="">Wybierz zbiornik</option>
                    @foreach ($tanks as $id => $name)
                        <option value="{{ $id }}" @selected((string) ($in['tank'] ?? '') === (string) $id)>{{ $name }}</option>
                    @endforeach
                </x-calc-field>
                <x-button type="submit" variant="secondary">Wczytaj obsadę zbiornika</x-button>
            </form>
        @endif
    @endauth
    <form class="profile-form" method="GET" action="{{ route('calculators.stocking') }}#wynik">
        <input type="hidden" name="wiersze" value="{{ $rows }}">
        <x-calc-field name="volume" label="Litraż netto zbiornika (l)" :value="$in['volume'] ?? ''" />
        @for ($i = 0; $i < $rows; $i++)
            @php($n = $i + 1)
            <fieldset class="calc-row">
                <legend>Pozycja {{ $n }}</legend>
                <x-calc-field as="select" name="species[{{ $i }}]" label="Gatunek (opcjonalnie)" sr-suffix="(pozycja {{ $n }})">
                    <option value="">Wybierz gatunek</option>
                    @foreach ($species as $id => $name)
                        <option value="{{ $id }}" @selected(($in['species'][$i] ?? '') === (string) $id)>{{ $name }}</option>
                    @endforeach
                </x-calc-field>
                <x-calc-field name="quantity[{{ $i }}]" label="Ilość" sr-suffix="(pozycja {{ $n }})" :value="$in['quantity'][$i] ?? ''" inputmode="numeric" />
                <x-calc-field name="length[{{ $i }}]" label="Długość dorosłej ryby (cm)" sr-suffix="(pozycja {{ $n }})" :value="$in['length'][$i] ?? ''" />
            </fieldset>
        @endfor
        <div class="mt-4 flex flex-wrap gap-3">
            <x-button type="submit" name="oblicz" value="1">Oblicz obciążenie</x-button>
            <x-button type="submit" variant="secondary" name="wiersze" value="{{ min(40, $rows + 4) }}">Dodaj 4 pozycje</x-button>
        </div>
    </form>

    @include('calculators._result', ['headline' => 'Obciążenie'])
@endsection
