@extends('errors.layout', [
    'heading' => 'Nie znaleziono strony',
    'description' => 'Sprawdź adres lub przejdź na stronę główną.',
    'hasPrimaryAction' => true,
])

@section('extra')
    <form method="GET" action="{{ route('catalog.search') }}" class="mt-6 flex flex-wrap items-end gap-3" role="search">
        <div class="min-w-60 flex-1">
            <label for="error-404-search">Wyszukaj w katalogu</label>
            <input
                id="error-404-search"
                type="search"
                name="q"
                autocomplete="off"
                placeholder="np. Neon Innesa, filtr lub kod EAN"
            >
        </div>
        <x-button type="submit">Szukaj produktów</x-button>
    </form>
@endsection

@section('action')
    <x-button variant="secondary" :href="route('advisor')">Doradca akwarystyczny</x-button>
    <x-button variant="secondary" :href="route('calculators.index')">Kalkulatory</x-button>
    <x-button variant="secondary" :href="route('promotions.index')">Promocje</x-button>
@endsection
