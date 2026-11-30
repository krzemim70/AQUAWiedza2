# Oferty „Na stanie” i „Do potwierdzenia” (stan na 01.12.2026)

Decyzja właściciela: zakup oferty „Na stanie” działa jak na dużych platformach sprzedażowych — oferta jest wiążąca, klient płaci od razu, sklep odpowiada za wydanie towaru. Pewność stanu zapewnia system magazynowy Aikwarium („Sklep i Magazyn”, `21-system-dla-sklepow.md`) albo integracja z systemem sklepu. Dokument jest punktem odniesienia; parametry liczbowe są wersjonowanymi ustawieniami w panelu admina i mogą się zmieniać bez zmiany kodu.

## 1. Rodzaje ofert

| | Na stanie | Do potwierdzenia |
|---|---|---|
| Źródło stanu | magazyn „Sklep i Magazyn” albo integracja (API, wtyczka) z synchronizacją nie starszą niż próg świeżości | ręczna oferta, import CSV, cennik bez stanu |
| Zakup | „Kup i zapłać” od razu (płatność online, `24-platnosci-online.md`) | rezerwacja; płatność online po potwierdzeniu przez sklep albo przy odbiorze (jeśli sklep dopuszcza) |
| Rezerwacja stanu | natychmiast przy złożeniu zamówienia (zmniejsza stan w magazynie sklepu) | po potwierdzeniu przez sklep |
| Anulowanie przez sklep | automatyczny pełny zwrot; liczy się do wskaźnika anulowań | odrzucenie bez kary (sklep tylko potwierdza dostępność) |
| Prezentacja | oznaczenie „Na stanie — odbiór …”, wyżej w wynikach i w kreatorze | oznaczenie „Dostępność do potwierdzenia” |

Oferta traci status „Na stanie” automatycznie, gdy stan nie był synchronizowany dłużej niż próg świeżości albo gdy sklep przekroczy próg anulowań (wtedy do czasu przeglądu jest „Do potwierdzenia”).

## 2. Ustawienia (panel admina, do modyfikacji)

- próg świeżości stanu z integracji (propozycja startowa: 15 min),
- domyślny moment płatności dla ofert „Do potwierdzenia” (`after_confirm`),
- wypłata dla sklepu: cykl operatora albo wstrzymanie do wydania towaru,
- termin odbioru zamówienia opłaconego (godziny),
- okno i próg wskaźnika anulowań (propozycja: 30 dni, 5% zamówień „Na stanie”, minimum 10 zamówień),
- czy sklep może wyłączyć płatność przy odbiorze.

## 3. Odpowiedzialność sklepu

- Oferta „Na stanie” jest wiążąca; sklep wydaje towar w terminie odbioru.
- Anulowanie zamówienia „Na stanie” wymaga podania powodu; klient dostaje automatyczny zwrot i powiadomienie.
- Wskaźnik anulowań jest widoczny dla sklepu w panelu; po przekroczeniu progu sklep traci możliwość oznaczania ofert „Na stanie” do ręcznego przeglądu przez operatora.
- Żywe zwierzęta: zgon lub choroba po zakupie, przed wydaniem, to uzasadnione anulowanie (rejestr strat w magazynie), ale nadal liczy się do wskaźnika; regulamin opisuje to wprost.

Zasady i tryb odwołania od ograniczeń muszą być opisane w Regulaminie dla Sklepów (P2B) — do weryfikacji prawnika.

## 4. Integracje dla sklepów z własnym systemem

- Publiczne API sklepu (token sklepu): aktualizacja stanów i cen, pobieranie zamówień, potwierdzenie wydania, anulowanie z powodem; webhook o nowym zamówieniu.
- Gotowe połączenia z popularnymi systemami sprzedaży (kolejność po rozmowach ze sklepami): programy magazynowo-sprzedażowe i sklepy internetowe.
- Import CSV pozostaje, ale daje wyłącznie oferty „Do potwierdzenia”.

## 5. Kolejność wdrożenia

Płatności online (`24-platnosci-online.md`) i „Sklep i Magazyn” (`21-system-dla-sklepow.md`) stanowią jeden tor: najpierw magazyn spięty z ofertami i rezerwacją stanu, potem płatność od razu dla ofert „Na stanie”, następnie API integracji. Pozostałe pakiety panelu admina idą równolegle.
