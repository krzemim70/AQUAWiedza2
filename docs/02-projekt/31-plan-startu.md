# Plan startu: żeby strona i aplikacja nie odstraszały

Ustalenia właściciela z 09.12.2026. Każdy punkt to osobny pakiet pracy; kolejność w sekcji 3.

## 1. Ustalenia

1. **Poziomy dostępu: Gość, Free, Pro.** Gość widzi wartość od razu, ale bez zapisu i historii. Pro musi dawać wyraźnie więcej niż Free (przyjęta tabela w sekcji 2).
2. **Żadnych pustych list.** Gdy w okolicy nie ma ofert, pokazujemy oferty z wysyłką. Gdy nie ma żadnych, przycisk „Powiadom mnie, gdy pojawi się sklep w moim mieście” (zapis miasta i zgody na powiadomienie, wysyłka po aktywacji pierwszego sklepu w promieniu 30 km).
3. **Szybki pierwszy krok.** Dodanie akwarium w 3 polach (litry, typ, nazwa), reszta później. Pierwsza korzyść w mniej niż minutę: dobór obsady albo pierwsze przypomnienie.
4. **Powiadomienia z umiarem.** Prośba o zgodę dopiero przy ustawianiu przypomnienia. Cisza nocna (domyślnie 22:00 do 8:00) i dzienny limit, oba w ustawieniach admina i użytkownika.
5. **Zdjęcia ofert.** Oferta bez zdjęcia sklepu pokazuje zdjęcie gatunku lub produktu z bazy wiedzy. Gdy nie ma żadnego, oferta nie trafia do sekcji na stronie głównej (w katalogu zostaje).
6. **Zakres pierwszej wersji aplikacji:** akwarium, pomiary, przypomnienia, skaner zapasów. Asystent głosowy powstaje równolegle i wchodzi, gdy będzie gotowy, bo jest jednym z głównych powodów zakupu Pro. Zoomni rozwija się jako osobny projekt i startuje, gdy będzie gotowe.
7. **Pro bez pułapek.** Okres próbny bez karty, rezygnacja jednym przyciskiem, po końcu okresu dane zostają (tylko do odczytu ponad limit Free).
8. **Zaufanie przy zakupie.** Przy ofercie „dostawa od X zł” liczone dla najtańszej metody sklepu. Dane sklepu (firma, NIP, adres) i zasady zwrotów widoczne przy ofercie. Opinie tylko po odbiorze.
9. **Telemetria od startu.** Pomiar lejka (wejście, rejestracja, dodanie akwarium, pierwszy pomiar, pierwszy zakup, zakup Pro) na stronie i w aplikacji, tylko po zgodzie na statystyki. Do tego zbieranie błędów bez danych osobowych.
10. **Pokrycie bazy wiedzy.** Audyt kompletności danych dla popularnych gatunków i produktów, potem uzupełnianie od największych braków.
11. **Akwarystyka morska.** Do decyzji po sprawdzeniu wielkości rynku (sekcja 4).

## 2. Poziomy dostępu (przyjęte 10.12.2026)

| Funkcja | Gość (bez konta) | Free | Pro |
|---|---|---|---|
| Dobór obsady i ranking gatunków | tak, bez zapisu | tak | tak |
| Kalkulatory | tak | tak | tak |
| Akwaria | 1, tylko w urządzeniu | 1, zapisane na koncie | bez limitu |
| Pomiary | ostatni pomiar | historia 30 dni | pełna historia i trendy |
| Przypomnienia | nie | 3 stałe | bez limitu i sugestie z pomiarów |
| Prognoza końca zapasu (skaner) | skan i podgląd produktu | 5 pozycji | bez limitu, propozycje zamówień |
| Asystent (pytania tekstem i głosem) | nie | 3 pytania dziennie | bez limitu |
| Eksport i kopia danych | nie | tak | tak |

