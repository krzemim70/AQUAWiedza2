@extends('layouts.public')

@section('title', 'CO₂ z KH i pH | Aikwarium')
@section('description', 'Oszacuj przybliżone stężenie CO₂ w wodzie słodkiej na podstawie zmierzonych wartości KH i pH.')

@section('content')
    <div class="page-hero">
        <p><a class="inline-flex min-h-11 items-center" href="{{ route('calculators.index') }}">&larr; Kalkulatory</a></p>
        <h1>CO₂ z KH i pH</h1>
        <p class="lead">Oszacuj stężenie CO₂ w słodkiej wodzie na podstawie KH i pH.</p>
    </div>
    @include('calculators._errors')
    <form class="profile-form" method="GET" action="{{ route('calculators.co2') }}#wynik">
        <fieldset>
            <legend>Twoje pomiary</legend>
            <x-calc-field name="kh" label="KH (°dKH)" :value="$in['kh'] ?? ''" />
            <x-calc-field name="ph" label="pH" :value="$in['ph'] ?? ''" />
            <label class="calc-checkbox">
                <input type="checkbox" name="other_buffers" value="1" @checked(($in['other_buffers'] ?? null) === '1')>
                Używam buforów innych niż węglanowe
            </label>
        </fieldset>
        <x-button type="submit" name="oblicz" value="1">Oszacuj CO₂</x-button>
    </form>

    @include('calculators._result', ['headline' => 'Szacowane CO₂', 'decimals' => 1, 'missingHeadline' => 'Brak danych do oszacowania'])
@endsection
