@extends('errors.layout', [
    'code' => 410,
    'heading' => $heading ?? 'Ta oferta nie jest już dostępna',
    'description' => $description ?? 'Oferta została zakończona lub wycofana przez sklep. Aktualne oferty znajdziesz w sklepie.',
    'shopPrimary' => true,
])

@section('secondary_actions')
    <x-button variant="secondary" :href="route('catalog.search')">Szukaj w katalogu</x-button>
@endsection