Wszystkie limity Free oraz długość jednorazowego okresu próbnego Pro bez karty (domyślnie 14 dni) są wersjonowanymi ustawieniami admina (`SettingKey`), a nie stałymi w kodzie. Po zakończeniu lub rezygnacji z okresu próbnego dane użytkownika zostają zachowane, a pozycje przekraczające limit Free przechodzą w tryb tylko do odczytu (z możliwością podglądu, eksportu, usunięcia, anulowania lub archiwizacji).

## 3. Kolejność pakietów

1. Puste listy i „Powiadom mnie” na stronie głównej oraz w sklepie (razem z LOK1, bo dotyczy tej samej sekcji „W okolicy”).
2. Zdjęcia ofert z bazy wiedzy, „dostawa od X zł”, dane sklepu i zwroty przy ofercie.
3. Telemetria: własna tabela zdarzeń i panel lejka w adminie, bez zewnętrznych usług (dane zostają u nas, prostsza zgodność z RODO). Baner zgód ma dziś kategorie personalizacji i marketingu, więc dochodzi trzecia: statystyki (nowa wersja zgód). Aplikacja wysyła zdarzenia przez API v1.
4. Szybkie dodawanie akwarium (3 pola) na stronie i w aplikacji.
5. Audyt bazy wiedzy (raport braków), potem plan uzupełnień.
6. Aplikacja, pakiet 1 (logowanie, konto, nawigacja) z trybem gościa; potem pakiety 3 i 4 (akwarium, pomiary, skaner); asystent równolegle.
7. Okres próbny Pro bez karty i zasady po jego końcu.
8. Powiadomienia: zgoda w kontekście, cisza nocna, limit dzienny.

## 4. Do sprawdzenia

- Licencja zdjęć JJPhoto.dk (189 zdjęć w katalogu, 450 na 300 px) przed publicznym startem.
- Wielkość rynku akwarystyki morskiej w Polsce i koszt rozszerzenia bazy wiedzy (inne parametry wody: zasolenie, KH, Ca, Mg; koralowce i CITES).

## 5. Audyt bazy wiedzy (09.12.2026, baza deweloperska)

- Rekordy: fauna 200 (189 ryb, 6 skorupiaków, 5 ślimaków), flora 194, sprzęt 108, pielęgnacja 110.
- Pasma tekstowe, z których korzysta silnik doboru (pH, temperatura, wielkość, akwarium, temperament, strefa), są kompletne dla wszystkich gatunków.
- Zweryfikowane zakresy liczbowe ze źródłem (tabela specyfikacji): 0 rekordów. Brak też GH i KH, minimalnego litrażu w litrach, wielkości w cm, minimalnej grupy i diety.
- Zdjęcia: 190 z 200 gatunków fauny; flora, sprzęt i pielęgnacja nie mają zdjęć w katalogu.
- Produkty do prognozy zapasu: brak EAN, wielkości opakowania i dawkowania w katalogu; prognoza działa dziś tylko z danych wpisanych ręcznie przez użytkownika.
- Popularność: brak realnego sygnału (oferty w bazie deweloperskiej to dane testowe).

Specyfikacje fauny obsługują pola litrażu minimalnego, wielkości, minimalnej grupy i diety. Import CSV zapisuje je jako szkice wymagające uzupełnienia cytatu i weryfikacji; edytor w `/admin` umożliwia tworzenie i edycję rekordów, wgrywanie zdjęć z wymogiem licencji do publikacji oraz przegląd kolejki `/admin/do-weryfikacji`. Doradca i API v1 pokazują nowe pola wyłącznie po weryfikacji (brak = „brak danych”); samo wdrożenie edytora nie uzupełnia jeszcze danych z audytu.

Kolejność uzupełnień: zakresy liczbowe ze źródłem dla najpopularniejszych gatunków, potem litraż, grupa i dieta; EAN, opakowanie i dawkowanie dla karm, nawozów, uzdatniaczy i testów; zdjęcia brakujących gatunków; flora (GH, KH, światło, CO2). Lista najpopularniejszych gatunków z zewnętrznego źródła, dopóki nie zbierzemy własnych danych.
