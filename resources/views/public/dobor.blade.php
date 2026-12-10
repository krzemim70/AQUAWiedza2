@extends('layouts.public')

@section('title', 'Szybki dobór ryb | Aikwarium')
@section('description', 'Szybki dobór ryb: wybierz wielkość akwarium, a pokażemy gatunek, który do niego pasuje.')

@section('content')
    <div class="page-hero"><h1>Szybki dobór ryb</h1>

    @auth
        </div>
        <p>Masz konto. Dobór dla swojego zbiornika znajdziesz w widoku <a href="{{ route('advisor.tank') }}">Doradca</a>.</p>
    @else
        <p class="lead">Wybierz wielkość akwarium, a pokażemy gatunek, który do niego pasuje.</p>
        </div>

        @if (($state ?? null) === 'limit')
            <p role="alert">Wykorzystałeś bezpłatny dobór. <a href="{{ route('register') }}">Załóż bezpłatne konto</a>, aby korzystać z doboru bez ograniczeń.</p>
        @elseif (($state ?? null) === 'blocked')
            <p role="alert">Zbyt wiele prób. Spróbuj ponownie za chwilę.</p>
        @elseif (($state ?? null) === 'none')
            <p role="status">Nie znaleźliśmy gatunków pasujących do tych kryteriów. Zmień wybór i spróbuj ponownie.</p>
        @elseif (($state ?? null) === 'tie')
            @php($top = $ranking->top())
            <section class="result-card" aria-labelledby="result-heading">
                <h2 id="result-heading">{{ $ranking->topCount }} gatunków z wynikiem {{ $top->percent() }}%</h2>
                <p>Kilka gatunków pasuje do Twojego akwarium tak samo dobrze. Możesz zobaczyć jeden z nich jako przykład albo doprecyzować wybór w formularzu poniżej.</p>
                <form method="POST" action="{{ route('drop.run') }}">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ $requestKey }}">
                    <input type="hidden" name="reveal" value="1">
                    @foreach (['size', 'fish', 'temperature', 'ph'] as $field)
                        <input type="hidden" name="{{ $field }}" value="{{ $values[$field] ?? '' }}">
                    @endforeach
                    <x-button type="submit">Pokaż przykład</x-button>
                </form>
                <p>Pozostałe wyniki: {{ count($ranking->matches) - 1 }}. <a href="{{ route('register') }}">Załóż bezpłatne konto</a>, aby zobaczyć pełną listę.</p>
            </section>
        @elseif (($state ?? null) === 'card')
            @php($top = $ranking->top())
            <section class="result-card" aria-labelledby="result-heading">
                <h2 id="result-heading">{{ $top->record->name }}</h2>
                <p><span class="latin-name" lang="la">{{ $top->record->latinName }}</span>, dopasowanie <span class="tabular-nums">{{ $top->percent() }}%</span></p>
                @include('advisor._fauna-specs', ['spec' => $topSpec ?? null])
                @if ($ranking->topCount > 1)
                    <p>To jeden z {{ $ranking->topCount }} równorzędnych gatunków z wynikiem {{ $top->percent() }}%.</p>
                @endif
                @if ($ranking->fishAdjusted)
                    <p>Dla tego zbiornika nie ma ryb o wybranej wielkości. Pokazujemy najbliższą dostępną: {{ $ranking->fish->label() }}.</p>
                @endif
                @if (count($ranking->matches) > 1)
                    <p>Pozostałe wyniki: {{ count($ranking->matches) - 1 }}. <a href="{{ route('register') }}">Załóż bezpłatne konto</a>, aby zobaczyć pełną listę z nazwami.</p>
                @endif
                @isset($saveTankUrl)
                    <p class="mt-4">
                        <x-button variant="secondary" :href="$saveTankUrl">Zapisz w moim akwarium</x-button>
                    </p>
                @endisset
            </section>
        @endif

        <form class="profile-form" method="POST" action="{{ route('drop.run') }}">
            @csrf
            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <fieldset>
                <legend>Twoje akwarium</legend>
                @include('advisor._profile', ['values' => $values ?? []])
            </fieldset>
            <x-button type="submit" :variant="($state ?? null) === 'tie' ? 'secondary' : 'primary'">{{ isset($state) ? 'Dobierz gatunki ponownie' : 'Dobierz gatunki' }}</x-button>
        </form>
    @endauth
@endsection
