# Kreator akwarium od pierwszego kadru do odbioru w sklepie

**Projekt doświadczenia.** Osoba planująca pierwsze akwarium otwiera gotową aranżację, przesuwa korzeń i od razu widzi, ile miejsca odsłoniła z przodu. Może na tym poprzestać, wrócić jutro albo sprawdzić, które elementy kupi w swoim mieście. Przez cały ten czas pracuje na jednym szkicu. Obraz, porównanie z katalogiem i lista zakupów opisują te same wybrane pozycje.

W tej kopii `resources/views/creator/` prowadzi przez sześć kroków. Są już szkic lokalny, ilości, porównania z dowodami, wybór miasta, oferty, koszyk i zapis planu. Nowe są sposób wejścia przez aranżację, scena i jej tryby oglądania. Kreator pozostaje pod `/kreator-akwarium`, obok prostego planu i szybkiego doboru. Podstawą są [architektura fotograficzna, §2 i §6](19-kreator-fotorealistyczny.md), [decyzje o kreatorze, §8](15-kreator-akwarium.md), [decyzje o zakupach, §8](16-zakupy-i-platnosci.md) oraz [reguły porównań, §14.4](12-nowe-funkcje.md). Z projektu 18 korzystamy w zakresie interakcji. Jego wersja jest dostępna w historii Git pod `13c0b0f:docs/02-projekt/18-kreator-interaktywny.md`.

## 1. Pierwsze dziesięć sekund i powrót do szkicu

| Moment | Co widzi i robi osoba przy pierwszej wizycie |
|---|---|
| 0–2 s | Duży fotograficzny kadr **tej samej** kompozycji, którą zaraz można edytować. Widać całe szkło, linię dna i pojedynczy korzeń na jasnym piasku. Pod kadrem nazwa „Korzeń na piasku”, wymiary, „Ułóż po swojemu” i drugie wejście „Puste akwarium”. Bez wyboru miasta i rejestracji. |
| 2–5 s | Po „Ułóż po swojemu” kadr przechodzi w scenę z tej samej kamery, bez przelotu. Pod szkłem pojawia się „Przestaw korzeń” obok „Dodaj element”. Dotknięcie korzenia zaznacza go również na liście. Na słabszym łączu lista i kontrolki stają się dostępne po pobraniu danych, niezależnie od ładowania 3D. |
| 5–10 s | Użytkownik przesuwa korzeń lub naciska „W lewo”. Widzi prześwit między korzeniem a rośliną, a przycisk „Cofnij” staje się dostępny. To pierwsza ukończona edycja. Komunikat „Zapisano na tym urządzeniu” pojawia się dopiero po zapisie. |
| Kolejne minuty | „Dodaj” → wybór z nazwą i zdjęciem → zmiana w scenie → inspektor z ilością, pozycją i danymi. „Podziwiaj” chowa narzędzia. Z kadru można wrócić do edycji, udostępnić go lub wybrać **„Zrealizuj to akwarium”**. Otwarcie listy zakupów jest odwracalne. |

**Aranżacje startowe.** Na pilot proponujemy „Korzeń na piasku” z otwartym pierwszym planem i „Kamienną wyspę” z roślinami skupionymi po jednej stronie. Karta pokazuje dokładnie zapisany układ, wymiary, skład i pozycje wyłącznie dekoracyjne. Podpis „Przykładowa aranżacja do edycji” pozostaje przy wyborze. Skład i liczebność to wybór autora kompozycji. Użytkownik może usunąć całą obsadę. Presety zatwierdza redakcja w wersjonowanych ustawieniach po sprawdzeniu identyfikatorów, źródeł zdjęć i porównań dla bieżącej partii. Gdy zatwierdzonych presetów brak, otwiera się puste szkło z „Dodaj pierwszy element”.

**Powrót.** Własny szkic otwiera się przed galerią. Preset i link od znajomego najpierw otwierają podgląd w pamięci. Przy istniejącym szkicu dopiero „Zastąp mój szkic” zapisuje nową wersję, a „Wróć do mojego” odtwarza poprzednią. Po zmianie partii pozycja wycofana zachowuje nazwę lub ID i ilość z oznaczeniem „Spoza aktualnego katalogu”. Można ją usunąć. Przy błędzie lokalnego zapisu użytkownik widzi „Szkic tylko w tej karcie” i ma możliwość zapisania planu na koncie.

## 2. Studio na komputerze i telefonie

| Ekran | Komputer | Telefon |
|---|---|---|
| Budowanie | Od 1200 px scena zajmuje ok. ⅔ szerokości przy zamkniętym panelu porównań. Lewy panel mieści wyszukiwarkę, zwijane filtry i dwie kolumny zdjęć. W jednym górnym rzędzie nazwa i wymiary, kamera, cofanie, zapis. Panel porównań otwiera się na żądanie. Przy mniejszej szerokości zajmuje miejsce biblioteki. | Scena 16:10 na pełną szerokość. Poniżej pięć zakładek „Dodaj”, „Scena”, „Porównaj”, „Zakupy”, „Zapisz”. Na 320 px lista kart w jednej kolumnie, od 360 px w dwóch. Po otwarciu klawiatury zdjęcie ustępuje miejsca polu i wynikom. Przesunięcie palcem po tle przewija stronę. |
| Edycja elementu | Wybór na scenie lub na liście otwiera ten sam pasek pod szkłem. Ilość, przesunięcie, głębokość i usunięcie są dostępne bez przeciągania. „Przód”, „Perspektywa” i „Plan z góry” zachowują zaznaczenie. Jedno puszczenie obiektu to jedna operacja cofania. | Dotknięcie nazwy w „Scena” otwiera inspektor. Strzałki i wybór „Przód / Środek / Tło” działają jednym palcem. Techniczne położenie w głąb zbiornika jest niezależne od katalogowej strefy pływania. Po zamknięciu inspektora fokus wraca do elementu. |
| Podziwianie i udostępnienie | Całe szkło na matowym tle, naturalna barwa zdjęć, delikatny cień pod skałą, bez ramek wewnątrz ramek. Pod kadrem nazwa, światło, czas, pauza, „Udostępnij” i „Zrealizuj to akwarium”. „Wróć do edycji” przywraca kamerę i zaznaczenie. | Ten sam kadr mieści się w pionie, bez wymuszania obrotu urządzenia. Kontrolki pod zdjęciem. Wybór sposobu udostępnienia w zamykanej szufladzie. Informacja o brakach danych pozostaje przy kadrze także przy schowanych narzędziach. |
| Realizacja | Lista pozycji i ofert zajmuje miejsce biblioteki i dużej sceny. Obok mała fotografia własnego układu, liczby sztuk i powrót do edycji. | Najpierw miasto, potem rozwijane placówki z wariantami, ilościami i sumą. Powrót zachowuje pozycję przewijania. Panel „Zakupy” pozostaje dostępny także przy niedziałającym 3D. |

