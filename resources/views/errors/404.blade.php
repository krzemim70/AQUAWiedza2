@extends('errors.layout', [
    'code' => 404,
    'heading' => 'Nie znaleziono strony',
    'description' => 'Strona mogła zostać przeniesiona, usunięta albo adres zawiera literówkę.',
    'hasPrimaryAction' => true,
])

@section('extra')
    <form method="GET" action="{{ route('catalog.search') }}" class="error-search" role="search">
        <div class="error-search-field">
            <label for="error-404-search">Wyszukaj w katalogu</label>
            <input
                id="error-404-search"
                type="search"
                name="q"
                autocomplete="off"
                placeholder="np. Neon Innesa, filtr lub kod EAN"
            >
        </div>
        <x-button type="submit">Szukaj</x-button>
    </form>
@endsection

@section('secondary_actions')
    <x-button variant="secondary" :href="route('advisor')">Doradca akwarystyczny</x-button>
@endsection
