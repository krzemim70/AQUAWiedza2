@extends('layouts.public')

@section('title', $title.' | Aikwarium')
@if (($page ?? null) === 'zasady-plasowania')
    @section('description', 'Zasady plasowania ofert, kolejności wyników oraz oznaczania ofert promowanych w Aikwarium.')
@else
    @section('description', $title.' | Aikwarium. Ta strona jest w przygotowaniu.')
    @section('robots', 'noindex,follow')
@endif

@section('content')
    @if (($page ?? null) === 'zasady-plasowania')
        <div class="page-hero">
            <h1>{{ $title }}</h1>
            <p class="lead">Poniżej opisujemy główne parametry wpływające na kolejność ofert w katalogu oraz zasady oznaczania ofert „Promowane”.</p>
        </div>

        <div class="max-w-4xl space-y-6">
            <section aria-labelledby="ranking-default-title">
                <x-card>
                    <h2 id="ranking-default-title">Kolejność zwykłych ofert w sklepie i na karcie produktu</h2>
                    <p>Domyślna kolejność ofert w katalogu sklepu, wyszukiwarce, promocjach oraz na karcie produktu zależy wyłącznie od obiektywnych kryteriów oferty: najpierw wyświetlamy oferty ze statusem „Na stanie”, a następnie sortujemy je według ceny efektywnej rosnąco.</p>
                    <p class="mb-0">Na listach możesz samodzielnie zmienić kolejność na sortowanie po cenie rosnąco, po cenie malejąco lub od najnowszych ofert.</p>
                </x-card>
            </section>

            <section aria-labelledby="ranking-featured-title">
                <x-card>
                    <h2 id="ranking-featured-title">Oferty oznaczone etykietą „Promowane”</h2>
                    <p>Oferty z etykietą „Promowane” pojawiają się wyłącznie w wydzielonych blokach na stronie głównej, na pierwszej stronie działu w sklepie oraz w osobnym bloku na stronie produktu. O ich wyborze decyduje aktywny okres wyróżnienia, priorytet nadany w panelu administratora oraz dostępność dostawy.</p>
                    <p>Wyróżnione oferty dzielimy na dwie grupy: „Z dostawą do Ciebie” (oferty z wysyłką kurierską albo dowozem lokalnym obejmującym miasto zapisane na koncie) oraz „Ze sklepów w okolicy” (oferty bez wysyłki kurierskiej, na przykład żywe zwierzęta i rośliny, ze sklepów w mieście konta lub w promieniu określonym w ustawieniach serwisu; bez wpisanego miasta pokazujemy oferty z całej Polski).</p>
                    <p class="mb-0">W okresie pilota wyróżnienia „Promowane” nadaje wyłącznie administrator serwisu bez pobierania opłat od sklepów. Jeśli w przyszłości zostaną uruchomione płatne pakiety wyróżnień dla sklepów, będą one jawnie oznaczone tą samą etykietą i opisane na tej stronie.</p>
                </x-card>
            </section>

            <section aria-labelledby="ranking-independence-title">
                <x-card>
                    <h2 id="ranking-independence-title">Niezależność Doradcy i bazy wiedzy</h2>
                    <p>Wyróżnienie „Promowane” nie ma żadnego wpływu na wyniki Doradcy akwarystycznego, zgodność obsady, sekcje „Podobne” oraz „Przyda się” na stronie produktu ani na ceny ofert. Dobór w Doradcy i sekcjach produktowych opiera się wyłącznie na danych z bazy wiedzy i pokazuje podstawę dopasowania w sekcji „Dlaczego?”.</p>
                    <p class="mb-0">Etykieta „Promocja” oznacza obniżkę ceny oferty z obowiązkową informacją o najniższej cenie z ostatnich 30 dni przed obniżką (albo od rozpoczęcia sprzedaży) i jest niezależna od wyróżnienia „Promowane”.</p>
                </x-card>
            </section>
        </div>
    @else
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
            <section aria-labelledby="statistics-privacy-title" class="mb-6 max-w-4xl">
                <x-card>
                    <h2 id="statistics-privacy-title">Statystyki i pomiar lejka</h2>
                    <p>Wyłącznie po wyrażeniu dobrowolnej zgody na kategorię „Statystyki” (domyślnie wyłączoną) rejestrujemy podstawowe zdarzenia korzystania z serwisu i aplikacji mobilnej (wejście, użycie Doradcy, rejestracja, pierwszy zbiornik i pomiar, przegląd oferty, koszyk i zamówienie) we własnej bazie Aikwarium, bez przekazywania danych podmiotom zewnętrznym.</p>
                    <p>Zapisujemy wyłącznie nazwy zdarzeń i podstawowe właściwości z zamkniętej listy, powiązane z losowym identyfikatorem sesji w ciasteczku pierwszej strony lub identyfikatorem instalacji w aplikacji. Nie zapisujemy adresu IP, pełnego nagłówka przeglądarki, adresu e-mail ani treści wpisów. Przy usunięciu konta powiązanie zdarzeń z kontem jest odpinane.</p>
                    <p class="mb-0">Zdarzenia statystyczne starsze niż {{ $analyticsRetentionMonths ?? 13 }} miesięcy są automatycznie usuwane. Zgodę możesz w każdej chwili cofnąć w linku „Ustawienia ciasteczek” w stopce lub w ustawieniach aplikacji.</p>
                </x-card>
            </section>
            <section aria-labelledby="cookies-title" class="max-w-4xl">
                <x-card>
                    <h2 id="cookies-title">Ciasteczka</h2>
                    <p>Używamy ciasteczek niezbędnych do działania serwisu oraz, wyłącznie po wyrażeniu zgody, ciasteczek personalizacji, statystyk i marketingu. Wybór możesz w każdej chwili zmienić przez link „Ustawienia ciasteczek” w stopce; cofnięcie zgody na personalizację lub statystyki usuwa zapisane ciasteczka tej kategorii.</p>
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
    @endif
@endsection