Bez aktywnej partii pokazujemy „Katalog w przygotowaniu”. Błąd pobrania daje „Ponów”, bez kasowania szkicu. Po utracie WebGL użytkownik zachowuje listę elementów, sterowanie pozycją, porównania i zakupy. Ostatni dostępny kadr ma podpis „Ostatni kadr”. Po kolejnej edycji aktualny skład można odczytać z listy. Bez JavaScriptu pozostaje istniejące wejście do `/dobor`.

**Dostępność.** Każda akcja na scenie ma nazwany odpowiednik w HTML. Kolejność fokusu prowadzi od sceny do inspektora i porównań. Escape zamyka okno, a fokus wraca do przycisku otwierającego. Cel dotykowy ma co najmniej 44 × 44 px. Tekst zwykły ma kontrast co najmniej 4,5:1, obrysy aktywnych kontrolek i fokus co najmniej 3:1. Przy 320 px i powiększeniu żaden przyklejony pasek nie zasłania aktywnego pola. Czytnik ogłasza zakończoną edycję i nową uwagę po jednym razie. „Wstrzymaj ruch” jest stale dostępne. Przy `prefers-reduced-motion` pierwsza klatka jest nieruchoma, zmiana kamery, dnia i czasu następuje natychmiast. [WCAG 2.2, w tym 2.2.2, 2.4.11 i 2.5.7](https://www.w3.org/TR/WCAG22/).

## 3. Co dzieje się w wodzie

Three.js wyświetla szkło, wodę, fotografowane materiały dna i bryły `.glb`. Ryby i rośliny mają wycięte karty fotograficzne z przezroczystymi płetwami i liśćmi. Światło, kamera oraz ugięcie karty służą prezentacji istniejących zasobów. Wszystkie widoki, miniatury i eksport podlegają temu samemu rejestrowi pochodzenia. Grafiki SVG, proceduralne zastępniki i wspólna sylwetka podszywająca się pod gatunek są wykluczone.

| Zjawisko | Zachowanie w scenie | Gdy brakuje podstawy |
|---|---|---|
| Strefa ryby | Po dodaniu karta porusza się w strefie zapisanej w `zone`. Inspektor pokazuje jej etykietę i „Dlaczego?”. | Karta pozostaje przy wybranym miejscu, z neutralnym ruchem prezentacyjnym. „Strefa pływania — brak danych”. Zachowanie ślimaka lub krewetki wymaga danych właściwych dla tego rekordu. |
| Ławica i tempo | Potwierdzona ławicowość pozwala wspólnie prowadzić wybrane osobniki tego gatunku. Tempo właściwe gatunkowi wymaga osobnego zweryfikowanego pola. Wspólny ruch obejmuje dokładnie liczbę wybraną przez użytkownika. | Niezależne karty, jednakowy spokojny ruch prezentacyjny lub pauza. „Ławicowość — brak danych” i „Tempo — brak danych” odczytuje się osobno. Temperament, nazwa rodziny i liczba kupowanych sztuk nie wyznaczają żadnej z tych cech. |
| Rośliny | Kliknięcie osadza kępę na planie wskazanym przez `plantZone`, jeśli pole jednoznacznie mapuje się na plan. Użytkownik może ją przestawić. Lekkie ugięcie tej samej fotografii to ruch ekspozycyjny. | Przy pustej strefie użytkownik wybiera położenie. Wielkość katalogowa i `co2` pozostają opisem. Włączenie lampy czy dodanie dyfuzora nie zmienia wysokości ani gęstości roślin. |
| Dzień / Noc | Ręczny przełącznik zmienia oświetlenie prezentacji, odbicia w szkle i ekspozycję kart. Nazwy i liczby pozostają czytelne także nocą. | Domyślnie oba kadry mają identyczną obsadę i aktywność. Biologia nocna, temperatura, tlen i harmonogram świecenia nie wynikają ze ściemnienia sceny. |
| Dziś / Za 3 miesiące / Za rok | „Dziś” odtwarza wyjściowy układ. Dla każdej ryby lub rośliny osobno sprawdzamy cechę mierzoną, wielkość i stadium początkowe, okres, warunki oraz źródło wzrostu. Zmiana skali wymaga również wymiarów sceny. Panel podaje przybliżony wymiar lub udokumentowany przedział i pozwala obejrzeć jego oba krańce. | Brak choćby jednego wymaganego wejścia, sprzeczność źródeł lub okres poza zakresem → ten sam rozmiar i tekst „Wzrost za rok — brak danych. Wielkość na podglądzie bez zmian”. Dorosły rozmiar ani określenie „szybki wzrost” nie wystarczają do wyliczenia daty. |

**Przykład podróży w czasie.** Jeżeli rekord rośliny ma zweryfikowany wymiar po trzech miesiącach dla podanego stanu początkowego i warunków szkicu, zmienia się tylko wysokość tej kępy. Obok niej ryba bez takich danych zachowuje skalę. Pod kadrem widać „Zmiana z danych dla 1 z 2 gatunków” i oba wiersze z podstawą lub powodem braku. Gdy roślina nie ma danych po roku, dla roku pokazujemy jej kadr wyjściowy z informacją o braku. Przy zerowym pokryciu przełącznik nadal wyjaśnia wynik. Powrót na „Dziś” odtwarza kompozycję dokładnie. Podgląd czasu nigdy nie zapisuje prognozy jako stanu faktycznego i nie zmienia zamawianych ilości.

**Zdarzenie po edycji.** Dodanie gatunku lub zmiana parametrów uruchamia istniejące `checkCompatibility`. Dla uwagi z `findings` przy zainteresowanych obiektach pojawia się jeden numer odsyłający do opisu pod sceną. Ten sam numer jest przy nazwach na liście. Kliknięcie odsłania tekst silnika, pola rekordu i dowód „Dlaczego?”. Przy `FN0001` i spornej wartości pH użytkownik widzi pasmo tabeli oraz cytat z opisu i „brak danych do porównania”. Liczniki „z danymi / brak danych” pochodzą z `rows`. Uwagi i rozbieżności dotyczące tego samego porównania nie mnożą znaczników. Cofnięcie edycji usuwa nieaktualny znacznik. Ruch kamerą nie wywołuje porównania. Różnica pasm nie wywołuje pościgu, choroby ani czerwonej wody. Etykieta temperamentu opisuje pojedynczy gatunek. Relacja pary pozostaje oznaczona „brak danych”.

**Gotowość do realizacji** to krótka lista spraw do załatwienia. „Wybrano 4 pozycje”, „Wybierz miasto”, „W tej placówce 2 z 4 pozycji w pełnej ilości”. Każdy wiersz prowadzi do konkretnej czynności. Puste kategorie są opcjonalne. Rezygnujemy z odznak za liczbę ryb, serii wizyt, odliczania do zakupu i procentowej „kondycji akwarium”. Nagrodą za edycję jest widoczna zmiana i własny kadr. Do listy zakupów można przejść także z niepełnym projektem.

## 4. Udostępnienie i odbiór

1. **„Udostępnij”** daje dwie możliwości. „Kopiuj link” przenosi wersję formatu i partii, profil zbiornika wraz z podanymi parametrami wody, publiczne identyfikatory rekordów i dekoracji, ilości, geometrię, rozmieszczenie, kamerę, światło i wybrany okres wraz z danymi początkowymi użytymi do podglądu wzrostu. Odbiorca otwiera podgląd pod `/kreator-akwarium?zestaw=…` i może ułożyć własną kopię. Link pomija nazwę prywatnego planu, konto, miasto, ceny i koszyk. Odczyt waliduje zakresy, ilości, dozwolone pola i wersję. Stara partia wymaga ponownego porównania. Błędny lub za długi zestaw ma komunikat i powrót do szkicu. Przy przekroczeniu rozmiaru linku autor może wysłać kadr.
2. **„Zapisz kadr PNG”** przygotowuje widoczną kompozycję w 1920 × 1080 z oznaczeniem „Projekt akwarium”, nazwą okresu i światła, informacją o poglądowej skali lub częściowym pokryciu danych oraz wymaganymi podpisami autorów. Przed wysłaniem widać podgląd. Systemowy arkusz udostępniania lub pobranie pliku działa bez konta. Gdy zdjęcie się nie wczytało, eksport wskazuje brak i pozwala ponowić próbę. Ostatniego kadru nie eksportujemy jako aktualnej aranżacji.
3. **„Zrealizuj to akwarium”** otwiera istniejącą listę czterech obszarów katalogu w ilościach ze szkicu. Osobno widać „Tylko w aranżacji” dla dekoracji bez rekordu sprzedażowego. Poglądowy korzeń nie staje się podobnym produktem. Gość wybiera miasto i widzi ceny, o ile pozwala na to przełącznik administracyjny. Jeżeli wymaga konta, wraca po logowaniu i zgodach do tej samej listy. Zapis planu jest osobną czynnością. Przy limicie szkiców użytkownik wybiera istniejący szkic do zastąpienia albo wraca do swoich planów.
4. **„Oferty w okolicy”.** `SplitShoppingList` grupuje oferty według placówki i porządkuje według pokrycia pozycji, pełnych ilości i szacunkowej sumy. Widać adres, wariant, cenę jednostkową, liczbę dostępną oraz sumę za możliwą do kupienia część. W przykładowym planie jest 6 sztuk, a placówka ma 4 po 12 zł. Wiersz pokazuje „Dostępne 4 z 6 · 48 zł”. Po świadomym „Dodaj do koszyka” odpowiedź serwera brzmi „Dodano 4. Brakuje 2”. Na scenie nadal jest 6. Przy stanie zero pozycja zostaje na liście braków, z opcją obserwacji po zalogowaniu. Zmiana miasta, składu, ceny lub stanu wymaga aktualnego wyniku przed rezerwacją. Awaria usługi daje „Nie udało się sprawdzić ofert” i „Ponów”.
5. **Rezerwacja.** W koszyku widać sprzedawcę, placówkę, wybrane ilości i kwotę płatną przy odbiorze. „Zarezerwuj z odbiorem” tworzy rezerwację do decyzji sklepu. Sklepy potwierdzają ją niezależnie. Jeżeli sklep może odłożyć mniej, klient widzi poprzednią i proponowaną ilość, powód, nową kwotę i termin odpowiedzi. Sam akceptuje zmianę lub rezygnuje. „Gotowe do odbioru” podaje adres, godziny i termin. Żywa fauna ma wyłącznie odbiór osobisty. Klient płaci w sklepie przy odbiorze. Potem może utworzyć akwarium z zapisanego planu. Przy częściowym odbiorze przed konwersją może skorygować skład planu do faktycznego zakupu. Karmy i preparaty służą tylko zakupom, nie zasilają zapasów. Odrzucenie lub wygaśnięcie rezerwacji pozostawia szkic do ponownego sprawdzenia ofert.

## 5. Dane, odpowiedzialność i kolejność produkcji zdjęć

| Obszar | Co ma dziś do dyspozycji kreator w tej kopii | Uzupełnienie do symulacji |
|---|---|---|
| Fauna | `ExportCreatorBundle` przekazuje m.in. `zone`, `kind`, `temperament`, pasmo `size`, pasma zbiornika, pH i temperatury, flagi niewiadomych i rozbieżności tabela–opis. | Osobne opcjonalne cechy ławicowości i tempa z warunkami zastosowania. Zweryfikowany wymiar odniesienia i profil wzrostu właściwy dla gatunku oraz stadium. W eksporcie dziś nie ma tych cech. |
| Flora | `plantZone`, `plantSize`, trudność, `co2`, typ i pasmo akwarium. Walidator specyfikacji flory nie przyjmuje atrybutów wzrostu. | Wysokość lub szerokość kępy mierzona od określonej podstawy, stadium, warunki i punkty pomiarowe dla danego okresu. Sam opis wielkości nie daje cm/miesiąc. Dla pH, temperatury, KH i GH roślin obecny ekran pokazuje „brak danych”. |
| Zbiornik i woda | `calculateVolume` obsługuje m.in. prostopadłościan i walec. Profil zawiera opcjonalne pasma pH i temperatury. | Zachować jednostki, źródło wejścia i zaokrąglenie silnika. Np. 80 × 35 × 40 cm / 1000 = 112 l brutto przy wypełnieniu do podanej wysokości. Przybliżenie netto wymaga jawnego odjęcia litrów. Samo pasmo nie daje wymiarów szkła. Skały, dzień/noc i upływ czasu nie wyliczają chemii wody. |
| Zdjęcia i bryły | Obecny pakiet ma `thumb` i `thumbIsTest`. Sama miniatura nie daje praw do wycięcia, pomiaru obiektu ani eksportu. | Rejestr z dokumentu 19 łączy plik z rekordem lub dekoracją, wersją, autorem, źródłem, licencją/zgodą, prawem do modyfikacji, publikacji i kadru, atrybucją oraz zatwierdzeniem. Do tego orientacja, punkt zakotwiczenia, skala fizyczna jeśli znana, wariant mobilny i waga pliku. |

Fakt biologiczny ma wartość lub przedział, jednostkę, zakres zastosowania, identyfikator rekordu i partii, źródło z cytatem oraz status weryfikacji. Dla wzrostu redakcja wskazuje również początek, okres i dozwolony sposób obliczenia. Pierwsze wydanie może korzystać wyłącznie z udokumentowanych punktów czasowych. Wzór dopuszczamy, gdy ma udokumentowaną podstawę, komplet wejść i opis założeń dostępny przez „Dlaczego?”. Brak lub rozbieżność zatrzymuje tylko zależne wyliczenie. To inwentaryzacja pól eksportu i walidacji, bez szacowania liczby gatunków z kompletem dowodów na produkcji.

**Jeden stan dla przeglądarki i przyszłej aplikacji mobilnej.** Plan przechowuje profil i pozycje z ilościami. Wersjonowane `scene_layout` z dokumentu 19 przechowuje geometrię i kotwice `x, z` w przedziale 0–1. Kilka kart danej ryby odwołuje się do jednej pozycji planu. Klatka ruchu nie jest zapisem pozycji ani transakcją. Widok czasu i światła to ustawienia prezentacji. Szkic sprzed dodania sceny zachowuje profil i wszystkie ilości. Otrzymuje domyślne położenia poglądowe.

Reguły, wynik porównań i przeliczenie wzrostu mają działać na wersjonowanych danych bez zależności od Blade, DOM i Three.js. Dla tych samych wejść klient i domena zwracają ten sam wynik z dowodem lub powodem braku. UI wyświetla wynik i przekazuje intencję edycji. Przy zapisie serwer weryfikuje rekordy i dostęp, a przy zakupie serwer sklepowy sprawdza aktualny stan. Zmiana kamery, czasu lub ręcznej pozycji nie modyfikuje oceny katalogowej.

**Kolejność zasobów.** Najpierw przygotowujemy dla jednego presetu neutralne tło fotograficzne, szkło, skan podłoża, korzeń lub skałę `.glb`, wycięte kępy i boczne ujęcia dokładnie tych gatunków, które znajdą się w scenie. Z tego samego układu powstaje lekki kadr wejściowy. Następnie drugi preset oraz ujęcia potrzebne w planie z góry. Dopiero potem kolejne gatunki, sprzęt i zdjęcia opakowań na listę zakupów. Test wizualny obejmuje prześwit płetw, obwódki masek, zgodność gatunku, cienie i powtarzalność podłoża. Bez zatwierdzonego zasobu karta pokazuje nazwę i „Zdjęcie w przygotowaniu”, a lista sceny informuje, której pozycji nie widać w kadrze.

## 6. Pakiety wdrożeniowe i odbiór

Numery w kolumnie zależności odnoszą się do §6 dokumentu 19. Pakiety rozszerzają tamte prace. Integracja przyjmuje jako punkt wyjścia sześciokrokowy kreator z tej kopii.

| Zakres i wykonawca | Zależność | Warunek odbioru |
|---|---|---|
| Scenariusz startowy i redakcja danych · projekt | Przed integracją, równolegle z 19/1 i 19/2 | Dla każdej pozycji pierwszego presetu istnieje karta z ID, planowanym ujęciem, informacją o dostępnych faktach i prawach. Osoba po raz pierwszy widząca ekran potrafi wskazać przedmiot edycji i drogę do pustego szkła. |
| Fakty, szkic i obliczenia · logika złożona | Kontrakt 19/2, bez czekania na renderer | Test na wspólnych danych porównuje wynik klienta i domeny dla zgodnych danych, braków oraz sprzecznego pH `FN0001` i temperatury `FN0165`. Osobne przypadki dla wzrostu obejmują 3 miesiące z danymi, rok bez danych, brak skali i niezgodne warunki. Stary szkic po odczycie zachowuje ilości. |
| Zdjęcia pilota i ich opis · produkcja wizualna i prace proste | Rejestr 19/2 → obróbka 19/3 | Każdy opublikowany plik ma zatwierdzone źródło, również w kadrze PNG. Próba importu bez praw do publikacji zatrzymuje plik. Zdjęcie testowe i brak karty gatunku dają czytelny stan zastępczy. |
| Budowanie i podziwianie · UI | Układ 19/1, scena 19/4, interakcje 19/5 oraz pierwszy komplet zdjęć | Pierwsza edycja, cofnięcie i ponowienie dają dokładnie oczekiwane pozycje z przodu i z góry. Scena z ruchem i w pauzie ma te same dowody. Można wykonać całą edycję z listy na 320 px. |
| Link, kadr i realizacja · UI oraz logika złożona przy zapisie i koszyku | Eksport 19/4 i integracja 19/5, działająca ścieżka rezerwacji z dokumentu 16 | Link na drugim urządzeniu odtwarza układ, ilości i okres, chroniąc wcześniejszy szkic. PNG uwzględnia brak danych i autorów. Test zakupu 4 z 6, zmiany stanu przed rezerwacją i korekty sklepu sprawdza ilości w koszyku, sklepie i szkicu. Gość przechodzi oba warianty dostępu do cen. |
| Kontrola końcowa · prace proste, przegląd UX i danych | Po integracji, razem z 19/6 | Przejście od presetu do odbioru na komputerze i telefonie. Test klawiatury, VoiceOver lub TalkBack, ograniczenia ruchu, utraty WebGL i błędu sieci. Audyt 11 stanów „brak danych” z 19/5 oraz nowych braków zachowania i wzrostu. Dla pakietów kodowych obowiązują projektowe testy i build. |

**Próba mobilna przed publikacją.** Poniższe wartości są proponowanymi progami odbioru, nie wynikiem pomiarów. Na fizycznym budżetowym Androidzie i iPhonie z Safari zapisać urządzenie, wersję przeglądarki i profil jakości. Trzy razy wykonać ten sam przebieg na ekranie 60 Hz. Przy pustej pamięci podręcznej, łączu 4 Mb/s i opóźnieniu 100 ms kadr otwarcia ma być widoczny do 2 s, a pierwsza edycja możliwa do 10 s. Osobno zmierzyć transfer do pierwszego kadru (cel ≤250 KB) i całej sesji z 10–15 widocznymi obiektami (≤3,8 MB po sieci, razem z bibliotekami i zdjęciami). Powrót do tego samego presetu wykorzystuje pamięć podręczną.

Przez 60 s obserwować ruch ryb między kępami, przesuwać obiekt i zmieniać kamerę. Cel to 60 FPS, z co najmniej 95% odstępów między klatkami do 17 ms po wczytaniu sceny. Najdroższe są nakładające się przezroczyste liście, odbicia szkła i wysoka rozdzielczość ekranu. Profil mobilny zaczyna z DPR ≤1,5 i poniżej 80 tys. trójkątów. Współdzieli tekstury powtarzanych kart, pobiera widoczne zasoby na żądanie i wstrzymuje rysowanie poza ekranem. Przy spadku płynności najpierw obniża rozdzielczość odbić i liczbę warstw liści. Jeżeli to nie wystarczy, udostępnia widok statyczny z pełną listą. Wynik statyczny raportujemy oddzielnie od pomiaru 60 FPS. Pełny kadr PNG powstaje wyłącznie na żądanie.

**Próba z osobami planującymi pierwsze akwarium.** Na pilotaż proponujemy pięć osób. Bez instruktażu każda ma przerobić aranżację, odczytać co zmieniło się po roku, przesłać kadr i sprawdzić koszt dostępnej części w swoim mieście. Zapisujemy czas do pierwszej własnej zmiany i miejsce porzucenia. Błędne uznanie braku danych za potwierdzenie zgodności lub kwoty częściowej za cenę całego projektu wymaga poprawy treści przed publikacją.

### Pomiary Chromium z 05.12.2026

Chrome 158.0.8127.108, Windows, renderowanie programowe SwiftShader. Lokalny serwer PHP bez kompresji HTTP i symulacji łącza, katalog testowy, wyczyszczona pamięć podręczna i pominięty service worker. Czasy od rozpoczęcia nawigacji. Pierwszy kadr mierzony przy zakończeniu pierwszego wywołania renderera, transfer według `transferSize` (dokument, zasoby i nagłówki). Liczba trójkątów pochodzi z ostatniego przebiegu renderera.

| Profil pustego zbiornika | Pierwszy bajt | Gotowość DOM | Pierwszy kadr | Transfer do kadru | Po wczytaniu materiałów | Trójkąty | DPR sceny |
|---|---:|---:|---:|---:|---:|---:|---:|
| Desktop 1200 × 680 | 306 ms | 789 ms | 2101 ms | 2 323 119 B | 2 852 876 B | 23 000 | 1 |
| Telefon 390 × 844, DPR urządzenia 3 | 299 ms | 845 ms | 2253 ms | 2 323 119 B | 2 852 876 B | 23 000 | 1,5 |

W obu profilach czas do pierwszego kadru i transfer do kadru przekroczyły proponowane cele. Zimne wczytanie szkicu z 12 znacznikami sadzenia przy 390 px zajęło 3002 ms do pierwszego kadru, 23 960 trójkątów i 2 852 876 B łącznie. Ten pomiar nie obejmował fotokart ani siatek dekoracji.

Licznik wywołań WebGL potwierdził zatrzymanie rysowania po przewinięciu sceny poza ekran i po zgłoszeniu ukrycia dokumentu. Wymuszenie odstępów co najmniej 105 ms dało widok statyczny i zachowało szkic. W Chrome sprawdzono ponowienie eksportu po błędzie kodowania i braku informacji o licencjach. W Edge sprawdzono otwarcie linku bez stanu, ochronę istniejącego szkicu, błędny oraz zbyt długi link i zachowanie szkicu bez WebGL. Przebiegi pomiarowe nie zgłosiły błędów konsoli.

### Odbiór na telefonach właściciela

Do wykonania po stronie właściciela na fizycznym budżetowym Androidzie i iPhonie z Safari, po trzy zimne przebiegi na urządzenie przy 4 Mb/s i 100 ms. Zapisać wersje przeglądarek, czas do pierwszego kadru i pierwszej edycji, transfer do kadru i całej sesji z 10–15 widocznymi obiektami, liczbę trójkątów oraz rozkład odstępów między klatkami z 60 s edycji. Odczyt VoiceOver albo TalkBack wymaga próby na urządzeniu. Pomiary z emulacji zapisano powyżej.

## 7. Pytania do właściciela

1. Który układ ma otwierać pilotaż po uwzględnieniu dostępnych zdjęć i praw do ich wycięcia oraz udostępnienia — „Korzeń na piasku” czy „Kamienna wyspa”?
2. Kto po stronie redakcji zatwierdzi dane o ruchu i wzroście oraz zgodność gotowego kadru z listą gatunków?
3. Czy w pierwszym presecie dopuszczamy element „Tylko w aranżacji”, czy każdy widoczny element ma odpowiadać pozycji katalogowej do wyszukania w sklepach?
4. W którym mieście i z którymi placówkami przejdziemy próbę rezerwacji, korekty ilości i odbioru?
5. Które dwa fizyczne telefony przyjmujemy do odbioru płynności i czasu pierwszej edycji?

## 8. Decyzje właściciela (30.11.2026)

1. Start od pustego zbiornika z piaskiem — użytkownik sam buduje akwarium, o jakim marzy. Gotowe aranżacje są opcjonalną inspiracją, nie domyślnym startem.
2. Dekoracje (skały, korzenie, ozdoby) są pozycjami katalogu, które docelowo da się kupić w sklepach; elementy „tylko w aranżacji” nie są celem.
3. Dane o wzroście i zachowaniu ryb oraz zgodność kadru zatwierdza specjalista Aikwarium (redakcja bazy wiedzy).
4. Brak jeszcze sklepów partnerskich — próbę rezerwacji, korekty i odbioru przechodzimy na sklepach testowych; pilotaż z prawdziwym sklepem po pozyskaniu pierwszego partnera.
5. Płynność i czas pierwszej edycji właściciel mierzy na własnych urządzeniach (kilka telefonów z różnymi systemami).

### Kontrakt importu fundamentów

Nowy szkic zaczyna się od piasku i pustej listy zakupów. W kroku „Sprzęt i dekoracje” można dodać dekorację z katalogu. Zapisany plan przechowuje jej ID i ilość. Konwersja do zbiornika przenosi obsadę i sprzęt, a dekoracje pozostają w planie i na liście zakupów.

Opcjonalny plik TSV `baza_dekoracje.txt.php` ma kolejno kolumny `id`, `rodzaj`, `produkt`. ID zaczyna się od `DK` i zawiera dalej wyłącznie cyfry. Dozwolone rodzaje to `Skały`, `Korzenie`, `Podłoża`, `Ozdoby`. Plik określa pełną listę dekoracji w partii. Sam nagłówek publikuje pustą listę. Paczka bez tego pliku zachowuje dekoracje poprzedniej partii. W panelu „Baza wiedzy” przycisk „Dodaj dekorację” publikuje nową partię z dodaną pozycją.

`php artisan kb:assets-import manifest.json` przyjmuje obiekt z listą `assets`. Jeden wpis dotyczy jednego pliku i zawiera pola opisane w tabeli.

| Pole | Wartość |
|---|---|
| `id`, `kind`, `path` | ID aktywnego rekordu, `alpha` dla WebP/KTX2 lub `glb` dla GLB oraz ścieżka pod `creator/` na lokalnym dysku `public`. |
| `scale_cm` | Opcjonalny dodatni wymiar odniesienia w centymetrach. Brak wartości oznacza brak danych o skali. |
| `licence`, `author`, `source` | `own_photo`, `manufacturer_consent`, `cc0` albo `cc_by_4`, podpis autora i wskazanie pochodzenia pliku lub udokumentowanej zgody. |
| `attribution_required` | Wartość logiczna. Przy `cc_by_4` podpis jest wymagany. |
| `verified`, `publication`, `modification`, `frame_export` | Redakcja potwierdza weryfikację oraz prawa do publikacji, opracowania i eksportu kadru wartością `true`. |

Import sprawdza cały manifest przed zapisem. Ponowny import tego samego ID i rodzaju aktualizuje wpis. Zmiana pliku lub podpisu zmienia wersję pakietu. Pole `assets` pakietu grupuje pliki według ID rekordu i rodzaju. Metadane są widoczne w szczegółach rekordu w panelu. Karta pokazuje zweryfikowaną miniaturę lub zatwierdzoną kartę alfa WebP z wymaganym podpisem. Gdy oba źródła są niedostępne, pokazuje „Zdjęcie w przygotowaniu”.

### Podgląd sceny 3D

Ustawienie „Kreator: scena 3D (podgląd)” domyślnie jest wyłączone. Włącza dodatkowy kadr na stronie kreatora. Jedna karta reprezentuje jedną wybraną pozycję, a lista podaje liczbę sztuk. Bez wymiarów zbiornik ma podpisane proporcje poglądowe. Niedostępny WebGL pozostawia aktualną listę ze zdjęciami i wymiarami.

Manifest przyjmuje również rodzaj `sand` dla fotografii powierzchni piasku w pliku WebP. Scena zaczyna od piasku Ground092A. Zatwierdzona tekstura z wybranej pozycji katalogowej zastępuje mapę barwy piasku. Wygląd dna można też przełączyć na żwir w bibliotece.

### Kontrakt faktów symulacji

Ustawienie `advisor.creator.simulation` domyślnie jest wyłączone. Udostępnia redakcję „Fakty symulacji” w Bazie wiedzy i pole `simulationFacts` w pakiecie kreatora. Specjalista używa istniejącego uprawnienia redakcji specyfikacji. Zapis zmienionej treści tworzy szkic i cofa akceptację. Zatwierdzenie i wycofanie są audytowane. Zatwierdzony fakt należy do jednej opublikowanej partii i wymaga referencji oraz cytatu. Rewizja opublikowanej treści zmienia wersję pakietu. Odpowiedź z projekcją faktów ma `Cache-Control: no-store`, aby ponowne pobranie uwzględniało wycofanie.

Publikacja pod blokadą pliku odświeża ustawienia, pobiera dane, zapisuje pełny JSON do pliku tymczasowego i atomowo przenosi go pod nazwę docelową. Stare wersje usuwa przed zwolnieniem blokady. Po odczycie pakietu z faktami serwer ponownie ustala aktualną wersję. Jeśli wersja się zmieniła, np. po wycofaniu faktu albo wyłączeniu symulacji, stary adres przekierowuje do aktualnego pliku. Zniknięcie pliku również powoduje ponowny wybór wersji. Źródło, cytat i wymagane stadium muszą zawierać treść po usunięciu białych znaków, w tym twardej spacji (U+00A0) i spacji typograficznej (U+2003).

Reguła `SimulatePlan` i funkcja `simulatePlan` przyjmują plan, okres (`today`, `threeMonths` lub `year`) oraz projekcję `simulationFacts`. Plan zawiera `batchId`, `items` (obszar, ID i ilość), jawne `conditions`, aktualne pomiary `observations` dla dojrzewania, `initial` według podmiotu (`tank` albo `obszar:ID`) oraz opcjonalne `scene_layout.tankGeometry`. Warunki i stan początkowy używają kluczy pisanych małymi literami oraz wartości tekstowych, logicznych albo liczbowych. Ograniczenia faktu dopuszczają także domknięty przedział `min`–`max`. Sprawdzane są wyłącznie fakty partii planu dla wybranego punktu czasu. Pominięte pole projekcji wyłącza obliczenie. Pusta lista oznacza włączoną funkcję z brakiem danych. Dla kluczy spoza słownika redakcja podaje polskie etykiety w polu `labels` faktu. Formularz pokazuje etykiety pól właściwe dla podmiotu, a „Dlaczego?” używa etykiet cytowanego faktu. Starsze fakty bez etykiety pokazują „Pole dodatkowe” wraz z identyfikatorem.

Jeżeli fakty z tej samej partii nadają wspólnemu kluczowi w `conditions` różne etykiety, kreator pomija pole w formularzu i traktuje ten warunek jako brak danych we wszystkich okresach.

| Cecha | Wynik i wymagania |
|---|---|
| `maturation` | Etap zbiornika. Wymaga początkowego stadium `stage` oraz pomiarów `ammonia_mg_l` i `nitrite_mg_l` z `observations`. Pozostałe warunki, w tym temperaturę, odczytuje z `conditions`. |
| `growth` | Udokumentowana wysokość flory w cm od miejsca osadzenia. Wymaga stadium `stage`, wysokości `size_cm` i wymiarów sceny. |
| `population` | Udokumentowana liczebność fauny w sztukach. Wymaga jawnego stanu początkowego `count` jako nieujemnej liczby całkowitej. Ilość z planu służy wyłącznie do wyboru pozycji. |
| `zone` | Opis strefy fauny lub flory ze źródła. |
| `schooling` | Opis stadności fauny ze źródła. |

Wynik dla każdej cechy zawiera jednostkę, wartość i dowód albo kod braku danych. Kody `noFact`, `initial`, `conditions`, `conflict` i `scale` rozróżniają brak faktu, stan początkowy, warunki, rozbieżność i skalę. Rozbieżność tabela–opis dla `ph` lub `temp_c` w `conditions` albo `initial` blokuje wynik cechy, gdy plan spełnia wszystkie wymagania danego faktu fauny. Różne wartości z kilku pasujących faktów wymagają uzgodnienia źródeł. Wynik podaje oba dowody. Reguła zwraca dane do prezentacji. Szkic i ilości zakupowe pozostają danymi wejściowymi. Przy włączonej symulacji boczny podgląd grupuje obsadę według wyniku strefy z tego samego okresu co scena. Edycja składu lub kotwic przełącza okres na „Dziś” przed zmianą.

W kadrze zakotwiczona ryba otrzymuje wysokość dla jednoznacznej strefy ze zweryfikowanego wyniku. Stadność ma własny opis i dowód. Przedział wysokości rośliny można obejrzeć od dolnej lub górnej granicy w znaczniku sadzenia, gdy zapisano wymiary akwarium. Kamera, światło i okres zapisują się w szkicu, a dane wejściowe symulacji i wybór krańca obowiązują w otwartym podglądzie. Wyczyszczenie szkicu usuwa je razem ze składem. Przy brakujących pomiarach dojrzewania i niezgodnym stadium opis wyniku wskazuje obie przyczyny.

### Zapis układu

Rozszerzoną aranżację udostępniają oba ustawienia `advisor.creator.extended` i `advisor.creator.stage3d`. Ustawienie `advisor.creator.scene_auto_anchors` ogranicza liczbę automatycznie rozmieszczanych sztuk. Ilości w planie i na liście zakupów pochodzą z `items`.

Szkic przeglądarkowy i zapisany plan przyjmują opcjonalne `scene_layout` w wersjach 1 i 2. Wersja 2 dodaje wybór tła z opcją bocznych szyb i wygląd dna. Starszy układ bez zapisu folii pokazuje przezroczyste szyby. Pole `tankGeometry` przechowuje tryb i kształt dna oraz wejścia użyte do ustalenia litrażu. Wymiary są w centymetrach, a odjęcie w litrach. W trybie pasma brak wymiarów oznacza proporcje poglądowe. `camera`, `light` i `period` przechowują wybór prezentacji. Każdy wpis `objects` ma `instanceId`, `area`, `catalogId`, znormalizowane położenie `x, z` i `rotationDeg`. Scena pobiera zdjęcia z rejestru zasobów.

Właściciel otwiera plan pod `/kreator-akwarium?plan=…`. Szkic przeglądarkowy przypisany do planu jest wczytywany przy zgodnej rewizji treści planu. Przy rozbieżności kreator pokazuje plan z konta i komunikat. Akcja wymagająca zastąpienia planu sprawdza podaną rewizję pod blokadą w tej samej transakcji, w której zastępuje pozycje i układ. Brak lub rozbieżność rewizji powoduje odpowiedź 409. Jeżeli inna karta zmieni lokalny szkic przed zapisem, kreator zachowuje go i wyświetla komunikat o odświeżeniu strony. Edycje wykonane w tej samej karcie podczas zapisu pozostają w szkicu powiązanym z rewizją otrzymaną po zapisie.

Starszy szkic nowego planu bez układu otrzymuje kotwice poglądowe. Lista sceny pokazuje każdą kotwicę i liczbę pozostałych sztuk z `items`. W trybie aranżacji kadr pokazuje wyłącznie sztuki z kotwicą. Po odrzuceniu współrzędnej poza dnem pole przywraca ostatnią przyjętą wartość i podaje komunikat. Nieobsługiwana wersja układu blokuje zapis także przy rozbieżności rewizji szkicu. Przy wyłączonej aranżacji można zapisać zmiany zgodne z zachowanym układem. Lokalny układ pozostaje pod kluczem zapisanego planu do potwierdzenia zapisu przez `sceneLayoutSaved`.

### Realizacja akwarium

W sekcji zapisu planu przejście do logowania, rejestracji lub zgód wymaga zapisu bieżącego szkicu w przeglądarce. Po udanym zapisie kreator zachowuje cel powrotu do zapisu planu na koncie.

Domyślnie wyłączone ustawienie `advisor.creator.shopping` udostępnia w scenie przycisk „Zrealizuj to akwarium” i rozszerza oferty w kroku 6. Lista odczytuje bazowe `items` z każdego obszaru, w tym dekoracje DK. Piasek początkowy i wynik symulacji są elementami podglądu. Folia dodana do sceny pojawia się na liście zakupów w osobnym wierszu z wymiarami wynikającymi z geometrii zbiornika. Bez oferty wiersz nie ma ceny. Szkic zapamiętuje miasto. Przejście do logowania, rejestracji lub zgód z kroku ofert wymaga zapisu bieżącego szkicu w przeglądarce. Przy konflikcie kart kreator zachowuje nowszy zapis i podaje przyczynę zatrzymania. Po powrocie pobiera oferty zgodnie z uprawnieniami konta.

Porównanie dla produktu pokazuje najpierw oferty ze statusem `PublicOffer.inStock`, następnie według ceny. Placówka wybiera według tej samej kolejności jeden wariant dla pozycji. Jego ilość, brak i cena wyznaczają sumę za dostępne sztuki. Zasięg dowozu wynika z kontraktu Shops. Koszt dowozu jest pokazany osobno. Po świadomym dodaniu Shops ponownie weryfikuje ofertę i może dodać do koszyka najwyżej liczbę sztuk widoczną przy przycisku. Płatność, rezerwacja i wybór metody realizacji następują w koszyku Shops. Przy wyłączonym rozszerzeniu do pełnego pokrycia wystarcza dowolny wariant z wymaganą ilością, suma placówki nadal korzysta z cen najtańszych wariantów, a tabela pokazuje podstawowe kolumny ofert.

### Publikacja kreatora

Na środowisku docelowym włączyć `advisor.creator.stage3d` i `advisor.creator.extended`, aby uruchomić pełną aranżację. Publiczna trasa `/kreator-akwarium` jest w sekcji statycznej mapy serwisu. Pusty zbiornik w obrazie Open Graph to ujęcie perspektywiczne tej sceny z przezroczystą folią i piaskiem.

Link `/kreator-akwarium?zestaw=…` zawiera wersję formatu, identyfikator partii, publiczne pola zbiornika, skład, kotwice i ustawienia prezentacji. Limit długości parametru kontroluje `advisor.creator.share_length`. Kreator sprawdza link według aktywnej partii i aktualnych zakresów. Zestaw z innej partii wymaga nowego linku. Zastąpienie istniejącego szkicu wymaga potwierdzenia. Wysyłka linku obejmuje układ z tłem, a dane wejściowe prognozy wpisane w bieżącym podglądzie obowiązują lokalnie.

Eksport kadru 1920 × 1080 pobiera informacje o licencjach i czeka na zasoby bieżącego ujęcia. Podpis podaje okres, skalę, dostępność danych oraz autora, źródło i licencję materiałów w kadrze. Po nieudanej próbie użytkownik może ponowić pobranie. Widok statyczny zachowuje szkic przy utracie WebGL i przy zbyt wolnym starcie. Próba wydajności obejmuje 24 odstępy po pierwszej klatce. Jeżeli ponad połowa trwa dłużej niż 85 ms, scena zmniejsza mapę cienia do 512 px i powtarza próbę przed przejściem na listę.
