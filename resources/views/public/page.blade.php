@extends('layouts.public')

@section('title', $title.' | Aikwarium')
@section('description', $title.' | Aikwarium. Ta strona jest w przygotowaniu.')
@section('robots', 'noindex,follow')

@section('content')
    <div class="page-hero">
        <h1>{{ $title }}</h1>
        <p class="lead">Ta strona jest w przygotowaniu. Wróć tu wkrótce.</p>
        <p><a href="{{ route('home') }}">Wróć na stronę główną</a></p>
    </div>
    @if ($cookies !== [])
        <section aria-labelledby="availability-privacy-title" class="mb-6 max-w-4xl">
            <x-card>
                <h2 id="availability-privacy-title">Miasto i obserwowane rekordy</h2>
                <p>Pole „miasto” w koncie jest opcjonalne. Używamy go, aby pokazywać oferty z okolicy i wysyłać powiadomienia o dostępności w pobliskich sklepach. Statystyki popytu pokazujemy wyłącznie zbiorczo, po osiągnięciu minimalnej liczby obserwujących.</p>
                <p>Miasto możesz w każdej chwili zmienić lub usunąć w sekcji „Moje konto”. Eksport i usunięcie konta obejmują miasto, obserwacje i preferencje powiadomień. E-maile możesz wyłączyć, a obserwacje zakończyć w ustawieniach konta.</p>
            </x-card>
        </section>
        <section aria-labelledby="cookies-title" class="max-w-4xl">
            <x-card>
                <h2 id="cookies-title">Ciasteczka</h2>
                <p>Używamy ciasteczek niezbędnych do działania serwisu oraz, wyłącznie po wyrażeniu zgody, ciasteczek personalizacji i marketingu. Wybór możesz w każdej chwili zmienić przez link „Ustawienia ciasteczek” w stopce; cofnięcie zgody na personalizację usuwa zapisane ciasteczka personalizacji.</p>
                <div class="table-scroll">
                    <table class="w-full text-left text-sm sm:text-base">
                        <thead class="border-b border-line">
                            <tr>
                                <th scope="col" class="pb-2 pr-2">Nazwa</th>
                                <th scope="col" class="pb-2 pr-2">Kategoria</th>
                                <th scope="col" class="pb-2 pr-2">Cel</th>
                                <th scope="col" class="pb-2">Czas</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line align-top">
                            @foreach ($cookies as [$name, $category, $purpose, $duration])
                                <tr>
                                    <th scope="row" class="py-3 pr-2 font-medium [overflow-wrap:anywhere]">{{ $name }}</th>
                                    <td class="py-3 pr-2 whitespace-nowrap">{{ $category }}</td>
                                    <td class="py-3 pr-2">{{ $purpose }}</td>
                                    <td class="py-3 whitespace-nowrap">{{ $duration }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-4 mb-0">Po wyrażeniu zgody marketingowej serwis może wyświetlać reklamy partnerów zewnętrznych na stronach publicznych (nigdy w koszyku, zamówieniach, płatnościach, na stronach prywatnych ani w panelach).</p>
            </x-card>
        </section>
    @endif
@endsection
