@extends('layouts.public')

@section('title', 'Doradca akwarystyczny | Aikwarium')
@section('description', 'Doradca akwarystyczny Aikwarium: szybki dobór ryb, kreator zbiornika i ranking obsady dla Twojego akwarium.')
@section('main', 'page-shell advisor-shell')

@section('content')
    <header class="max-w-3xl">
        <h1>Doradca akwarystyczny</h1>
        <p class="lead">Wybierz, jak chcesz dobrać obsadę, rośliny lub sprzęt do akwarium.</p>
    </header>

    @php
        $primaryKey = match (true) {
            (bool) ($creatorEnabled ?? false) => 'creator',
            $guidedAccess->allowed => 'guided',
            $tankAccess->allowed => 'tank',
            $quickAccess->allowed && ! $guidedAccess->allowed => 'quick',
            $togetherAccess->allowed => 'together',
            default => null,
        };
    @endphp

    <div class="mt-8 grid gap-6 lg:grid-cols-2">
        @if ($creatorEnabled ?? false)
            <article @class(['card flex flex-col items-start', 'border-aqua lg:col-span-2' => $primaryKey === 'creator'])>
                <h2>Zaplanuj nowe akwarium krok po kroku</h2>
                <p class="text-text-2">Ułóż litraż, obsadę, rośliny, sprzęt i pielęgnację z porównaniem zgodności oraz ofertami sklepów, bez logowania.</p>
                <x-button class="mt-auto" :variant="$primaryKey === 'creator' ? 'primary' : 'secondary'" :href="route('creator.show')">Otwórz kreator <x-heroicon-o-arrow-right class="icon" aria-hidden="true" /></x-button>
            </article>
        @endif

        @foreach ([
            ['guided', 'Krok po kroku', 'Odpowiedz na kilka pytań. Dobierz ryby, rośliny, sprzęt lub produkty do pielęgnacji albo sprawdź konkretny produkt.', $guidedAccess, 'advisor.guided', 'Uruchom kreator'],
            ['tank', 'Dobierz do mojego zbiornika', 'Użyj parametrów zapisanych w Moim akwarium i zobacz ranking gatunków dla swojego zbiornika.', $tankAccess, 'advisor.tank', 'Wybierz zbiornik'],
        ] as [$key, $title, $description, $access, $route, $action])
            <article @class(['card flex flex-col items-start', 'border-aqua lg:col-span-2' => $primaryKey === $key])>
                <h2>{{ $title }}</h2>
                <p class="text-text-2">{{ $description }}</p>
                @if ($access->allowed)
                    <x-button class="mt-auto" :variant="$primaryKey === $key ? 'primary' : 'secondary'" :href="route($route)">{{ $action }} <x-heroicon-o-arrow-right class="icon" aria-hidden="true" /></x-button>
                @else
                    <div class="advisor-access-note mt-auto" data-access="{{ $access->reason }}">
                        <x-heroicon-o-lock-closed class="size-5 shrink-0" aria-hidden="true" />
                        {{ $access->message }}
                    </div>
                @endif
            </article>
        @endforeach

        @if ($quickAccess->allowed && ! $guidedAccess->allowed)
            <article @class(['card flex flex-col items-start', 'border-aqua lg:col-span-2' => $primaryKey === 'quick'])>
                <h2>Szybki dobór</h2>
                <p class="text-text-2">Podaj wielkość akwarium, aby zobaczyć propozycję gatunku bez logowania.</p>
                <div class="mt-auto flex flex-wrap gap-3">
                    <x-button :variant="$primaryKey === 'quick' ? 'primary' : 'secondary'" :href="route('drop.show')">Dobierz obsadę</x-button>
                    <x-button variant="secondary" :href="route('register')">Załóż konto</x-button>
                </div>
            </article>
        @endif

        @if ($togetherAccess->allowed)
            <article @class(['card flex flex-col items-start', 'border-aqua lg:col-span-2' => $primaryKey === 'together'])>
                <h2>Czy te ryby mogą być razem?</h2>
                <p class="text-text-2">Porównaj wymagania temperatury, pH i wielkości zbiornika wybranych gatunków z dowodami z katalogu.</p>
                <x-button class="mt-auto" :variant="$primaryKey === 'together' ? 'primary' : 'secondary'" :href="route('advisor.together')">Porównaj gatunki <x-heroicon-o-arrow-right class="icon" aria-hidden="true" /></x-button>
            </article>
        @endif
    </div>
@endsection
