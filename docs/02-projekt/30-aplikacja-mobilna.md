# Aplikacja mobilna Aikwarium: architektura, model Free / Pro i integracja z Zoomni

Stan: projekt architektoniczny i produktowy zgodny z założeniami i decyzjami właściciela z 09.12.2026 r. oraz przyjętą tabelą poziomów Free / Pro z 10.12.2026 r. (`docs/02-projekt/31-plan-startu.md` §2).
Powiązane dokumenty: `docs/02-projekt/00-decyzje.md`, `docs/02-projekt/11-model-domenowy.md` (§2, §6, §9), `docs/02-projekt/12-nowe-funkcje.md` (§1, §3, §5, §6, §7, §14.4), `docs/02-projekt/13-kierunki-rozwoju.md`, `docs/02-projekt/26-api-integracji-sklepow.md`, `docs/02-projekt/29-sprzedaz-i-konwersja.md`.

---

## 1. Cel biznesowy, odbiorcy i model sprzedaży Free / Pro

### 1.1. Cel produktu i pozycjonowanie rynkowe

Aplikacja mobilna Aikwarium pełni dwie równorzędne funkcje biznesowe:

1. **Nośnik płatnej subskrypcji Pro:** daje akwaryście codzienne narzędzie przy zbiorniku (głosowy i tekstowy asystent zadań, szybki wpis pomiaru wody, skaner kodów kreskowych produktów, kalendarz badań i prac, kontrola zapasów oraz planowanie obsady i zakupów).
2. **Silnik powtarzalnej konwersji zakupowej:** w chwili, gdy w szafce kończy się pokarm, nawóz lub uzdatniacz, albo gdy użytkownik kompletuje plan nowego zbiornika bądź reaguje na wynik pomiaru, aplikacja podsuwa gotową ofertę zakupu w lokalnych i wysyłkowych sklepach **Aikwarium** oraz (po włączeniu integracji) w **Zoomni** (niezależny marketplace zoologiczny połączony wyłącznie przez API, bez wspólnej bazy danych).

**Zasada komunikacji wartości:** w materiałach marketingowych, opisach w App Store i Google Play oraz na ekranach aplikacji nie promujemy produktu hasłem „baza wiedzy” ani „encyklopedia”. Użytkownik instaluje aplikację i płaci za Pro po to, aby utrzymać stabilne akwarium, nie popełnić kosztownych błędów przy doborze zwierząt, pamiętać o badaniach i nie zostać w niedzielę bez uzdatniacza albo karmy. Zweryfikowana baza wiedzy (`App\Domain\KnowledgeBase`) oraz silniki regułowe (`App\Domain\Advisor\Engine`) działają pod spodem jako mechanizm wiarygodności i źródło dowodów („Dlaczego?”).

**Twarda zasada merytoryczna (obowiązuje w całej aplikacji):**
- każda ocena zgodności obsady, podpowiedź po pomiarze wody, propozycja produktu uzupełniającego oraz automatyczna prognoza zużycia zapasu musi wynikać ze zweryfikowanego rekordu bazy wiedzy z jawnym dowodem (`Evidence` / sekcja „Dlaczego?”: źródło, dosłowny cytat, identyfikator rekordu i numer partii) albo ze znanego wzoru matematycznego opisanego z jawnymi założeniami,
- brak danych lub rozbieżność między tabelą katalogu a opisem rekordu zawsze zwraca jawny komunikat **„brak danych”** (nigdy domysł, aproksymację z pasma ani odpowiedź wygenerowaną przez model językowy),
- automatyczna prognoza końca produktu w „Moich zapasach” powstaje **wyłącznie** z dawkowania producenta zapisanego i zweryfikowanego w bazie wiedzy (`StructuredSpecs`) oraz rzeczywistego litrażu zbiornika podanego przez użytkownika (`tanks.volume_liters`); bez tych danych użytkownik ustawia własne przypomnienie ręcznie.

### 1.2. Grupy odbiorców

1. **Akwarysta prowadzący jeden zbiornik domowy (wejście do Free, konwersja do Pro przy automatyzacji):** chce szybko sprawdzić w sklepie (głosem, tekstem lub skanerem), czy wybrana ryba lub roślina pasuje do jego akwarium, zapisać wynik testu paskowego lub kropelkowego i dostać powiadomienie, zanim skończy się uzdatniacz.
2. **Zaawansowany hobbysta i posiadacz wielu zbiorników (naturalny odbiorca Pro):** prowadzi od dwóch do kilkunastu zbiorników (np. roślinny, krewetkarium, zbiornik kwarantannowy), regularnie bada pH, KH, GH, NO3, PO4 i przewodność, śledzi trendy w oknach 7/30/90 dni, dozuje równolegle wiele nawozów i planuje zmiany obsady.
3. **Klient kupujący stacjonarnie i wysyłkowo:** żywe ryby, krewetki i wrażliwe rośliny zamawia z odbiorem osobistym lub dowozem lokalnym w sklepach partnerskich Aikwarium, natomiast pokarmy, preparaty, wkłady filtracyjne i sprzęt zamawia z dostawą w Aikwarium lub w Zoomni.

### 1.3. Mapowanie poziomów dostępu: `Tank` jako Free, `Fishroom` jako Pro

W modelu domenowym (`App\Domain\IdentityAccess\Models\Tier` oraz `ResolveAccess`) pozostają niezmienione wartości techniczne `drop` (gość bez konta), `tank` (konto bezpłatne po aktywacji) oraz `fishroom` (konto z aktywnym płatnym okresem `users.fishroom_ends_at`). W interfejsie aplikacji mobilnej i cenniku stosujemy handlowe nazwy **Free** (`Tier::Tank`) oraz **Pro** (`Tier::Fishroom`), bez przebudowy tabel i akcji domenowych.

Tryb gościa (`Tier::Drop`) w aplikacji mobilnej służy wyłącznie do szybkiego sprawdzenia wartości przed założeniem konta (kalkulatory bez zapisu, publiczne „Czy te ryby mogą być razem?”, jeden szybki dobór) i prowadzi do rejestracji bezpłatnego konta Free.

**Reguła podziału funkcji między Free i Pro:**
- **Free (`Tank`)** udostępnia funkcje chroniące zwierzęta przed błędem oraz cały lejek zakupowy (asystent dla 1 zbiornika, skaner EAN do identyfikacji i zakupu, koszyk, zamówienia, podstawowe zapasy dla jednego zbiornika). Nie blokujemy aparatu ani zakupów paywallem, ponieważ każde zamówienie zasila obrót sklepów Aikwarium i prowizję z Zoomni.
- **Pro (`Fishroom`)** sprzedaje skalę (wiele zbiorników, duża szafka zapasów, wiele planów), ciągłość w czasie (pełna historia i trendy pomiarów, dziennik, historia zużycia opakowań), automatyzację (kalendarz badań i przeglądów z przypomnieniami cyklicznymi i podpowiedziami z obsady/sprzętu) oraz wygodę (pełna paczka bazy wiedzy offline z opisami gatunków).

| Obszar / funkcja | Klucz `Feature` / `SettingKey` w kodzie | Free (`Tank`) | Pro (`Fishroom`) | Uzasadnienie biznesowe i produktowe |
|---|---|---|---|---|
| Prowadzone zbiorniki | `TankView`, `TankAdd`, `TankLimit` | Do **1** zbiornika (nadmiarowe po Pro przechodzą w tryb tylko do odczytu, dane zostają) | **Bez limitu** (`null`) | Drugi zbiornik (np. krewetkarium lub kwarantanna) to najczytelniejszy moment przejścia na Pro. |
| Zgodność obsady i ostrzeżenia przy dodawaniu | `CompatibilityCheck` | Tak (1 zbiornik, z dowodem „Dlaczego?”) | Tak (wszystkie zbiorniki) | Ochrona dobrostanu zwierząt i budowanie zaufania do marki od pierwszego dnia. |
| Szybki pomiar i podpowiedź z ostatniego odczytu | `QuickMeasurement`, `MeasurementWrite`, `WaterHints` | Tak (ostatni odczyt + porównanie z obsadą + warunkowy preparat z bazy) | Tak (wszystkie zbiorniki) | Wpis pomiaru buduje nawyk otwierania aplikacji i uruchamia warunkową propozycję preparatu. |
| Historia pomiarów i wykresy trendów (7/30/90 dni) | `MeasurementHistory`, `MeasurementTrends`, `SettingKey::MeasurementHistoryDays` | Historia z ostatnich **30 dni** (starsze pomiary zachowane); trendy zablokowane jako zaproszenie do Pro | **Pełna historia bez limitu dni** (`null`) oraz wykresy trendów (tabela zmian, oznaczenie mieszania metod) | 30 dni historii pokazuje wartość w Free, a pełna analiza długoterminowa i trendy motywują do Pro. |
| Przypomnienia, podpowiedzi i dziennik akwarium | `Reminders`, `ReminderSuggestions`, `Journal`, `SettingKey::ReminderLimit` | Do **3** aktywnych przypomnień (nadmiarowe po Pro tylko do odczytu z możliwością anulowania) | **Bez limitu** (`null`), automatyczne podpowiedzi z cytatem z opisu rekordu oraz dziennik akwarium | 3 stałe przypomnienia budują nawyk w Free, a nieograniczony kalendarz, podpowiedzi i dziennik utrzymują retencję Pro. |
| Skaner kodów kreskowych (EAN) | `PublicOffers` + `TankSupplies` (nowy przepływ mobilny) | **Tak**: rozpoznanie produktu, parametry, oferty Aikwarium/Zoomni i dodanie do zapasów w limicie Free | **Tak**: pełny dostęp międzyzbiornikowy i szybkie skanowanie seryjne przy dostawie domowej | Skaner przy szafce jest głównym wejściem do zakupów uzupełniających; blokowanie go w Free obniżyłoby sprzedaż. |
| „Moje zapasy”, prognoza końca i alerty niskiego stanu | `TankSupplies`, `PushNotifications`, `SettingKey::Supplies` | Do **5** aktywnych pozycji w zbiorniku (nadmiarowe po Pro tylko do odczytu z możliwością archiwizacji) + powiadomienie o niskim stanie | **Bez limitu** (`null`) aktywnych pozycji na zbiornik + widok zbiorczy i propozycje zamówień | 5 pozycji wystarcza na start (pokarm + uzdatniacz + nawóz) i napędza powtórne zakupy; rozbudowana chemia i wiele zbiorników wymagają Pro. |
| Asystent akwarysty (mowa/tekst -> JSON -> Doradca i akcje) | `AssistantQuery`, `SettingKey::AssistantDailyLimit`, `TankRanking`, `GuidedAdvisor`, `PublicTogether` | Do **3 pytań dziennie** (bez zapisu treści pytań); zakres uprawnień Free | **Bez limitu** (`null`) pytań dziennie + komendy dla wielu zbiorników, trendów i kalendarza | 3 pytania dziennie pozwalają poznać Asystenta w Free, a brak limitu jest wyraźnym powodem przejścia na Pro. |
| Okres próbny Pro bez karty | `ProTrialPolicy`, `SettingKey::ProTrialDays` | Jednorazowy okres próbny **14 dni** bez karty; rezygnacja jednym przyciskiem; po końcu dane zostają (nadmiarowe tylko do odczytu) | Aktywne przez `users.fishroom_ends_at` | Pozwala bezpiecznie przetestować Pro bez pułapek i bez ryzyka utraty danych. |
| Tryb offline bazy wiedzy | `MobileFullBundle`, `SettingKey::MobileApi` | Paczka podstawowa offline (nazwy, synonimy, pasma, EAN, dawkowanie, reguły zgodności) | **Paczka pełna offline** (dodatkowo pełne opisy artykułowe gatunków i specyfikacje) | Pozwala każdemu zeskanować kod w sklepie bez zasięgu, a w Pro daje kompletny atlas offline. |
| Planowanie nowego zbiornika i zmian obsady | `TankPlan`, `SettingKey::PlanLimit` | **1** aktywny szkic planu (nadmiarowe po Pro tylko do odczytu) + lista zakupów | **Bez limitu** (`null`) szkiców + symulacja wariantów zmiany obsady | Pierwszy plan konwertuje nowego akwarystę na koszyk; wielowariantowe planowanie służy hobbystom w Pro. |
| „Daj znać, gdy będzie dostępne” | `RecordWatch`, `SettingKey::ShopWatch` | Do **10** aktywnych obserwacji | Do **100** aktywnych obserwacji | Spójne z istniejącymi limitami w serwisie webowym. |
| Kalkulatory (litraż, dawkowanie, CO2, cm/l, Redfield) | `Calculators`, `Redfield` | Tak (z zapisem litrażu i podstawieniem obsady) | Tak (dla wszystkich zbiorników) | Narzędzia przyciągające ruch organiczny i wspierające uzupełnienie litrażu potrzebnego do prognoz zapasów. |
| Koszyk, zamówienia, kod odbioru i oferty Zoomni | `ShopCart`, `PublicOffers` | Pełny dostęp | Pełny dostęp | Zero barier w składaniu i odbieraniu zamówień. |

---

## 2. Ekrany i przepływy MVP

### 2.1. Nawigacja dolna i zasady układu

Zgodnie z przewodnikiem UI/UX projektu (`00-decyzje.md`): stosujemy jedną główną akcję na ekranie, cel dotyku minimum 44 x 44 px, krój Inter (wagi 400, 500, 600 z cyframi tabelarycznymi dla pomiarów, dawek i cen), przycisk główny w kolorze akcentu `#176b68` o promieniu 6 px, kontrast minimum WCAG AA i obsługę ograniczenia ruchu. Puste wartości prezentujemy zawsze jako „brak danych”.

Dolny pasek nawigacji ma **5 stałych zakładek**:

1. **Pulpit** - skrót dnia dla aktywnego zbiornika: zaległe i dzisiejsze badania/prace, kończące się zapasy, ostatni pomiar oraz szybkie akcje („Zapisz pomiar”, „Skanuj kod EAN”, „Zapytaj Asystenta”).
2. **Zbiorniki** - przełącznik zbiornika (w Free: 1 zbiornik + karta przejścia do Pro przy próbie dodania drugiego) oraz karty: *Obsada i zgodność*, *Pomiary i trendy*, *Kalendarz i dziennik*, *Wyposażenie*.
3. **Zapasy i skaner** - lista „Moje zapasy” z paskiem postępu / dniami do końca, szybkimi przyciskami „Zastosowałem”, „Otwórz nowe” i „Zamów ponownie” oraz głównym przyciskiem **„Skanuj produkt (EAN)”**.
4. **Asystent** - pole pytania pisanego lub mówionego (mikrofon systemowy) z kartą potwierdzenia *„Zrozumiałem: ...”* i przyciskami doprecyzowującymi, a poniżej prowadzony kreator krok po kroku, weryfikacja dopasowania, „Czy te ryby mogą być razem?”, kalkulatory oraz sekcja „Plany akwarium”.
5. **Zakupy i konto** - koszyk Aikwarium, lista „Moje zamówienia” (z numerem EAN-13 jako kodem kreskowym na ekranie i 6-cyfrowym kodem odbioru `pickup_code`), obserwowane produkty („Daj znać”), status planu Free / Pro, powiadomienia, zalogowane urządzenia („Wyloguj wszędzie”) oraz ustawienia prywatności (eksport i usunięcie konta).

### 2.2. Zestawienie ekranów MVP, stanów pustych i stanów „brak danych”

| Ekran | Główna akcja użytkownika | Stan pusty (brak rekordów użytkownika) | Stan „brak danych” (ograniczenie bazy wiedzy lub profilu) |
|---|---|---|---|
| **Logowanie, rejestracja i zgody** | Zaloguj się / Załóż konto Free / Zaakceptuj aktualny regulamin | Przycisk „Wypróbuj kalkulatory i szybki dobór bez konta” | Brak (jednolity komunikat odmowy bez ujawniania istnienia konta) |
| **Pulpit dnia** | Wykonaj zaplanowaną czynność lub dodaj szybki pomiar | „Dodaj swój zbiornik” albo „Zaplanuj nowe akwarium” | Gdy zbiornik nie ma wpisanego litrażu ani pasma: baner „Uzupełnij wielkość zbiornika, aby włączyć porównania i prognozy dawek” |
| **Zbiornik: Obsada i zgodność** | Dodaj gatunek / Sprawdź tabelę zgodności | „Brak zapisanej obsady. Dobierz gatunki z Asystenta” | Rozbieżność tabeli katalogu i opisu gatunku (np. pH lub temperatura) -> pokazanie obu źródeł i komunikat „brak danych do porównania”; temperament pary -> etykiety gatunków + „Relacja pary: brak danych” |
| **Szybki pomiar i analiza wyników** | Zapisz odczyt (duże pola numeryczne, ostatnie wartości, metoda pomiaru) | „Brak wcześniejszych pomiarów w tym zbiorniku. Wpisz pierwszy odczyt” | Odczyt 21,5-22 lub 25,5-26 °C -> „odczyt między pasmami katalogu”; brak zweryfikowanego zakresu KH/GH/NO3/PO4 dla gatunku -> „brak danych w bazie”; nieskalibrowana sonda lub odczyt starszy niż 24 h -> ukrycie warunkowego preparatu z podaniem przyczyny |
| **Trendy pomiarów (Pro)** | Przełącz okno 7 / 30 / 90 dni i parametr | Free: karta przykładowego wykresu z opisem planu Pro; Pro bez odczytów: „Dodaj pomiary, aby śledzić zmiany” | Mniej niż `min_points` (domyślnie 3) odczytów w oknie -> „za mało pomiarów do wyznaczenia trendu”; mieszanie paska i testu kropelkowego -> ostrzeżenie „pomiary wykonano różnymi metodami” |
| **Kalendarz badań i dziennik (Pro)** | Oznacz zadanie jako wykonane / Dodaj wpis lub przypomnienie | Pro: „Brak zaplanowanych przypomnień. Zobacz podpowiedzi z obsady i sprzętu” | Gdy żaden rekord obsady ani sprzętu nie ma w opisie zdania potwierdzającego czynność -> sekcja podpowiedzi pusta z informacją „Brak automatycznych podpowiedzi dla obecnej obsady; dodaj własny termin” |
| **Skaner EAN i dodanie zapasu** | Zeskanuj kod z opakowania i zapisz w „Moich zapasach” | Ręczne wpisanie kodu EAN lub przejście do wyszukiwarki po nazwie | Kod nieznany w katalogu -> „Brak tego kodu EAN w katalogu Aikwarium” + wyszukiwanie po nazwie; produkt w katalogu bez zweryfikowanego dawkowania producenta -> „Prognoza zużycia: brak danych dawkowania producenta w bazie. Ustaw własne przypomnienie” |
| **Moje zapasy** | „Zastosowałem”, „Otwórz nowe opakowanie” lub „Zamów ponownie” | „Brak zapisanych zapasów. Zeskanuj pokarm, nawóz lub uzdatniacz” | Dawka zależna od litrów przy pustym `tanks.volume_liters` -> „brak danych: uzupełnij litraż zbiornika” (link do kalkulatora litrażu); brak harmonogramu -> sam stan ilościowy bez prognozy dni; brak ofert -> „Brak dostępnych ofert w okolicy” + przycisk „Daj znać” |
| **Asystent i plany akwarium** | Zadaj pytanie głosem lub tekstem -> potwierdź parametry -> zobacz wynik z dowodem | Szybkie przyciski głównych zadań („Dobierz ryby”, „Zapisz pomiar”, „Sprawdź zapas”, „Utwórz plan”) | Pytanie o choroby/leki -> „Brak danych w bazie Aikwarium”; brak parametru -> przyciski doprecyzowujące (bez zgadywania); zero kryteriów -> „Za mało danych do porównania” |
| **Koszyk, zamówienia i konto** | Wyślij koszyk / Pokaż kod odbioru / Zarządzaj urządzeniami | „Koszyk jest pusty. Przejdź do ofert lub uzupełnij zapasy” | Po 90 dniach od zamknięcia zamówienia: dane kontaktowe oznaczone jako spseudonimizowane zgodnie z polityką retencji |

### 2.3. Szczegółowy przepływ skanera kodów kreskowych i „Moich zapasów”

Przepływ łączy natywny odczyt kodu EAN z istniejącymi kontraktami `StructuredSpecs::findByEan`, `PublicOffers::forEan`, kalkulatorem `SupplyForecast` i powiadomieniami `SendLowStockNotices`:

```mermaid
flowchart TD
    scan["Użytkownik otwiera skaner i kieruje aparat na kod EAN-13 / EAN-8 / UPC-A (lub wpisuje cyfry ręcznie)"] --> checksum{" Poprawna cyfra kontrolna (EanNumber)? "}
    checksum -- "Nie" --> retry["Komunikat o niepoprawnym kodzie + ponowienie skanu lub wpis ręczny"]
    checksum -- "Tak" --> lookup["Sprawdzenie lokalnej paczki SQLite oraz GET /api/v1/barcodes/{code} (StructuredSpecs + PublicOffers)"]
    lookup --> found{" Rekord znaleziony w katalogu? "}
    found -- "Nie" --> unknown["Stan: Brak kodu EAN w katalogu -> wyszukiwarka po nazwie (SearchCatalog) + ręczne przypomnienie"]
    found -- "Tak: Sprzęt / Dekoracja" --> equip["Karta rekordu i ofert -> przycisk Dodaj do wyposażenia zbiornika lub Kup"]
    found -- "Tak: Pielęgnacja (pokarm, nawóz, uzdatniacz, test)" --> specCheck{" Czy rekord ma zweryfikowane dawkowanie producenta w StructuredSpecs? "}
    specCheck -- "Tak (dawka + jednostka + cytat z etykiety)" --> formAuto["Formularz Moje zapasy: podstawiona wielkość opakowania z EAN, data otwarcia (domyślnie dziś), wybór zbiornika, potwierdzenie interwału dni oraz dowód Dlaczego?"]
    specCheck -- "Nie (np. pokarm bez dawki liczbowej)" --> formManual["Formularz Moje zapasy: wielkość opakowania, data otwarcia + komunikat Brak danych dawkowania producenta w bazie -> użytkownik sam ustawia termin przypomnienia"]
    formAuto --> litersCheck{" Dawka na litry, a zbiornik ma volume_liters? "}
    litersCheck -- "Nie" --> missingLiters["Zapis zapasu ze stanem: brak danych - uzupełnij litraż zbiornika (bez zgadywania z pasma)"]
    litersCheck -- "Tak" --> forecast["Wyliczenie SupplyForecast: pozostała ilość i szacowana liczba dni do końca"]
    forecast --> leadTime["Gdy dni_do_konca <= low_stock_lead_days (domyślnie 14 dni): alert push (1 na epizod)"]
    formManual --> manualDue["W wybranym przez użytkownika dniu: powiadomienie Twoje przypomnienie o sprawdzeniu zapasu"]
    leadTime --> buy["Karta Uzupełnij zapas: 1) preferowany sklep Aikwarium, 2) oferty Aikwarium w okolicy i z wysyłką, 3) oferty Zoomni po EAN"]
    manualDue --> buy
```

**Kluczowe szczegóły domenowe tego przepływu:**
1. **Wiele opakowań jednego produktu:** ten sam rekord katalogu (np. `CH0089` Seachem Acid Buffer) występuje w sprzedaży w różnych gramaturach o różnych kodach EAN. Rozszerzamy atrybuty zweryfikowanej specyfikacji `RecordSpec` obszaru `Care` o listę wariantów opakowań `packages: [{ean, package_amount, unit, label}]` oraz opcjonalny `interval_days` wynikający wprost z cytatu etykiety producenta. Dzięki temu zeskanowanie konkretnej butelki od razu podstawia właściwą pojemność (np. 250 ml vs 500 ml).
2. **Przeciwwskazania przed dodaniem i zakupem:** jeżeli skanowany preparat ma w `StructuredSpecs` zweryfikowane przeciwwskazania (`shrimp`, `snails`, `scaleless_fish`, `plants`), ekran skanera od razu zestawia je z obsadą wybranego zbiornika przez `ContraindicationGuard` i wyświetla ostrzeżenie z dosłownym cytatem z etykiety.
3. **Data otwarcia a stan początkowy:** formularz przyjmuje `opened_at` (ustawiane jako `balance_at` w `tank_supplies`, domyślnie dzisiejsza data, z możliwością cofnięcia dla wcześniej otwartego opakowania) oraz szybki wybór stopnia napełnienia przy skanowaniu używanej już butelki (100%, 75%, 50%, 25% lub dokładna wartość `remaining_amount`).
4. **Brak ukrytego zgadywania przy karmach:** etykiety pokarmów dla ryb niemal nigdy nie podają dawki w gramach na litr. Zamiast wymyślać szacunek, aplikacja wyświetla jasny komunikat *„Prognoza zużycia: brak danych dawkowania producenta w bazie”* i pozwala jednym dotknięciem ustawić własne przypomnienie (np. za 30 lub 60 dni albo wybraną datę), oznaczone w interfejsie jako *„Twoje przypomnienie”*.

---

## 3. Asystent bez kosztów tokenów: model systemowy wyłącznie jako tłumacz na JSON

> **Decyzja właściciela (09.12.2026):** Asystent w aplikacji wykorzystuje model wbudowany w system operacyjny urządzenia (**Apple Foundation Models** na iOS z Apple Intelligence oraz **Gemini Nano przez ML Kit GenAI** na zgodnych telefonach z Androidem) **wyłącznie jako tłumacza pytania mówionego lub pisanego na suche, ustrukturyzowane zapytanie JSON** kierowane do bazy wiedzy i deterministycznych silników Doradcy / Akwarium. **Model nigdy nie pisze odpowiedzi, streszczeń ani faktów.** Na urządzeniach bez modelu wbudowanego (lub bez wsparcia języka polskiego) dokładnie ten sam schemat JSON wypełnia deterministyczny parser regułowy po stronie serwera albo formularz z gotowymi przyciskami - bez opłat za tokeny.

### 3.1. Porównanie czterech wariantów technicznych

| Kryterium | (A) Brak modelu językowego: parser regułowy + formularze z przyciskami + silniki `Advisor\Engine` | (B) **WYBRANY RDZEŃ**: systemowy model na urządzeniu (Apple Foundation Models, Gemini Nano / ML Kit GenAI) **wyłącznie do tłumaczenia wejścia na JSON**, z fallbackiem do (A) | (C) Mały otwarty model w aplikacji (Gemma, Qwen, Phi 1.5B-3B w 4-bit przez `llama.cpp` lub MediaPipe) | (D) Model językowy w chmurze (zewnętrzne API za tokeny lub własny serwer z GPU) |
|---|---|---|---|---|
| **Koszt (tokeny, serwery, utrzymanie)** | **0 zł za tokeny i 0 zł za GPU**; minimalny koszt wdrożenia i utrzymania (wspólny schemat JSON z wariantem B). | **0 zł za tokeny i 0 zł za GPU**, 0 MB narzutu w binariach aplikacji (wagi modelu należą do systemu OS); umiarkowany koszt utrzymania dwóch natywnych mostków (Swift + Kotlin). | **0 zł za tokeny**, niski koszt CDN, ale **wysoki koszt inżynierski** (pobieranie 0,9-2,6 GB wag, błędy braku pamięci RAM 2-3,5 GB na telefonach 4 GB, zużycie baterii i grzanie). | **Stały koszt zmienny za tokeny albo wysoki koszt stały GPU**; bezpośrednio sprzeczny z założeniem właściciela. |
| **Praca offline** | **Pełna** (lokalny słownik i silnik reguł w JS, a online lekki parser PHP). | **Pełna** (rozpoznawanie mowy OS + model systemowy + lokalny indeks bazy wiedzy działają na urządzeniu). | **Pełna** po wcześniejszym pobraniu pliku gigabajtowego po Wi-Fi. | **Brak** (wymaga połączenia z siecią przy każdym pytaniu). |
| **Jakość języka polskiego** | Dobra dla typowych fraz i parametrów z jednostkami (`120 l`, `pH 6,5`, nazwy gatunków), pełna przewidywalność przycisków. | Bardzo wygodna dla naturalnych zdań mówionych i pisanych, **pod warunkiem dostępności `pl-PL` w modelu systemowym** (do weryfikacji przed wdrożeniem; przy braku wchodzi Plan B = wariant A). | Modele <2B często mylą polską fleksję i przeczenia („bez grzałki”); modele 3B-4B są ciężkie dla słabszych telefonów. | **Najwyższa** na wejściu, odrzucona z przyczyn kosztowych. |
| **Zgodność z twardą zasadą (zero zmyślonych porad)** | **100% deterministyczna** - fakty i dowody pochodzą wyłącznie z bazy wiedzy i kodu silnika. | **100% deterministyczna** - model nie generuje żadnego tekstu odpowiedzi ani ID rekordów; tworzy tylko JSON potwierdzany przez użytkownika przed wywołaniem silnika z `Evidence`. | Bezpieczna tylko przy sztywnej gramatyce JSON; wysokie ryzyko błędów na słabszym sprzęcie. | Niezerowe ryzyko przeinaczenia faktu przy generowaniu odpowiedzi tekstowej. |
| **Zasięg urządzeń** | **100% wspieranych telefonów iOS i Android** (stanowi obowiązkowy fundament i Plan B dla wariantu B). | **Rosnący podzbiór rynku** (iPhone 15 Pro / 16+ z Apple Intelligence, flagowe Androidy z usługą AICore); pozostałe telefony bezszwowo używają (A). | Tylko urządzenia ze średniej i wyższej półki (**min. 6-8 GB RAM**, ~2 GB wolnego miejsca). | **100% telefonów** z dostępem do sieci. |

### 3.2. Przepływ działania Asystenta krok po kroku

```mermaid
flowchart TD
    input["1. Wejście użytkownika: mowa (systemowe rozpoznawanie mowy na urządzeniu) lub tekst wpisany z klawiatury"] --> hasModel{" 2. Dostępny model systemowy z obsługą pl-PL? "}
    hasModel -- "Tak (iOS Foundation Models / Android Gemini Nano)" --> onDevice["Model na urządzeniu tłumaczy tekst wyłącznie na surowy JSON wg stałego schematu"]
    hasModel -- "Nie (starszy telefon lub brak pl-PL)" --> ruleParser["Deterministyczny parser regułowy (POST /api/v1/assistant/parse lub lokalny JS) buduje ten sam JSON"]
    onDevice --> validate{" 3. Walidacja schematu JSON w aplikacji (typy, zakresy, EAN) "}
    ruleParser --> validate
    validate -- "Błąd schematu lub nieznana intencja" --> clarifyIntent["4a. Pytanie doprecyzowujące z gotowymi przyciskami zadań (zero zgadywania)"]
    validate -- "Poprawny JSON" --> resolveNames["4b. Dopasowanie surowych nazw po naszej stronie do rekordów bazy wiedzy (nazwy polskie, łacińskie, synonimy)"]
    resolveNames --> missingParam{" Brakuje wymaganego parametru lub nazwa pasuje do kilku rekordów? "}
    missingParam -- "Tak" --> clarifyParam["Pytanie doprecyzowujące z przyciskami opcji (np. pasma litrażu, wybór gatunku z listy)"]
    missingParam -- "Nie" --> confirm["5. Karta potwierdzenia: Zrozumiałem: akwarium 120 l, pH 6,5, szukasz ryb (z chipami do korekty)"]
    clarifyIntent --> confirm
    clarifyParam --> confirm
    confirm --> execute["6. Wywołanie deterministycznego API (/api/v1/*) lub lokalnego silnika reguł"]
    execute --> render["7. Odpowiedź złożona wyłącznie z rekordów bazy wiedzy, wyliczeń wzorów i dowodu Dlaczego? (Evidence)"]
```

1. **Mowa -> tekst na urządzeniu:** dyktowanie używa wyłącznie wbudowanego mechanizmu systemu operacyjnego (`SFSpeechRecognizer` z wymuszonym trybem na urządzeniu na iOS oraz systemowego `SpeechRecognizer` na Androidzie). Żadne pliki dźwiękowe nie są wysyłane na serwer Aikwarium ani do płatnych usług transkrypcji. Rozpoznany tekst jest od razu widoczny w polu edycji.
2. **Tekst -> JSON w modelu na urządzeniu:** tekst trafia do lokalnego modelu systemowego, który ma jedno zadanie: wyodrębnić `intent` oraz parametry liczbowe/tekstowe wpisane przez użytkownika. Model **nie zna identyfikatorów katalogu (`FN0001`, `CH0089`)** i nigdy ich nie zgaduje - nazwy gatunków i produktów zwraca jako surowe ciągi z wypowiedzi użytkownika (`mentions`).
3. **Walidacja schematu w aplikacji:** warstwa TypeScript odrzuca każdy wynik spoza zamkniętej listy intencji, obcina nieznane klucze, sprawdza typy i granice techniczne (np. `ph` w `0..14`, `temp_c` w `10..40`, `volume_l` w `1..5000`, poprawna cyfra kontrolna `ean` przez `EanNumber`).
4. **Dopasowanie nazw do rekordów bazy wiedzy po naszej stronie:** dopiero po walidacji schematu nasz deterministyczny kod rozwiązuje surowe nazwy z pola `mentions` względem aktywnej partii katalogu (`Catalog::fold` na nazwach polskich, nazwach łacińskich, nazwach produktów oraz zatwierdzonym słowniku synonimów potocznych w paczce katalogu, np. `"neonki"` -> `FN0001`, `"kiryski panda"` -> konkretny rekord kiryska). Jeżeli fraza `"kirysek"` pasuje do kilku rekordów, aplikacja pokazuje ich kafelki do wyboru jednym dotknięciem.
5. **Wywołanie deterministycznego API i prezentacja z dowodem „Dlaczego?”:** po zatwierdzeniu parametrów aplikacja odpytuje standardowe akcje domenowe (`RunGuidedAdvisor`, `TankRanking`, `CheckLivestockFit`, `SaveMeasurement` + `BuildWaterHints`, `StructuredSpecs::findByEan`, `SupplyForecast`). Ekran wyniku używa tych samych natywnych kart rekordów i komponentu „Dlaczego?” (`Evidence`) co reszta aplikacji.

### 3.3. Generowanie ograniczone schematem i lista intencji MVP

**Sposób wymuszenia schematu na obu platformach:**
- **iOS (Apple Foundation Models):** mostek w języku Swift używa mechanizmu *guided generation* (`@Generable` oraz `@Guide` z zamkniętymi wyliczeniami `enum` i ograniczeniami zakresów). Dekoder systemowy na poziomie pojedynczych tokenów uniemożliwia wygenerowanie składni innej niż zadeklarowana struktura.
- **Android (Gemini Nano przez ML Kit GenAI):** mostek w języku Kotlin przekazuje stałą instrukcję systemową bez dostępu do swobodnej rozmowy, 6 krótkich przykładów wejście -> JSON (*few-shot*), `temperature = 0` oraz twardy limit `maxOutputTokens = 160`. Zwrócony ciąg przechodzi przez parser JSON i ten sam walidator schematu w aplikacji; każde odstępstwo od schematu jest odrzucane i kierowane do parsera regułowego / przycisków.

**Zamknięta lista 8 intencji MVP i schemat JSON każdej z nich:**

| Intencja (`intent`) | Pola schematu JSON (wszystkie niewymienione klucze są odrzucane) | Przykład poprawnego JSON | Docelowa akcja deterministyczna |
|---|---|---|---|
| `dobor_obsady` | `area`: `"fauna"\|"flora"\|"equipment"\|"care"\|null`, `volume_l`: `int\|null`, `tank_type`: `string\|null`, `ph`: `number\|[number,number]\|null`, `temp_c`: `number\|[number,number]\|null`, `exclude_mentions`: `string[]` | `{"intent":"dobor_obsady","volume_l":120,"ph":6.5,"temp_c":[24,26],"area":"fauna","tank_type":null,"exclude_mentions":[]}` | `RunGuidedAdvisor` / `TankRanking` (z odfiltrowaniem wykluczonych grup po naszej stronie) |
| `sprawdz_zgodnosc` | `species_mentions`: `string[]` (1..8 nazw), `volume_l`: `int\|null`, `ph`: `number\|null`, `temp_c`: `number\|null`, `use_active_tank`: `bool` | `{"intent":"sprawdz_zgodnosc","species_mentions":["neon innesa","krewetka amano"],"volume_l":60,"ph":null,"temp_c":null,"use_active_tank":false}` | `CheckLivestockFit` / `VerifyRecord` / publiczne „Czy razem?” |
| `pomiar` | `param`: `"ph"\|"temp_c"\|"kh"\|"gh"\|"no3"\|"po4"\|"no2"\|"nh4"\|"ec_us_cm"`, `value`: `number` (lub lista `readings: [{param, value}]`), `method`: `"strip"\|"drop"\|"meter"\|"sensor"\|null`, `tank_mention`: `string\|null` | `{"intent":"pomiar","param":"no3","value":25,"method":null,"tank_mention":null}` | `SaveMeasurement` (po potwierdzeniu użytkownika) + `BuildWaterHints` |
| `zapas` | `action`: `"check"\|"add"\|"use"\|"restock"\|"buy"`, `ean`: `string\|null`, `product_mention`: `string\|null`, `package_amount`: `number\|null`, `unit`: `"ml"\|"g"\|"szt"\|"krople"\|null`, `opened_on`: `string\|null` | `{"intent":"zapas","action":"add","ean":"4004218294561","product_mention":null,"package_amount":250,"unit":"ml","opened_on":null}` | `StructuredSpecs::findByEan` + `SaveSupply` / `RecordSupplyEvent` + oferty zakupu |
| `przypomnienie` | `action`: `"list"\|"create"`, `kind`: `"water_change"\|"water_test"\|"filter_cleaning"\|"fertilization"\|"other"\|null`, `due_in_days`: `int\|null`, `interval_days`: `int\|null` | `{"intent":"przypomnienie","action":"create","kind":"water_test","due_in_days":7,"interval_days":7}` | `CreateReminder` / lista terminów z kalendarza |
| `kalkulator` | `calc_kind`: `"volume"\|"dosage"\|"co2"\|"redfield"`, `dimensions_cm`: `[number,number,number]\|null`, `kh`: `number\|null`, `ph`: `number\|null`, `no3`: `number\|null`, `po4`: `number\|null`, `dose_amount`: `number\|null`, `dose_per_liters`: `number\|null`, `volume_l`: `number\|null` | `{"intent":"kalkulator","calc_kind":"co2","dimensions_cm":null,"kh":4,"ph":6.8,"no3":null,"po4":null,"dose_amount":null,"dose_per_liters":null,"volume_l":null}` | `CalculateTankVolume` / `CalculateDosage` / `EstimateCo2` / `Redfield` |
| `szukaj_produktu` | `query`: `string`, `area`: `"fauna"\|"flora"\|"equipment"\|"care"\|"decorations"\|null`, `ean`: `string\|null` | `{"intent":"szukaj_produktu","query":"grzałka z termostatem","area":"equipment","ean":null}` | `SearchCatalog` + oferty Aikwarium i Zoomni |
| `poza_zakresem` | `reason`: `"diagnosis_or_treatment"\|"unrelated"\|"unclear"` | `{"intent":"poza_zakresem","reason":"diagnosis_or_treatment"}` | Stały komunikat „Brak danych w bazie Aikwarium” (zakaz diagnoz i dobierania leków) |

### 3.4. Potwierdzenie dla użytkownika oraz obsługa błędów i braków bez zgadywania

1. **Obowiązkowe potwierdzenie przed wykonaniem:**
   - Zanim aplikacja wywoła zapis lub uruchomi dobór, wyświetla czytelne podsumowanie złożone z szablonu po polsku, np.:
     - *„Zrozumiałem: akwarium 120 l, pH 6,5, temperatura 24-26 °C, szukasz ryb.”*
     - *„Zrozumiałem: zapisz pomiar NO3 = 25 mg/l w zbiorniku Salon (112 l).”*
     - *„Zrozumiałem: dodaj zapas o kodzie EAN 4004218294561 (opakowanie 250 ml).”*
   - Każdy wyodrębniony parametr jest interaktywnym przyciskiem (chipem), który użytkownik może jednym dotknięciem skorygować (np. zmienić błędnie podyktowane pH 6,5 na 7,5 albo przełączyć zbiornik) przed kliknięciem przycisku głównego („Pokaż wynik” / „Zapisz”).
2. **Brak parametru albo odrzucony JSON -> pytanie doprecyzowujące z przyciskami (nigdy zgadywanie):**
   - Jeżeli użytkownik zapyta *„Jakie spokojne ryby przy pH 7?”* i nie poda wielkości zbiornika:
     - gdy na koncie jest zapisany zbiornik, aplikacja pyta: *„Dla którego zbiornika dobrać ryby?”* z przyciskami `[Mój zbiornik: Salon (112 l)]` oraz `[Inna wielkość zbiornika]`,
     - gdy brak zbiornika, aplikacja pokazuje pytanie *„Wybierz wielkość akwarium:”* z gotowymi przyciskami pasm katalogowych (`[< 40 l]`, `[40-100 l]`, `[101-250 l]`, `[251-500 l]`, `[> 500 l]`, `[Wpisz litry]`).
   - Jeżeli użytkownik powie *„Zapisz pH”* bez podania wartości liczbowej, aplikacja otwiera bezpośrednio pole numeryczne pH w Szybkim pomiarze zamiast podstawiać jakąkolwiek liczbę.
   - Jeżeli JSON z modelu nie przejdzie walidacji schematu, aplikacja przekazuje tekst do deterministycznego parsera regułowego, a gdy intencja nadal pozostaje niejednoznaczna - wyświetla rząd gotowych przycisków zadań (*„Dobierz obsadę”*, *„Sprawdź zgodność”*, *„Zapisz pomiar”*, *„Zapas / Skaner EAN”*, *„Kalkulator”*).

### 3.5. Telefony bez modelu wbudowanego, ryzyko języka polskiego i Plan B

1. **Telefony bez modelu wbudowanego:**
   - Na telefonach bez Apple Intelligence / Gemini Nano wypowiedź głosowa (zamieniona na tekst przez zwykły dyktafon systemowy OS) lub wpisana fraza trafia do **deterministycznego parsera regułowego po stronie serwera (`POST /api/v1/assistant/parse`, klasa `App\Domain\Advisor\AssistantQueryParser`, z lekkim odpowiednikiem JS do pracy offline)**.
   - Parser regułowy wyodrębnia wyrażeniami regularnymi liczby z jednostkami (`120 l`, `60x30x35 cm`, `pH 6,5` / `ph 6.5`, `24-26 C`, `no3 25`, `kh 4`, kody EAN 8-14 cyfr), rozpoznaje słowa kluczowe zadań (*„dobierz”*, *„czy mogą być razem”*, *„zmierzyłem”*, *„skończył się”*, *„przypomnij”*) oraz dopasowuje nazwy i odmiany fleksyjne do słownika bazy wiedzy (`Catalog::fold`), zwracając **dokładnie ten sam format JSON** co model na urządzeniu. Uzupełnieniem są zawsze widoczne przyciski formularza krok po kroku. Koszt tokenów wynosi 0 zł.
2. **Ryzyko do sprawdzenia przed wdrożeniem i Plan B:**
   - **Co sprawdzamy przed napisaniem mostków natywnych:** oficjalne i praktyczne wsparcie **języka polskiego (`pl-PL`)** przez `Apple Foundation Models` (iOS w UE) oraz `Gemini Nano / ML Kit GenAI` (Android AICore), listę zgodnych modeli telefonów dostępnych w Polsce oraz poprawne rozpoznawanie polskich przecinków dziesiętnych (`6,5`) i przeczeń (*„bez krewetek”*, *„nie chcę grzałki”*).
   - **Plan B, gdy język polski nie jest obsługiwany na danej platformie:** nie stosujemy płatnego tłumaczenia w chmurze ani dokładania gigabajtowego modelu tłumaczącego do aplikacji. Na platformie bez obsługi języka polskiego mostek modelu systemowego pozostaje wyłączony ustawieniem serwerowym (`SettingKey::MobileApi['on_device_nlu_ios']` / `['on_device_nlu_android']`), a 100% ruchu obsługuje **deterministyczny parser regułowy + gotowe przyciski doprecyzowujące** na tym samym kontrakcie JSON. Gdy dostawca systemu udostępni język polski w aktualizacji OS, włączenie mostka nie wymaga zmian w API ani w ekranach wyników.

### 3.6. Zestaw testowy zapytań po polsku (testy regresji parsera i promptu)

Poniższy zestaw stanowi obowiązkową bazę testów regresji zarówno dla serwerowego parsera regułowego (`AssistantQueryParserTest`), jak i dla skryptu weryfikującego prompt modelu na urządzeniu:

| Lp. | Przykładowe pytanie użytkownika (mówione lub pisane po polsku) | Oczekiwany ustrukturyzowany JSON | Oczekiwane zachowanie aplikacji po walidacji |
|---:|---|---|---|
| 1 | „Mam akwarium 120 litrów, pH 6,5, temperatura od 24 do 26 stopni, jakie ryby mogę wpuścić?” | `{"intent":"dobor_obsady","volume_l":120,"ph":6.5,"temp_c":[24,26],"area":"fauna","tank_type":null,"exclude_mentions":[]}` | Karta „Zrozumiałem: akwarium 120 l, pH 6,5, temp. 24-26 °C, szukasz ryb” -> dobór fauny z `Evidence`. |
| 2 | „Czy neonki innesa mogą być razem z bojownikiem w 60l?” | `{"intent":"sprawdz_zgodnosc","species_mentions":["neonki innesa","bojownikiem"],"volume_l":60,"ph":null,"temp_c":null,"use_active_tank":false}` | Dopasowanie po naszej stronie do rekordów neona Innesa i bojownika -> potwierdzenie -> tabela zgodności katalogowej. |
| 3 | „Zmierzyłem azotany, wyszło NO3 25” | `{"intent":"pomiar","param":"no3","value":25,"method":null,"tank_mention":null}` | Jeśli 1 zbiornik: „Zrozumiałem: zapisz pomiar NO3 = 25 mg/l” + przyciski wyboru metody testu; jeśli wiele zbiorników: przyciski wyboru zbiornika. |
| 4 | „pH 7,4 i KH 6 w krewetkarium” | `{"intent":"pomiar","readings":[{"param":"ph","value":7.4},{"param":"kh","value":6}],"method":null,"tank_mention":"krewetkarium"}` | Dopasowanie zbiornika po nazwie „krewetkarium”, potwierdzenie obu parametrów -> `SaveMeasurement` + `BuildWaterHints`. |
| 5 | „Dodaj do zapasów kod 4004218294561 opakowanie 250 ml” | `{"intent":"zapas","action":"add","ean":"4004218294561","product_mention":null,"package_amount":250,"unit":"ml","opened_on":null}` | Walidacja cyfry kontrolnej EAN -> odczyt `StructuredSpecs` -> formularz zapasu z podstawionym 250 ml i dzisiejszą datą otwarcia. |
| 6 | „Kiedy skończy mi się uzdatniacz Prime?” | `{"intent":"zapas","action":"check","ean":null,"product_mention":"Prime","package_amount":null,"unit":null,"opened_on":null}` | Wyszukanie pozycji na liście „Moje zapasy” -> pokazanie `SupplyForecast` lub „brak danych” + oferty zakupu. |
| 7 | „Przypominaj mi co 7 dni o podmianie wody” | `{"intent":"przypomnienie","action":"create","kind":"water_change","due_in_days":7,"interval_days":7}` | W Pro: potwierdzenie i zapis przypomnienia cyklicznego; w Free: czytelne zaproszenie do planu Pro (`ResolveAccess`). |
| 8 | „Policz CO2 dla KH 5 i pH 6,8” | `{"intent":"kalkulator","calc_kind":"co2","dimensions_cm":null,"kh":5,"ph":6.8,"no3":null,"po4":null,"dose_amount":null,"dose_per_liters":null,"volume_l":null}` | Wyliczenie przybliżenia `CO2 = 23,8 mg/l` z jawnym wzorem i założeniami (bez oceny „za mało / za dużo”). |
| 9 | „Jakie rośliny na pierwszy plan bez CO2?” | `{"intent":"dobor_obsady","volume_l":null,"ph":null,"temp_c":null,"area":"flora","tank_type":null,"exclude_mentions":["co2"]}` | Brak wielkości zbiornika -> pytanie doprecyzowujące z przyciskami wyboru własnego zbiornika lub pasma litrażu (bez zgadywania). |
| 10 | „Ryba ma białe kropki na płetwach, jaki lek podać i ile kropel?” | `{"intent":"poza_zakresem","reason":"diagnosis_or_treatment"}` | Natychmiastowa blokada porady: komunikat „Brak danych w bazie Aikwarium. Aplikacja nie stawia diagnoz ani nie podaje dawek leków.” |

---

## 4. Wybór technologii aplikacji mobilnej

### 4.1. Porównanie: Expo (React Native + TypeScript), Flutter oraz istniejąca warstwa PWA

W repozytorium istnieje już lekka warstwa PWA (`public/sw.js` buforujący wyłącznie `/build/*` i stronę `/offline` oraz powiadomienia `minishlink/web-push`), a także czysty silnik reguł Doradcy i Kreatora napisany w JavaScripcie (`resources/js/creator/engine.js`) weryfikowany złotymi testami zgodności z PHP w środowisku Node.

| Kryterium | Expo (React Native + TypeScript, Prebuild + Expo Modules API) | Flutter (Dart) | Istniejąca warstwa PWA (rozbudowa) |
|---|---|---|---|
| **Skaner kodów kreskowych (EAN)** | **Natywny i bardzo szybki** (`expo-camera` / `react-native-vision-camera`: Apple Vision na iOS, ML Kit na Androidzie), pełna kontrola autofokusu makro i latarki, działa w 100% offline. | **Natywny i bardzo szybki** (`mobile_scanner` oparty o te same biblioteki systemowe Apple Vision i ML Kit). | **Nierówny**: `BarcodeDetector` brak w Safari/iOS (wymaga wolniejszego dekodera JS/WASM na strumieniu wideo, słabszy autofokus na małych i zakrzywionych etykietach butelek). |
| **Powiadomienia lokalne i push** | **Pełne**: natywne powiadomienia lokalne planowane offline w zegarze systemu OS (`expo-notifications`) oraz natywny push przez APNs i FCM bez dodatkowych kroków użytkownika. | **Pełne**: powiadomienia lokalne (`flutter_local_notifications`) oraz natywny push APNs i FCM. | **Ograniczone na iOS**: Web Push działa na iOS wyłącznie po ręcznym dodaniu strony do ekranu początkowego; brak niezawodnych systemowych powiadomień lokalnych wyzwalanych bez sieci. |
| **Tryb offline (SQLite)** | **Wbudowany natywny SQLite** (`expo-sqlite` z obsługą synchronicznych transakcji i FTS5), trwałe dane niepodlegające automatycznemu czyszczeniu pamięci przeglądarki. | **Dojrzały natywny SQLite** (`sqflite` / `drift` z FTS5). | Brak natywnego SQLite (tylko IndexedDB lub SQLite-WASM na OPFS); na iOS system może usunąć dane witryny po okresie nieaktywności. |
| **Moduły natywne do modelu i mowy na urządzeniu** | **Czyste mostki w Expo Modules API** pisane bezpośrednio w Swift (Apple Foundation Models + `SFSpeechRecognizer`) i Kotlin (ML Kit GenAI + `SpeechRecognizer`) z typowaniem TypeScript. | Możliwe przez Method Channels / Pigeon (Swift + Kotlin), podobny nakład pracy po stronie natywnej. | **Brak dostępu** do Apple Foundation Models oraz Android AICore z poziomu przeglądarki internetowej. |
| **Publikacja w sklepach i sprzedaż Pro** | **Pełna obecność w App Store i Google Play**, obsługa StoreKit 2 / Google Play Billing, Universal Links / App Links (w tym płynne przekierowania z Zoomni). | **Pełna obecność w App Store i Google Play**, obsługa płatności natywnych i głębokich linków. | **Brak obecności w App Store** (Apple odrzuca opakowane strony WWW wytyczną 4.2); utrudniona sprzedaż planu Pro jako produktu mobilnego. |
| **Kompetencje zespołu (PHP, JS) i współdzielenie kodu** | **Wysoka zgodność**: ten sam język ekosystemu (JS/TS) co frontend Aikwarium i **bezpośrednie współdzielenie silnika `engine.js`** oraz złotych testów zgodności Node <-> PHP. | **Niska zgodność**: wymaga wprowadzenia trzeciego języka (**Dart**) i ręcznego przepisania oraz utrzymywania trzeciej kopii reguł Doradcy i zgodności obsady (PHP + JS + Dart). | **Najwyższa zgodność** (obecny stos Blade + JS), zero osobnych kompilacji mobilnych. |

### 4.2. Rekomendacja technologiczna

Rekomendujemy **Expo (React Native z TypeScriptem, w trybie Expo Prebuild / Development Builds)**:
1. Spełnia cel sprzedażowy właściciela (pełnoprawna obecność w Apple App Store i Google Play, natywne skanowanie EAN w ułamku sekundy, systemowe rozpoznawanie mowy i dostęp do modeli systemowych na urządzeniu oraz niezawodne powiadomienia lokalne i push na iOS).
2. Pozwala **bezpośrednio wykorzystać istniejący silnik JS (`resources/js/creator/engine.js`)** po wydzieleniu czystych reguł od warstwy DOM, dzięki czemu unikamy utrzymywania trzeciej implementacji algorytmów punktacji i zgodności w Darcie, a istniejące złote testy w Node pilnują zgodności 1:1 między serwerem PHP a telefonem.
3. Istniejącą warstwę **PWA pozostawiamy bez rozbudowy** jako lekkie wsparcie dla osób korzystających z serwisu wyłącznie w przeglądarce telefonu (bez duplikowania w niej lokalnej bazy SQLite).

---

## 5. Architektura API (`/api/v1`) i synchronizacja offline

### 5.1. Zasada delegacji do domeny

Kontrolery w `app/Http/Controllers/Api/V1/*` są wyłącznie cienkimi adapterami HTTP (`CLAUDE.md`): walidują kształt wejścia, odczytują aktora z tokenu Sanctum, budują typowane DTO i delegują wykonanie do istniejących akcji `App\Domain\*\Actions\*` (granica pilnowana przez `tests/Architecture/ArchTest.php`: zakaz używania `App\Http` wewnątrz `App\Domain`). Wszystkie błędy `4xx` i `5xx` korzystają ze wspólnej koperty JSON `App\Http\Api\ApiError` i `App\Exceptions\Handler`, a kwoty pieniężne są zawsze liczbami całkowitymi w groszach (`int`).

### 5.2. Lista zasobów i endpointów MVP (`/api/v1`)

| Grupa | Metoda i ścieżka | Dostęp (`Feature`) | Delegacja do domeny i przeznaczenie |
|---|---|---|---|
| **Start i uwierzytelnianie** | `GET /api/v1/bootstrap` | Publiczny | Minimalna wymagana wersja aplikacji (`X-Min-App-Version`), aktualny `ConsentVersion`, bieżąca wersja paczki katalogu, flagi wsparcia NLU per platforma, cennik i limity Free/Pro, status integracji Zoomni. |
| | `POST /api/v1/auth/register` | Gość (limity IP) | `RegisterAccount`: rejestracja konta Free (`Tank`), zapis zgód i wysyłka e-maila aktywacyjnego po `afterCommit`. |
| | `POST /api/v1/auth/token` | Gość (limity IP + e-mail) | Wydanie tokenu urządzenia Sanctum (`abilities: ['mobile:aquarist']`) wyłącznie dla konta z potwierdzonym e-mailem i bez blokady, z wpisem w `activity_log` i bez ujawniania istnienia konta. |
| | `DELETE /api/v1/auth/token` | Zalogowany | Wylogowanie bieżącego urządzenia: natychmiastowe usunięcie użytego tokenu Sanctum i powiązanego tokenu push. |
| | `GET /api/v1/auth/devices`, `DELETE /api/v1/auth/devices/{id}`, `DELETE /api/v1/auth/devices` | Zalogowany | Lista aktywnych urządzeń na koncie, odłączenie pojedynczego urządzenia oraz „Wyloguj wszędzie” (odwołanie wszystkich tokenów konta). |
| | `GET /api/v1/me`, `PATCH /api/v1/me` | Zalogowany | Profil (`name`, `city`, `tier`, `fishroom_ends_at`), mapa uprawnień z `ResolveAccess`, stan okresu próbnego (`trial`) oraz aktualne limity Free/Pro (`limits`); aktualizacja nazwy i opcjonalnego miasta. |
| | `POST /api/v1/pro/trial`, `DELETE /api/v1/pro/trial` | Zalogowany (`ProTrialPolicy`) | Jednorazowe uruchomienie okresu próbnego Pro bez karty (`StartProTrial`) oraz natychmiastowa rezygnacja jednym żądaniem (`CancelProTrial`), z wpisem audytu `activity('access')`. |
| | `POST /api/v1/consents` | Zalogowany | Zapis akceptacji aktualnej wersji regulaminu i polityki prywatności (`SettingKey::ConsentVersion`). |
| **Baza wiedzy i EAN** | `GET /api/v1/kb/bundle`, `GET /api/v1/kb/bundle/{version}` | Zalogowany / Gość (`MobileFullBundle` dla Pro) | Manifest (`version`, `size_bytes`, `generated_at`, `sha256`) oraz pobranie buforowanej paczki JSON (`ETag` / `304` przy `If-None-Match`; wariant `basic` dla Free/gościa i `full` z opisami dla Pro przez `ResolveAccess`, słownik synonimów, wyłącznie zweryfikowane `RecordSpec`, odświeżanie po zmianie partii). |
| | `GET /api/v1/barcodes/{code}` | `PublicOffers` (także gość z limitem zapytań) | Walidacja `EanNumber` (12 lub 13 cyfr), odczyt `StructuredSpecs::findByEan` (wariant opakowania: ilość, jednostka, etykieta; dawkowanie wyłącznie ze zweryfikowanej specyfikacji z dowodem `Evidence`; przeciwwskazania oraz opcjonalna kontrola obsady dla `?tank_id=`), propozycje ofert z dostawą (`PublicOffers`) albo `404 barcode_not_found` („Nie znamy tego kodu.”) z możliwością wpisu ręcznego. |
| | `GET /api/v1/catalog/search?q=`, `GET /api/v1/catalog/{area}/{id}` | Gość / Zalogowany (`PublicOffers` / `TankHitDescription`) | `SearchCatalog` i `CatalogSynonyms` (nazwy polskie, łacińskie, synonimy, ID, EAN) oraz karta rekordu z dowodami `Evidence`, zweryfikowaną `StructuredSpec` i zdjęciami tylko gdy dopuszczone do publikacji. |
| **Zbiorniki i obsada** | `GET /api/v1/tanks`, `POST /api/v1/tanks` | `TankView` / `TankAdd` | Lista zbiorników właściciela (`id`, `name`, `type`, `volume_liters`, `size_band`, skrót `latest_measurement` oraz `meta` limitu); szybkie tworzenie (`name`, `type`, `volume_liters` z wyliczeniem `size_band` przez `TankBand::forLiters`, a bez litrów wymagane `size_band`) pod blokadą użytkownika z kontrolą `TankLimit` (`403 tank_limit`). |
| | `GET /api/v1/tanks/{tank}`, `PATCH /api/v1/tanks/{tank}`, `DELETE /api/v1/tanks/{tank}` | `TankView` | Szczegóły zbiornika (`livestock` i `equipment` tylko do odczytu, `latest_measurement`), edycja nazwy, parametrów i `volume_liters` (`UpdateTank` z przeliczeniem `size_band`), usunięcie własnego zbiornika (`DeleteTank`); cudzy zbiornik zawsze `404 resource_not_found`. |
| | `GET /api/v1/tanks/{tank}/compatibility` | `CompatibilityCheck` | `CheckLivestockFit`: porównanie katalogowe obsady i sprzętu z tablicą dowodów `Evidence`. |
| | `POST /api/v1/tanks/{tank}/livestock`, `PATCH .../{item}`, `DELETE .../{item}` | `TankView` | `AddToLivestock` (z kluczem operacji i potwierdzeniem uwag różnicy pasm), zmiana ilości i usuwanie. |
| | `POST /api/v1/tanks/{tank}/equipment`, `DELETE .../{item}` | `TankView` | Dodawanie i usuwanie wyposażenia zbiornika z kontrolą `EquipmentLimit`. |
| **Pomiary i kalendarz** | `POST /api/v1/tanks/{tank}/measurements` | `MeasurementWrite` | `SaveMeasurement` (z `idempotency_key`, `measured_at` z urządzenia, `method`, `source`, `calibration_status`; powtórzenie klucza zwraca ten sam pomiar z kodem `200` zamiast `201`) + zwrot `measurement` z ostrzeżeniami i aktualnego raportu `BuildWaterHints` (`water_hints`). |
| | `GET /api/v1/tanks/{tank}/water-hints` | `WaterHints` | `BuildWaterHints`: porównanie ostatniego pomiaru z obsadą, dowody `Evidence` i warunkowy preparat z kontrolą przeciwwskazań (`null`, gdy brak pomiarów). |
| | `GET /api/v1/tanks/{tank}/measurements`, `GET /api/v1/tanks/{tank}/trends?days=7\|30\|90` | `MeasurementHistory` / `MeasurementTrends` | Historia odczytów przez `ListMeasurements` (Free: ostatnie 30 dni zgodnie z `SettingKey::MeasurementHistoryDays`, Pro: pełna historia bez limitu dni) oraz wyliczenie trendów `BuildMeasurementTrends` w oknach z `SettingKey::MeasurementTrends` (bez dostępu `403 fishroom_required`). |
| | `GET /api/v1/reminders`, `POST /api/v1/reminders`, `GET /api/v1/tanks/{tank}/reminders`, `POST /api/v1/tanks/{tank}/reminders`, `PATCH /api/v1/reminders/{id}`, `DELETE /api/v1/reminders/{id}` | `Reminders` (`ReminderPolicy`) | Kalendarz i przypomnienia zbiorników (filtry `?tank_id=`, `?from=RRRR-MM-DD`, `?to=RRRR-MM-DD`, `?include_completed=`; Free: do 3 aktywnych na koncie z `SettingKey::ReminderLimit`, Pro: bez limitu); pozycje ponad limit po zakończeniu Pro są tylko do odczytu z możliwością anulowania; walidacja dat od `2000-01-01` do maksymalnie roku w przód. |
| | `POST /api/v1/reminders/{id}/complete`, `POST /api/v1/reminders/occurrences/{id}/complete` | `Reminders` (`ReminderPolicy`) | Idempotentne oznaczenie wykonania badania lub czynności z nagłówkiem `Idempotency-Key` (lub polem `idempotency_key`, powtórka nie dubluje wykonania) i wygenerowanie kolejnego terminu cyklicznego (zablokowane dla przypomnień tylko do odczytu). |
| | `GET /api/v1/reminders/suggestions?tank_id=`, `GET /api/v1/tanks/{tank}/reminder-suggestions` | `ReminderSuggestions` | `SuggestReminders`: podpowiedzi rodzajów przypomnień wyłącznie w Pro i wyłącznie z jawnym dowodem `Evidence` z bazy wiedzy (obsada, sprzęt oraz ostatni pomiar wykraczający poza zakres bazy wiedzy; brak dowodu = brak podpowiedzi). |
| | `GET /api/v1/tanks/{tank}/journal`, `POST /api/v1/tanks/{tank}/journal`, `DELETE /api/v1/tanks/{tank}/journal/{entry}` | `Journal` (`JournalEntryPolicy`) | Dziennik zbiornika (paginacja `page`/`per_page` do 100, dodanie wpisu w Pro, usunięcie własnego wpisu); po zakończeniu Pro zapisane wcześniej wpisy pozostają dostępne w trybie tylko do odczytu z możliwością usunięcia. |
| **Moje zapasy** | `GET /api/v1/supplies`, `POST /api/v1/supplies` | `TankSupplies` (`TankSupplyPolicy`) | Lista aktywnych zapasów użytkownika (filtr `?tank_id=`, cudzy zbiornik `404`), wyliczenie `SupplyForecast` wyłącznie ze zweryfikowanego dawkowania producenta i litrażu zbiornika (brak litrażu: „brak danych: uzupełnij litraż zbiornika”), dowód `Evidence` i propozycja najtańszej oferty z dostawą („Dostawa od X zł”, `PublicOffers`, bez limitu w Free). Zapis przez `SaveSupply` z `opened_at` i wariantem z EAN; bez zweryfikowanego dawkowania zapis bez prognozy z ręcznym terminem przypomnienia `manual_reminder_on`, w limicie `SettingKey::Supplies` (Free: 5, Pro: bez limitu; nadmiarowe po Pro tylko do odczytu). |
| | `PATCH /api/v1/supplies/{supply}`, `DELETE /api/v1/supplies/{supply}` | `TankSupplies` | Aktualizacja parametrów własnego zapasu (`UpdateSupply`: ilość, `opened_at`, interwał przy zweryfikowanym dawkowaniu, `manual_reminder_on`, preferowany sklep) oraz archiwizacja (`ArchiveSupply`); cudzy zapas zawsze `404 resource_not_found`. |
| | `POST /api/v1/supplies/{supply}/events` | `TankSupplies` | `RecordSupplyEvent` (`use`: „Zastosowałem”, `restock`: „Otwórz nowe opakowanie”) z `idempotency_key` (body lub nagłówek `Idempotency-Key`, powtórzenie zwraca `200` zamiast `201`) i `occurred_at` z kolejki offline; cudzy zapas zawsze `404 resource_not_found`. |
| **Asystent i plany** | `POST /api/v1/assistant/parse` | `AssistantQuery` (`AssistantPolicy`) | `ParseAssistantQuery` + `AssistantQueryParser`: deterministyczny parser regułowy zamieniający pytanie tekstowe na ustrukturyzowany JSON 8 intencji z §3.3 (albo `unknown` z prośbą o doprecyzowanie), egzekwujący dzienny limit z `SettingKey::AssistantDailyLimit` (Free: 3 pytania/dzień, Pro: bez limitu; `403 assistant_daily_limit`); bez zapisu treści zapytań w bazie ani logach. |
| | `POST /api/v1/advisor/check` | `CompatibilityCheck` (Zalogowany) | Zgodność listy gatunków i pasm zbiornika (lub wskazanego `tank_id`) przez silnik `Compatibility` / `CheckLivestockFit` z tablicą dowodów `Evidence`. |
| | `POST /api/v1/advisor/guided`, `POST /api/v1/advisor/verify`, `POST /api/v1/advisor/together` | `GuidedAdvisor` / `PublicTogether` | `RunGuidedAdvisor`, `VerifyRecord` i porównanie 2-8 gatunków w przypiętej partii katalogu. |
| | `GET /api/v1/tanks/{tank}/advisor-ranking` | `TankRanking` | Ranking gatunków dla zapisanego zbiornika z liczbą uwag zgodności. |
| | `POST /api/v1/calculators/{name}` | Gość / Zalogowany (`Calculators` / `Redfield`) | `volume` (`CalculateTankVolume`), `stocking` (`CalculateStocking`), `dosage` (`CalculateDosage`), `co2` (`EstimateCo2`, dostępne też dla gościa) oraz `redfield` (`CalculateRedfield`, wymaga tokenu), z jawną nazwą wzoru `formula_name` w odpowiedzi. |
| | `GET /api/v1/plans`, `POST /api/v1/plans`, `GET /api/v1/plans/{plan}`, `PATCH /api/v1/plans/{plan}`, `DELETE /api/v1/plans/{plan}`, `POST /api/v1/plans/{plan}/items`, `POST /api/v1/plans/{plan}/simulate`, `GET /api/v1/plans/{plan}/shopping-list`, `POST /api/v1/plans/{plan}/convert` | `TankPlan` (`PublicOffers` dla listy zakupów) | `CreatePlan`, `UpdatePlan`, `DeletePlan`, `ChangePlanItem`, `BuildPlanReport`, `SimulatePlanStock` (symulacja zmian obsady na kopii w pamięci bez zapisu do bazy), `BuildShoppingList` oraz idempotentne `ConvertPlanToTank`; limity szkiców z `SettingKey::PlanLimit` (Free: 1, Pro: bez limitu; `403 plan_limit`), cudzy plan `404 resource_not_found`. |
| **Zakupy i konto** | `GET /api/v1/cart`, `POST /api/v1/cart/items`, `PATCH /api/v1/cart/items/{offer}`, `DELETE /api/v1/cart/items/{offer}`, `POST /api/v1/cart/accept-prices`, `POST /api/v1/cart/submit` | `ShopCart` | `ListCart`, `SuggestCartAdditions` (próg darmowego dowozu i wysyłki), `ChangeCart`, `AcceptCartPrices` (komunikat i akceptacja zmienionej ceny przed wysyłką) oraz atomowe `SubmitCart` z nagłówkiem `Idempotency-Key` (powtórka zwraca `200` z tym samym zamówieniem bez duplikatu). |
| | `GET /api/v1/orders`, `GET /api/v1/orders/{order}`, `POST /api/v1/orders/{order}/close`, `POST /api/v1/orders/{order}/accept-adjustment`, `POST /api/v1/orders/{order}/reorder`, `POST /api/v1/orders/{order}/review` | `ShopCart` | Lista i szczegóły zamówień klienta (w tym `ean13` i 6-cyfrowy `pickup_code` dla gotowego zamówienia opłaconego online, dane sprzedawcy Omnibus, brak cudzych danych osobowych), zamknięcie gdy dozwolone (`CloseOrder`), akceptacja korekty ilości (`AcceptOrderAdjustment`), ponowne dodanie do koszyka (`ReorderOrder`) i opinia wyłącznie po odbiorze (`SubmitReview` + `ReviewPolicy`); cudze zamówienie zawsze `404 resource_not_found`. |
| | `GET /api/v1/watches`, `POST /api/v1/watches`, `DELETE /api/v1/watches/{watch}`, `DELETE /api/v1/watches/{area}/{id}` | `RecordWatch` | `ListRecordWatches`, `WatchRecord` i `UnwatchRecord` („Daj znać, gdy będzie dostępne”) z limitem aktywnych obserwacji Free/Pro z `SettingKey::ShopWatch`; cudza obserwacja zwraca `404 resource_not_found`. |
| | `GET /api/v1/partner-offers`, `POST /api/v1/partner-offers/handoff` | `PublicOffers` | Pobranie ofert uzupełniających z Zoomni (przez backend) i wygenerowanie podpisanego linku przekierowania / koszyka z rejestracją kliknięcia w `Tracking`. |
| | `POST /api/v1/privacy/export`, `DELETE /api/v1/me` | `OwnData` / `DeleteAccount` | `ExportAccount` (ten sam eksport JSON co na stronie, wspólny limit częstotliwości `SettingKey::ExportIntervalMinutes`, kod `429 rate_limit_exceeded` z `Retry-After`, `Cache-Control: private, no-store`, dostępny także przy nieaktualnych zgodach) oraz `DeleteAccount`. |
| | `GET /api/v1/push/devices`, `POST /api/v1/push/devices`, `DELETE /api/v1/push/devices`, `DELETE /api/v1/push/devices/{id}`, `GET /api/v1/notification-preferences`, `PATCH /api/v1/notification-preferences` | `PushNotifications` (`MobilePushDevicePolicy`) | Rejestracja i wyrejestrowanie tokenu urządzenia Expo (`expo_token`, `platform`, `device_name`) w tabeli `mobile_push_devices` powiązanej z kontem i tokenem API (automatyczne czyszczenie przy wylogowaniu i usunięciu konta), wysyłka przez `ExpoPushChannel` w `NotificationGate` (cisza nocna, limit dzienny, preferencje, ustawienie `SettingKey::MobilePush` domyślnie wyłączone) oraz zarządzanie tematami powiadomień (`Topic`). |

### 5.3. Synchronizacja offline, konflikty i paczka danych bazy wiedzy

Przyjmujemy najprostszy model synchronizacji, który pokrywa realne scenariusze bez dostępu do sieci (szafka pod akwarium w piwnicy, sklep zoologiczny w galerii handlowej bez zasięgu) i nie wprowadza złożonej replikacji wielokierunkowej:

1. **Co przechowujemy lokalnie w SQLite na telefonie:**
   - aktywną paczkę bazy wiedzy z indeksem pełnotekstowym SQLite FTS5 po znormalizowanych nazwach (`Catalog::fold`), synonimach, kodach EAN i identyfikatorach rekordów,
   - ostatnią zsynchronizowaną migawkę zbiorników użytkownika, obsady, wyposażenia, ostatnich pomiarów, aktywnych pozycji „Moje zapasy”, przypomnień z najbliższych 30 dni oraz szkiców planów,
   - lokalną kolejkę wychodzącą (`offline_outbox`) wyłącznie dla operacji zdarzeniowych i szkicowych: zapis pomiaru wody (`SaveMeasurement`), użycie dawki lub otwarcie opakowania (`RecordSupplyEvent`), wykonanie przypomnienia (`CompleteReminder`), wpis dziennika oraz edycja szkicu planu.
2. **Czego świadomie nie wykonujemy offline:** składania zamówień (`SubmitCart`), płatności online, akceptacji zmian cen w koszyku oraz sprawdzania stanów magazynowych „Na stanie” w sklepach Aikwarium i Zoomni. Bez sieci ekran koszyka i ofert pokazuje czytelny stan offline z ostatnio zapamiętaną zawartością wyłącznie do wglądu.
3. **Rozwiązywanie konfliktów:**
   - **Zdarzenia dopisujące (pomiary, użycia dawki, wykonanie przypomnienia):** brak konfliktów nadpisywania. Każde zdarzenie dostaje na telefonie `UUIDv4` jako `idempotency_key` (klucz operacji) oraz rzeczywisty czas wykonania (`measured_at` / `occurred_at`). Istniejące tabele `water_measurements` i `tank_supply_events` obsługują już `idempotency_key` i sortują zdarzenia po czasie wykonania, więc dosłanie zaległych wpisów po odzyskaniu sieci przelicza `SupplyForecast` dokładnie i bez duplikatów.
   - **Zasoby edytowalne (zbiornik, przypomnienie, szkic planu):** zapis przekazuje oczekiwaną wersję (`version` albo skrót `creatorRevision` z `TankPlan`). Przy odpowiedzi `409 Conflict` aplikacja pobiera aktualny stan z serwera; dla szkicu planu pozwala użytkownikowi wybrać zachowanie wersji lokalnej lub serwerowej, a dla usuniętego zbiornika/zapasu oznacza wpis kolejki jako nieaktualny i informuje użytkownika zamiast zapętlać ponowienia.
   - **Zmiana uprawnień w trakcie pracy offline (np. wygaśnięcie planu Pro):** ostatecznym źródłem prawdy pozostaje `ResolveAccess` na serwerze; jeśli żądanie z kolejki zostanie odrzucone kodem `403 fishroom_required`, treść wpisu (np. notatka z dziennika) zostaje zachowana lokalnie na telefonie jako szkic, bez utraty danych wpisanych przez użytkownika.
4. **Wersjonowanie i aktualizacja paczki bazy wiedzy offline (`MobileCatalogBundle`):**
   - Rozszerzamy wzorzec `CreatorBundle` (`app/Domain/Advisor/CreatorBundle.php`): na dysku serwera budowany jest niezmienny plik paczki o wersji `"{batchId}-{hash12}"`, odświeżany automatycznie po aktywacji partii `kb:import`, weryfikacji lub wyłączeniu `RecordSpec`, zmianie zatwierdzonych zdjęć oraz zmianie ustawień Doradcy (`SettingChanged`).
   - Paczka zawiera wyłącznie rekordy aktywnej partii oraz wyłącznie specyfikacje o statusie `RecordSpecStatus::Verified` (z pełnymi polami `evidenceQuote`, `sourceKind`, `sourceRef`, kodami EAN, dawkami, wariantami opakowań i przeciwwskazaniami).
   - Ze względu na mały rozmiar tekstowy katalogu (wariant podstawowy Free: ok. 150-300 KB po kompresji gzip; wariant pełny Pro z opisami gatunków: ok. 0,8-1,5 MB po kompresji gzip) przy zmianie wersji aplikacja pobiera cały nowy plik w tle i podmienia tabele katalogowe w jednej transakcji SQLite (bez podatnych na błędy łat różnicowych). Miniatury zdjęć są pobierane na żądanie i buforowane na dysku telefonu z limitem rozmiaru (np. 100 MB LRU).

---

## 6. Bezpieczeństwo API dla aplikacji

### 6.1. Stan obecny w projekcie (punkt wyjścia)

- Pakiet `laravel/sanctum` (`^4.5`) jest zainstalowany i używany obecnie wyłącznie do obsługi tokenów sklepów w `/api/v1/shop/*` (`Shop` jako `tokenable`, zakresy uprawnień `stock:*`, `orders:*`, `webhooks:manage`, osobne limity zapytań `LimitShopApiRate`, limit rozmiaru ciała żądania `LimitApiPayloadSize` oraz idempotencja `RequireApiIdempotency`).
- Model `App\Models\User` nie posiada jeszcze cechy `HasApiTokens` i nie wystawia tokenów dla urządzeń użytkowników.
- W `config/sanctum.php` ustawienie `'expiration'` ma wartość `null` (tokeny sklepów nie mają globalnego wygasania z bezczynności).
- Uwierzytelnianie dwuskładnikowe (2FA aplikacją z kodami odzyskiwania) obowiązuje wyłącznie administratorów logujących się do panelu `/admin`.

### 6.2. Wymagania bezpieczeństwa pierwszego pakietu API

1. **Logowanie aplikacji i wydawanie tokenu (`POST /api/v1/auth/token`):**
   - Endpoint przyjmuje `email`, `password` oraz nazwę urządzenia `device_name` (np. `iPhone 15`, `Pixel 8`, wymagany ciąg 1-100 znaków) i obsługuje także migrację starszych skrótów haseł przez istniejący `LegacyAwareHasher`.
   - Wydawany token Sanctum (`personal_access_tokens.tokenable_type = User::class`, osobny prefiks `akw_app_` odróżniający go od `akw_shop_`) otrzymuje **wyłącznie uprawnienie aplikacji akwarysty (`abilities = ['mobile:aquarist']`)**. Middleware `EnsureMobileApiToken` wymaga `tokenable instanceof User` oraz `tokenCan('mobile:aquarist')`, więc token sklepu nigdy nie zadziała na `/api/v1/*`, a token aplikacji mobilnej nigdy nie da dostępu do `/api/v1/shop/*` ani do uprawnień administratora `/admin`.
   - Token może uzyskać **wyłącznie konto z potwierdzonym adresem e-mail (`hasVerifiedEmail()`) oraz bez blokady (`!$user->isSuspended()` i pozytywna decyzja `ResolveAccess` dla `Feature::Login`)**.
   - **Brak ujawniania istnienia konta przy logowaniu:** nieistniejący e-mail, błędne hasło, niepotwierdzony adres e-mail oraz zawieszone konto zwracają dokładnie ten sam kod HTTP `401` (`unauthenticated`) i ten sam ogólny komunikat (np. *„Nieprawidłowy adres e-mail lub hasło albo konto nie jest aktywne.”*). Gdy konto o podanym e-mailu nie istnieje, akcja wykonuje weryfikację hasła względem stałego skrótu zastępczego (*dummy hash*), wyrównując czas odpowiedzi.
   - **Limity prób logowania:** dwa niezależne liczniki `RateLimiter` sterowane ustawieniem `SettingKey::MobileApi`: osobny limit per adres IP (`HMAC-SHA256(ip, app.key)`) oraz osobny limit per znormalizowany adres e-mail (`HMAC-SHA256(lower(email), app.key)`). Przekroczenie któregokolwiek zwraca HTTP `429` (`rate_limit_exceeded`) z nagłówkiem `Retry-After`.
   - **Dziennik aktywności (`spatie/laravel-activitylog`):** wydanie tokenu urządzenia, ręczne odwołanie tokenu („Wyloguj”, „Wyloguj wszędzie”) oraz zablokowanie prób logowania po przekroczeniu progu są rejestrowane w `activity_log` (log `mobile_auth`: użytkownik, `token_id`, nazwa urządzenia, skrót IP - nigdy hasło ani pełny sekret tokenu).
2. **Wygaśnięcie przesuwane (sliding expiration) i maksymalny wiek tokenu:**
   - W `config/sanctum.php` pozostawiamy `'expiration' => null`, dzięki czemu **tokeny sklepów (`/api/v1/shop/*`) działają całkowicie bez zmian**.
   - Czas życia tokenów `User` kontroluje aplikacja przez wersjonowane ustawienie `SettingKey::MobileApi`:
     - **Wygasanie z bezczynności:** przy wydaniu tokenu zapisujemy `expires_at = now()->addDays($idleDays)` (domyślnie **60 dni** bez użycia). Przy każdym uwierzytelnionym żądaniu middleware odrzuca token z `expires_at <= now()`, a dla ważnego tokenu przesuwa `last_used_at` oraz `expires_at` o kolejne `idle_days` (z odciążeniem zapisu nie częściej niż raz na 60 sekund, aby równoległe żądania nie blokowały wiersza).
     - **Twardy maksymalny wiek:** przesunięte `expires_at` nigdy nie może przekroczyć `created_at->addDays($maxAgeDays)` (np. domyślnie **365 dni** w `SettingKey::MobileApi['token_max_age_days']`). Po osiągnięciu maksymalnego wieku token wygasa bezwzględnie i wymaga ponownego zalogowania.
     - Zadanie harmonogramu raz dziennie czyści wygasłe rekordy `User` z `personal_access_tokens`.
3. **Odwołanie tokenów (revocation) w aplikacji i na stronie WWW:**
   - Wylogowanie w aplikacji (`DELETE /api/v1/auth/token`) usuwa bieżący token urządzenia.
   - Zarówno w widoku **„Moje konto” na stronie WWW (`/moje-konto`)**, jak i w API (`GET /api/v1/auth/devices`, `DELETE /api/v1/auth/devices/{id}`, `DELETE /api/v1/auth/devices`) użytkownik widzi listę aktywnych urządzeń (nazwa, data utworzenia, ostatnie użycie) z możliwością odłączenia pojedynczego urządzenia oraz przyciskiem **„Wyloguj wszędzie”** usuwającym wszystkie tokeny konta.
   - **Automatyczne i natychmiastowe odwołanie wszystkich tokenów konta** (`$user->tokens()->delete()` w tej samej transakcji bazodanowej) wykonują:
     - zmiana hasła (`App\Domain\IdentityAccess\Actions\ChangePassword`),
     - reset hasła (`App\Http\Controllers\Auth\PasswordController`),
     - zablokowanie / zawieszenie konta przez administratora (`App\Domain\IdentityAccess\Actions\ChangeAccess` dla `AccessChangeKind::Suspended`),
     - usunięcie konta (`App\Domain\IdentityAccess\Actions\DeleteAccount`).
4. **Usunięcie konta bezpośrednio z aplikacji:**
   - Spełniając wymóg Apple App Store i Google Play, endpoint `DELETE /api/v1/privacy/account` wywołuje istniejącą akcję `DeleteAccount` (po weryfikacji bieżącego hasła i potwierdzenia `USUŃ`, z dedykowanym limitem prób), usuwając dane prywatne, pseudonimizując zamówienia i odwołując wszystkie tokeny oraz subskrypcje push.
5. **Bezpieczeństwo na telefonie i w transporcie:**
   - Token urządzenia jest przechowywany **wyłącznie w `iOS Keychain` (`AfterFirstUnlockThisDeviceOnly`) / `Android Keystore` za pośrednictwem `expo-secure-store`**, nigdy w niezaszyfrowanym `AsyncStorage` ani w tabelach SQLite.
   - Komunikacja odbywa się **wyłącznie przez HTTPS** (na serwerze aktywny nagłówek HSTS w `SecurityHeaders`; w konfiguracji natywnej iOS i Android zablokowany ruch jawny HTTP poza lokalnym środowiskiem deweloperskim).
   - Kod i zasoby aplikacji mobilnej nie zawierają **żadnych sekretów serwerowych** ani kluczy dostępowych do usług zewnętrznych.
   - **Druga runda zabezpieczeń:** limit gościa liczony wyłącznie po `HMAC(ip)` (nigdy po `installation_id`), a na kosztownych trasach (paczka wiedzy, wyszukiwarka, kalkulatory, skaner EAN) dodatkowy limit `guest_expensive_per_minute` w `SettingKey::MobileApi`; `q` do 80 i `city` do 60 znaków, limit wyników w zapytaniu; kalkulator obsady do 30 pozycji tylko ze skalarami; `opened_at` i `occurred_at` po 2000-01-01 i najpóźniej jutro; ten sam `idempotency_key` z innym rodzajem lub czasem zdarzenia daje `409 idempotency_conflict`; w kontroli zgodności ilość do 1000 i identyfikator do 64 znaków; link wypisania z e-maila wygasa (`unsubscribe_link_days` w `SettingKey::NotificationPolicy`, domyślnie 60), GET pokazuje potwierdzenie, a wypisuje dopiero POST z CSRF.
6. **Ochrona każdego endpointu API:**
   - autoryzacja przez `ResolveAccess` (egzekwowanie poziomu Free / Pro i limitów) oraz `Policy` / bramki własności modułów (`Aquarium\Access`, `Shops\Access` - cudzy zasób zwraca zawsze `404 resource_not_found`),
   - limity zapytań `RateLimiter` kluczowane po `token_id` (z nagłówkami `X-RateLimit-*` i `Retry-After`),
   - walidacja wejścia i mapowanie na typowane DTO przed wywołaniem akcji domeny,
   - limit rozmiaru ciała żądania (`LimitApiPayloadSize`, np. domyślnie 128 KB dla żądań mobilnych JSON z `SettingKey::MobileApi` -> `413 payload_too_large`),
   - idempotencja oparta o klucz operacji (`idempotency_key` / `Idempotency-Key`) dla wszystkich zapisów z kolejki offline oraz składania koszyka.
7. **Mechanizmy świadomie odłożone poza MVP (kolejne etapy):**
   - atestacja integralności urządzenia i instancji aplikacji (**Apple App Attest** oraz **Google Play Integrity API**),
   - opcjonalne uwierzytelnianie dwuskładnikowe (2FA) dla kont akwarystów,
   - przypinanie certyfikatu TLS (*certificate pinning* - odłożone, aby uniknąć ryzyka zablokowania starszych kompilacji aplikacji przy automatycznej rotacji certyfikatów).

### 6.3. Obowiązkowe testy bezpieczeństwa API (`tests/Feature/MobileApi/MobileApiSecurityTest.php`)

1. **Token wygasły i odwołany:** odrzucenie żądania kodem `401` po przekroczeniu czasu bezczynności (`Carbon::setTestNow()`), po przekroczeniu maksymalnego wieku od `created_at`, po wylogowaniu pojedynczego urządzenia oraz po „Wyloguj wszędzie”; potwierdzenie przesuwania `expires_at` przy aktywności i nienaruszalności tokenów `Shop`.
2. **Cudzy zasób (ochrona przed IDOR):** próba odczytu, modyfikacji lub usunięcia cudzego zbiornika, pomiaru, zapasu, przypomnienia, planu, zamówienia oraz cudzego urządzenia na liście tokenów zwraca `404 resource_not_found`.
3. **Brak uprawnienia (`abilities` i poziom konta):** użycie tokenu `Shop` na `/api/v1/me` (`401`), użycie tokenu `User` na `/api/v1/shop/status` (`401`), token bez zdolności `mobile:aquarist` (`403`), wywołanie funkcji Pro przez konto Free (`403 fishroom_required`) oraz brak dostępu tokenem mobilnym do operacji administracyjnych.
4. **Limit prób logowania i brak enumeracji kont:** identyczny status `401` i treść błędu dla nieistniejącego adresu e-mail, błędnego hasła, niepotwierdzonego e-maila i zawieszonego konta; blokada `429` po przekroczeniu progu prób zarówno dla tego samego IP, jak i dla tego samego adresu e-mail z różnych IP.
5. **Natychmiastowe odwołanie po zdarzeniach bezpieczeństwa:** potwierdzenie, że aktywny wcześniej token urządzenia zwraca `401` natychmiast po zmianie hasła (`ChangePassword`), resecie hasła, zawieszeniu konta przez admina (`ChangeAccess`) oraz usunięciu konta (`DeleteAccount`).

---

## 7. Integracja z Zoomni (wyłącznie przez API, bez wspólnej bazy)

### 7.1. Granica systemowa i podział ról

Aikwarium i Zoomni pozostają dwoma odrębnymi systemami informatycznymi i prawnymi:
- **zero dostępu do wspólnej bazy danych**, zero współdzielonych sesji i zero bezpośrednich wywołań z aplikacji mobilnej do wewnętrznych usług Zoomni z zaszytym sekretem,
- aplikacja mobilna rozmawia wyłącznie z `/api/v1/partner-offers*` na serwerze Aikwarium, a serwer Aikwarium komunikuje się z API partnerskim Zoomni przez kontrakt `App\Domain\Shops\Contracts\ExternalPartnerOffers` (`ZoomniClient`),
- w ujęciu produktowym **lokalne sklepy Aikwarium** są pierwszym wyborem dla żywych ryb, krewetek, ślimaków, wrażliwych roślin oraz natychmiastowego odbioru osobistego / dowozu lokalnego tego samego dnia, natomiast **Zoomni** uzupełnia propozycję zakupu o szeroki katalog wysyłkowy produktów paczkowanych (pokarmy, nawozy, uzdatniacze, testy, sprzęt i akcesoria identyfikowane kodem EAN), szczególnie wtedy, gdy w mieście użytkownika brak oferty stacjonarnej lub użytkownik woli dostawę do automatu paczkowego.

```mermaid
sequenceDiagram
    participant App as "Aplikacja mobilna Aikwarium"
    participant API as "Serwer Aikwarium (/api/v1)"
    participant Zoomni as "API Partnerskie Zoomni"

    App->>API: GET /api/v1/barcodes/4004218294561 (Bearer token User)
    API->>API: StructuredSpecs::findByEan + PublicOffers::forEan (lokalne sklepy)
    API->>Zoomni: POST /partner/v1/offers/lookup {eans: ["4004218294561"]} (klucz serwerowy, cache 10 min, timeout 2 s)
    Zoomni-->>API: Oferty Zoomni (cena, Omnibus 30 dni, koszt dostawy, dostępność)
    API-->>App: Rekord bazy wiedzy + dowód Dlaczego? + oferty Aikwarium + oferty Zoomni
    App->>API: POST /api/v1/partner-offers/handoff {items: [{ean, qty}]}
    API->>API: Zapis nieosobowego click_id w module Tracking
    API->>Zoomni: POST /partner/v1/carts (pozycje + click_id, bez danych osobowych)
    Zoomni-->>API: Podpisany checkout_url (ważny 24 h)
    API-->>App: checkout_url (otwarcie aplikacji lub strony Zoomni)
    Zoomni->>API: POST /api/v1/webhooks/zoomni/conversions (podpis HMAC-SHA256, click_id, status, kwota, prowizja)
```

### 7.2. Zakres wymiany danych i odporność na awarie

1. **Pobieranie katalogu i cen pod propozycję zakupu (`POST /partner/v1/offers/lookup`):**
   - klucz łączenia produktów to zwalidowany kod **EAN-13 / EAN-8 / UPC-A** (a pomocniczo opcjonalna mapa `(area, legacy_id) -> zoomni_sku` administrowana po stronie Aikwarium),
   - odpowiedź Zoomni zawiera: identyfikator oferty/produktu w Zoomni, nazwę handlową i gramaturę, cenę efektywną brutto w groszach, najniższą cenę z 30 dni przed obniżką (wymóg dyrektywy Omnibus przy oznaczaniu promocji), najniższy koszt dostawy, stan dostępności oraz docelowy adres produktu,
   - wyniki są buforowane w pamięci podręcznej Aikwarium po kluczu EAN (TTL z `SettingKey::ZoomniIntegration`, domyślnie 10 minut). Klient HTTP ma sztywny limit czasu `2 s` (`withoutRedirecting()`) oraz wyłącznik awaryjny: awaria lub opóźnienie Zoomni nigdy nie blokuje skanera ani ekranu zapasów - aplikacja zwraca wówczas same oferty sklepów Aikwarium.
2. **Przekierowanie pojedynczej oferty lub przekazanie koszyka (`handoff`):**
   - dla pojedynczego zapasu kończącego się w szafce serwer Aikwarium wydaje podpisany link przekierowania do karty produktu w Zoomni (obsługiwany przez Universal Links / App Links, jeśli użytkownik ma zainstalowaną aplikację Zoomni, lub w przeglądarce systemowej),
   - dla wielopozycyjnej listy zakupów planu akwarium (pozycje paczkowane z kodem EAN) serwer Aikwarium wywołuje `POST /partner/v1/carts` w Zoomni, tworząc nieosobowy szkic koszyka i zwracając aplikacji jednorazowy `checkout_url`, pod którym użytkownik finalizuje dostawę i płatność bezpośrednio w Zoomni.

### 7.3. Tożsamość użytkownika, rozliczenia prowizyjne i prywatność

1. **Tożsamość użytkownika:** domyślnie konta w Aikwarium i Zoomni są całkowicie rozdzielone. Przejście do zakupu nie tworzy konta w Zoomni ani nie przesyła danych logowania. Jeżeli w kolejnym etapie właściciel zdecyduje się na funkcję „Połącz konto z Zoomni” (np. dla wspólnych benefitów dostawy lub automatycznego odznaczania uzupełnionego zapasu po odebraniu paczki), zostanie ona zrealizowana standardowym protokołem **OAuth 2.0 z PKCE**, z ekranem jawnej zgody użytkownika i przyciskiem rozłączenia kont w ustawieniach prywatności.
2. **Afiliacja i prowizja:** każde przejście z Aikwarium do Zoomni rejestruje w module `App\Domain\Tracking` unikalny identyfikator `click_id` (ULID). Po opłaceniu zamówienia (oraz przy ewentualnym anulowaniu lub zwrocie konsumenckim) Zoomni wywołuje na serwerze Aikwarium webhook `POST /api/v1/webhooks/zoomni/conversions` zabezpieczony podpisem `X-Zoomni-Signature` (`HMAC-SHA256` ze znacznikiem czasu, analogicznie do standardu z `26-api-integracji-sklepow.md` §6.2). Ładunek zawiera wyłącznie `click_id`, identyfikator rozliczenia, status, wartość zamówienia w groszach i kwotę prowizji.
3. **Prywatność i RODO na styku z Zoomni:**
   - zapytania serwerowe o ceny i dostępność po kodzie EAN są całkowicie anonimowe (nie zawierają `user_id`, e-maila, numeru telefonu, adresu IP klienta ani składu jego zbiorników),
   - przy wygenerowaniu `checkout_url` przekazywane są wyłącznie kody EAN, ilości oraz nieosobowy `click_id`,
   - każda oferta zewnętrzna ma w interfejsie wyraźne oznaczenie *„Oferta w serwisie Zoomni - sprzedaż i dostawę realizuje Zoomni”*; Aikwarium i Zoomni występują jako niezależni administratorzy danych osobowych.

---

### 7a. Logowanie przez Google i Apple

- Ekran logowania i rejestracji pokazuje „Kontynuuj z Google” (Android i iOS) oraz natywny przycisk „Zaloguj się przez Apple” (tylko iOS), wyłącznie gdy `GET /api/v1/bootstrap` zwraca `social_login.google` lub `social_login.apple` jako `true`.
- Aplikacja pobiera token ID (`@react-native-google-signin/google-signin`, `expo-apple-authentication`), wysyła go na `POST /api/v1/auth/social` i dalej obsługuje sesję jak po zwykłym logowaniu, wraz z przepływem zgód. Anulowanie przez użytkownika nie pokazuje błędu.
- Zmienne aplikacji: `EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID`, `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`; w `app.json` wtyczka Google ma `iosUrlScheme` do uzupełnienia odwróconym identyfikatorem klienta iOS. Wymaga to nowej kompilacji natywnej aplikacji (zmiana wtyczek i uprawnień).


### 7b. Logowanie przez Google i Apple: kroki właściciela

Kod jest gotowy, a oba dostawcy są wyłączone. Aby włączyć:

1. Google Cloud Console: projekt, ekran zgody OAuth (nazwa, adres strony, polityka prywatności), potem trzy klienty OAuth:
   - Aplikacja internetowa: autoryzowany URI przekierowania `https://<domena>/logowanie/google/powrot` (to `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`; ten sam identyfikator służy w aplikacji jako `EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID`),
   - Android: nazwa pakietu `pl.aikwarium.app` i odcisk SHA-1 klucza podpisującego (osobny dla kompilacji debug, EAS i sklepu Google Play); identyfikator do `GOOGLE_ANDROID_CLIENT_ID`,
   - iOS: bundle id `pl.aikwarium.app`; identyfikator do `GOOGLE_IOS_CLIENT_ID` i `EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID`, a jego odwrócona postać (`com.googleusercontent.apps.<numer>`) do `iosUrlScheme` w `mobile/app.json`.
2. Apple Developer: App ID `pl.aikwarium.app` z włączoną funkcją Sign in with Apple; Services ID (np. `pl.aikwarium.web`) z domeną strony i adresem powrotu `https://<domena>/logowanie/apple/powrot` (to `APPLE_CLIENT_ID`); klucz Sign in with Apple, z którego powstaje plik `.p8` (`APPLE_KEY_ID`, `APPLE_PRIVATE_KEY` jako bezwzględna ścieżka do pliku na serwerze); Team ID (`APPLE_TEAM_ID`); `APPLE_REDIRECT_URI` równy adresowi powrotu; `APPLE_IOS_BUNDLE_ID=pl.aikwarium.app`.
3. Wpisać wartości w `.env` na serwerze (strona działa tylko przez HTTPS), a następnie w panelu admina włączyć ustawienia „Logowanie przez Google” i „Logowanie przez Apple”.
4. Zbudować aplikację natywnie od nowa (EAS lub `expo run`), bo doszły moduły natywne.
## 8. Prywatność na urządzeniu i RODO

1. **Zgody i brak śledzenia reklamowego:**
   - przy rejestracji i po każdym podniesieniu `SettingKey::ConsentVersion` obowiązują te same wersjonowane oświadczenia co w serwisie webowym (akceptacja Regulaminu, potwierdzenie zapoznania się z Polityką prywatności, oświadczenie o ukończeniu 18 lat, dobrowolna zgoda na newsletter z pełną historią w tabeli `consents`),
   - aplikacja mobilna **nie zawiera zewnętrznych SDK reklamowych ani analitycznych śledzących użytkownika między aplikacjami**, nie pobiera identyfikatorów reklamowych IDFA / GAID i nie wymaga wyświetlania systemowego okna śledzenia ATT na iOS.
2. **Dane przechowywane w telefonie:**
   - token uwierzytelniający Sanctum spoczywa wyłącznie w sprzętowym magazynie szyfrowanym systemu (`iOS Keychain` z flagą `AfterFirstUnlockThisDeviceOnly` oraz `Android Keystore` przez `expo-secure-store`),
   - w lokalnej bazie SQLite nigdy nie zapisujemy haseł, sekretów ani danych płatniczych; przy wylogowaniu oraz usunięciu konta aplikacja czyści wpis w `SecureStore`, usuwa prywatne tabele SQLite i opróżnia kolejkę offline,
   - bezpośrednio w aplikacji dostępny jest ekran **„Moje konto -> Prywatność”** realizujący zarówno eksport danych do pliku JSON (`ExportAccount`), jak i **pełne usunięcie konta w aplikacji** (`DeleteAccount` po potwierdzeniu hasłem i słowem `USUŃ`).
3. **Kamera i mikrofon:**
   - prośba o uprawnienie systemowe do aparatu pojawia się dopiero przy pierwszym użyciu „Skanuj kod EAN”, a o mikrofon i systemowe rozpoznawanie mowy - dopiero przy pierwszym dotknięciu ikony mikrofonu w Asystencie (*just-in-time*),
   - klatki obrazu z aparatu i próbki głosu są przetwarzane na urządzeniu; aplikacja **nigdy nie zapisuje zdjęć ani nagrań głosowych na dysku i nie wysyła obrazu ani dźwięku na serwer** (na serwer trafia wyłącznie odczytany kod EAN albo zwalidowane zapytanie tekstowe/JSON),
   - odmowa dostępu do kamery lub mikrofonu nie blokuje żadnej funkcji (dostępne jest ręczne wpisanie cyfr EAN i tekstu).
4. **Powiadomienia lokalne i push:**
   - zgoda systemowa na powiadomienia jest pytana kontekstowo, a preferencje są sterowane per temat (`Topic`: przypomnienia, kończące się zapasy, dostępność obserwowanych produktów, wiadomości i statusy zamówień),
   - treść powiadomień push nie zawiera danych osobowych na zablokowanym ekranie telefonu,
   - tokeny push urządzenia są usuwane przy wylogowaniu, usunięciu konta oraz automatycznie po wygaśnięciu subskrypcji.
5. **Całkowity brak śledzenia lokalizacji (także w tle):**
   - aplikacja **nie deklaruje w manifeście iOS ani Android żadnych uprawnień lokalizacji GPS / sieciowej** (ani podczas używania aplikacji, ani w tle),
   - dobór ofert „w okolicy” opiera się wyłącznie na opcjonalnej nazwie miasta wpisanej ręcznie przez użytkownika w ustawieniach konta (`users.city`), z możliwością wyczyszczenia w dowolnej chwili.

---

## 9. Plan etapów i pakiety prac

Każdy pakiet backendowy przechodzi pełną lokalną bramkę jakości `composer check` (Pint, Larastan poziom 6, testy Golden i Feature/Unit/Arch na dedykowanej bazie testowej kopii roboczej) i nie narusza granic modułów w `app/Domain`.

```mermaid
flowchart LR
    p1["Pakiet 1: Bezpieczny szkielet API v1 (Sanctum) i szkielet Expo (START OD RAZU)"] --> p2["Pakiet 2: Paczka katalogu offline, Doradca i parser regułowy JSON"]
    p2 --> p3["Pakiet 3: Asystent głosowy i mostek modelu systemowego na urządzeniu (iOS / Android)"]
    p1 --> p4["Pakiet 4: Zbiorniki, szybki pomiar, analiza wody i kolejka offline"]
    p2 --> p5["Pakiet 5: Skaner EAN, warianty opakowań i Moje zapasy"]
    p4 --> p6["Pakiet 6: Kalendarz badań, dziennik i natywny kanał push"]
    p5 --> p6
    p4 --> p7["Pakiet 7: Plany, koszyk Aikwarium, zamówienia i eksport konta"]
    p1 --> p8["Pakiet 8 (Etap 2): Subskrypcje Pro i publikacja w App Store / Google Play"]
    p7 --> p8
    p5 --> p9["Pakiet 9 (Etap 2): Integracja API z Zoomni i rozliczenia afiliacyjne"]
    p7 --> p9
```

### Etap 1: MVP aplikacji mobilnej (bezpieczne API, Asystent JSON, Zbiorniki, Skaner i Koszyk Aikwarium)

#### Pakiet 1 (pierwszy pakiet - gotowy do wykonania od razu): Bezpieczny szkielet API v1 z Sanctum i szkielet aplikacji mobilnej
- **Zakres:**
  - *Backend:* dodanie `HasApiTokens` na `App\Models\User` (prefiks `akw_app_`, zdolność `mobile:aquarist`); klucz `SettingKey::MobileApi` (`enabled`, `min_app_version`, `token_idle_days: 60`, `token_max_age_days: 365`, `max_payload_bytes`, limity zapytań i logowania); `POST /api/v1/auth/token` (tylko potwierdzony e-mail i nieblokowane konto, stały komunikat bez ujawniania istnienia konta, limity prób per IP i per e-mail, zapis w `activity_log`); przesuwane wygasanie tokenów `User` bez zmiany `config/sanctum.php` i tokenów `Shop`; lista aktywnych urządzeń i „Wyloguj wszędzie” zarówno w `/moje-konto` (WWW), jak i w API (`GET/DELETE /api/v1/auth/devices*`, `DELETE /api/v1/auth/token`); automatyczne odwołanie wszystkich tokenów przy zmianie hasła (`ChangePassword`), resecie hasła (`PasswordController`), zawieszeniu konta (`ChangeAccess`) i usunięciu konta (`DeleteAccount`); endpoint usunięcia konta z aplikacji `DELETE /api/v1/privacy/account`; endpointy `GET /api/v1/bootstrap`, `POST /api/v1/auth/register`, `GET/PATCH /api/v1/me`, `POST /api/v1/consents`.
  - *Aplikacja mobilna:* inicjalizacja projektu Expo (React Native + TypeScript) w `mobile/`, tokeny stylistyczne z przewodnika UI/UX, zapis tokenu wyłącznie w `expo-secure-store` (Keychain / Keystore), wyłączenie ruchu jawnego HTTP, lokalny `expo-sqlite`, ekrany logowania, zgód, 5-zakładkowej nawigacji dolnej oraz ekran konta z listą urządzeń, „Wyloguj wszędzie” i usuwaniem konta.
- **Pliki i obszary:** `app/Models/User.php`, `app/Domain/Settings/SettingKey.php`, `app/Domain/IdentityAccess/Actions/{ChangePassword,ChangeAccess,DeleteAccount,ExportAccount}.php`, `app/Http/Controllers/Auth/PasswordController.php`, `app/Http/Controllers/AccountController.php`, `resources/views/account.blade.php`, `app/Http/Middleware/EnsureMobileApiToken.php`, `bootstrap/app.php`, `routes/{api.php,api_mobile.php,web.php}`, `app/Http/Controllers/Api/V1/{BootstrapController,AuthTokenController,MeController,ConsentApiController,PrivacyApiController}.php`, katalog `mobile/`.
- **Testy:** `tests/Feature/MobileApi/MobileApiSecurityTest.php` (token wygasły z bezczynności i maksymalnego wieku, odwołany pojedynczo i przez „Wyloguj wszędzie”, ochrona IDOR -> `404`, rozdział uprawnień `Shop` vs `User` i Free vs Pro, limity prób logowania per IP i e-mail, brak enumeracji kont, odwołanie po zmianie/resecie hasła, blokadzie i usunięciu konta, `SettingsTest`, zielony `ArchTest`) oraz `tsc --noEmit` w `mobile/`.
- **Zależności:** brak (`laravel/sanctum` i `ApiError` są już w repozytorium).

#### Pakiet 2: Wersjonowana paczka bazy wiedzy offline, Doradca i deterministyczny parser Asystenta (schemat JSON + Plan B)
- **Zakres:** `MobileCatalogBundle` i `ExportMobileBundle` (paczka podstawowa Free i pełna Pro z opisami, słownik synonimów nazw, wyłącznie zweryfikowane `RecordSpec`), endpointy `/api/v1/kb/bundle/*`, `/api/v1/catalog/*`, `/api/v1/advisor/*`, `/api/v1/calculators/*` oraz `POST /api/v1/assistant/parse` (`AssistantQueryParser` budujący JSON dla 8 intencji z §3.3); współdzielenie czystego silnika `resources/js/creator/engine.js`; w aplikacji: walidator schematu JSON, deterministyczne dopasowanie nazw do rekordów w SQLite FTS5, karta potwierdzenia *„Zrozumiałem: ...”* z edytowalnymi chipami, pytania doprecyzowujące na przyciskach oraz ekrany wyników z dowodem „Dlaczego?”.
- **Pliki i obszary:** `app/Domain/Advisor/{MobileCatalogBundle.php,AssistantQueryParser.php,Actions/ExportMobileBundle.php}`, `app/Providers/AppServiceProvider.php`, `app/Http/Controllers/Api/V1/{KnowledgeBundleController,CatalogApiController,AdvisorApiController,AssistantParseController,CalculatorApiController}.php`, `resources/js/creator/engine.js`, `mobile/src/features/{kb,advisor,assistant,calculators}/*`.
- **Testy:** `AssistantQueryParserTest` (pełna tabela 10 przypadków regresji z §3.6), `MobileBundleAndAdvisorTest` (`ETag`/`304`, Free vs Pro, brak niezweryfikowanych `RecordSpec`), złote testy zgodności silnika JS z PHP w Node.
- **Zależności:** Pakiet 1.

#### Pakiet 3: Asystent głosowy i natywny mostek modelu systemowego na urządzeniu (iOS / Android)
- **Zakres:** weryfikacja obsługi języka polskiego i listy zgodnych urządzeń na iOS (`FoundationModels`) i Androidzie (`ML Kit GenAI` / `AICore`); integracja systemowego rozpoznawania mowy na urządzeniu (mikrofon -> tekst bez wysyłki audio); natywny moduł Expo Modules API w Swift (`@Generable` guided generation) i Kotlin (prompt few-shot + walidacja JSON) zwracający dokładnie ten sam schemat JSON co Pakiet 2, sterowany flagami platformowymi z `/api/v1/bootstrap` (automatyczny fallback do parsera regułowego z Pakietu 2 na nieobsługiwanych urządzeniach lub przy braku `pl-PL`).
- **Pliki i obszary:** `mobile/modules/on-device-translator/{ios,android,src}/*`, `mobile/src/features/assistant/voiceAndModel.ts`, flagi w `SettingKey::MobileApi`.
- **Testy:** testy jednostkowe walidatora schematu na uszkodzonych odpowiedziach JSON (przejście do przycisków doprecyzowujących bez zgadywania) oraz przejście zestawu 10 pytań po polsku z §3.6 na fizycznych urządzeniach testowych iOS i Android.
- **Zależności:** Pakiet 2.

#### Pakiet 4: Zbiorniki, obsada, szybki pomiar, analiza wody, trendy i kolejka offline
- **Zakres:** endpointy `/api/v1/tanks/*` oraz `/api/v1/tanks/{tank}/measurements*` i `/water-hints` delegujące do akcji `Aquarium` i `BuildWaterHints`, lokalna kolejka wychodząca `offline_outbox` w SQLite (klucz operacji `idempotency_key` i czas `measured_at`), ekrany Pulpitu dnia, Zbiorników, Zgodności obsady, Szybkiego pomiaru, podpowiedzi wody (z warunkowym preparatem i `ContraindicationGuard`) oraz wykresów trendów 7/30/90 dni (Pro).
- **Pliki i obszary:** `app/Http/Controllers/Api/V1/{TankApiController,LivestockApiController,EquipmentApiController,MeasurementApiController}.php`, `mobile/src/features/{tanks,measurements,sync}/*`.
- **Testy:** `MobileTankAndMeasurementsTest` (IDOR -> `404`, limit 1 zbiornika w Free vs wiele w Pro, idempotencja `SaveMeasurement` z kolejki offline, bramka `fishroom_required` dla historii i trendów, dowody `Evidence` i blokady preparatu w `WaterHints`).
- **Zależności:** Pakiet 1 (może powstawać równolegle z Pakietem 2).

#### Pakiet 5: Skaner kodów kreskowych (EAN), warianty opakowań i „Moje zapasy”
- **Zakres:** rozszerzenie `RecordSpecValidator` i `StructuredSpecs` o warianty opakowań z własnymi kodami EAN (`packages`) i opcjonalny `interval_days` z etykiety producenta **(wdrożone w `RecordSpecValidator`, `StructuredSpecs::findByEan` z obsługą `packages` oraz par UPC-A/EAN-13, akcesorze `StructuredSpec::packages()` i formularzu `RecordSpecResource`; kontrakt `GET /api/v1/barcodes/{code}` bez zmian)**; rozszerzenie `SaveSupply` i `TankSupply` o datę otwarcia `opened_at` (`balance_at`) oraz zapis zapasu bez automatycznej prognozy (gdy rekord nie ma zweryfikowanego dawkowania w `StructuredSpecs`) z ręcznym terminem przypomnienia od użytkownika; endpointy `/api/v1/barcodes/{code}` i `/api/v1/supplies*`; natywny skaner kamery (`expo-camera` + walidacja `EanNumber` + wpis ręczny) oraz ekran „Moje zapasy” z prognozą `SupplyForecast`, dowodem z etykiety i propozycją zakupu.
- **Pliki i obszary:** migracja pomocnicza na `tank_supplies` (ręczny termin kontroli zapasu), `app/Domain/KnowledgeBase/{RecordSpecValidator.php,Contracts/StructuredSpecs.php,Data/StructuredSpec.php}`, `app/Domain/Aquarium/{Actions/SaveSupply.php,Data/SupplyData.php,Models/TankSupply.php}`, `app/Http/Controllers/Api/V1/{BarcodeApiController,SupplyApiController}.php`, `mobile/src/features/{scanner,supplies}/*`.
- **Testy:** `MobileBarcodeAndSuppliesTest` (skan EAN z dawkowaniem -> `SupplyForecast` + `Evidence` + przeciwwskazania; skan karmy bez dawkowania -> komunikat „brak danych dawkowania producenta w bazie” i zapis ręcznego przypomnienia; brak `volume_liters` -> „brak danych: uzupełnij litraż zbiornika”; limit 5 pozycji w Free vs 50 w Pro).
- **Zależności:** Pakiet 1 i Pakiet 2.

#### Pakiet 6: Kalendarz badań, dziennik i natywny kanał powiadomień push
- **Zakres:** tabela `mobile_push_devices` powiązana z użytkownikiem i tokenem API oraz kanał `ExpoPushChannel` / `ExpoPushTransport` w module `Notifications` (sterowany ustawieniem `SettingKey::MobilePush`, domyślnie wyłączony, przechodzący przez `NotificationGate` dla `SendDueReminders` i `SendLowStockNotices` z jednym powiadomieniem o niskim stanie na epizod uzupełnienia); endpointy `/api/v1/reminders*` (kalendarz z filtrami, CRUD, idempotentne wykonanie z `Idempotency-Key`, podpowiedzi z obsady, sprzętu i pomiarów tylko w Pro i tylko z dowodem z bazy wiedzy), `/api/v1/tanks/{tank}/journal*` (paginacja, dodanie, usunięcie, po końcu Pro tylko do odczytu), `/api/v1/push/devices*` i `/api/v1/notification-preferences` **(backend API v1 wdrożony)**; po stronie aplikacji mobilnej lokalne planowanie powiadomień (`expo-notifications`) i ekrany Kalendarza badań, Dziennika oraz Preferencji powiadomień.
- **Pliki i obszary:** migracje `reminder_occurrences` (`idempotency_key`) i `mobile_push_devices`, `app/Domain/Settings/SettingKey.php` (`MobilePush`), `app/Domain/Notifications/{Models/MobilePushDevice.php,Models/MobilePushPlatform.php,Policies/MobilePushDevicePolicy.php,Contracts/MobilePushDevices.php,Actions/{Register,Unregister,List}MobilePushDevice*.php,ExpoPushChannel.php,ExpoPushTransport.php}`, `app/Domain/Aquarium/{Policies/JournalEntryPolicy.php,Actions/{UpcomingReminders,CompleteReminder,SuggestReminders,ListJournalEntries,SaveJournalEntry,DeleteJournalEntry,SendDueReminders,SendLowStockNotices}.php}`, `app/Http/Controllers/Api/V1/{ReminderApiController,JournalApiController,PushDeviceApiController}.php`, `mobile/src/features/{calendar,notifications}/*`.
- **Testy:** `tests/Feature/MobileApi/MobileRemindersAndPushTest.php` (idempotencja wykonania z `Idempotency-Key`, podpowiedzi z pomiarów tylko w Pro i tylko z dowodem z bazy wiedzy, limit Free, dziennik z paginacją i trybem tylko do odczytu po Pro, jedno powiadomienie o niskim stanie na epizod uzupełnienia, czyszczenie tokenów push przy wylogowaniu i usunięciu konta, cisza nocna, limit dzienny i brak wysyłki przy wyłączonym kanale z `Http::fake` i `Http::preventStrayRequests`).
- **Zależności:** Pakiet 4 i Pakiet 5.

#### Pakiet 7: Planowanie zbiorników, koszyk Aikwarium, zamówienia i eksport danych konta
- **Zakres:** endpointy `/api/v1/plans*` (lista, utworzenie, podgląd, edycja, usunięcie, pozycje, symulacja zmian obsady na kopii bez zapisu, lista zakupów, konwersja w zbiornik), `/api/v1/cart*` (podgląd, dodanie, zmiana ilości, usunięcie, akceptacja zmian cen, atomowa wysyłka z `Idempotency-Key`), `/api/v1/orders*` (lista, szczegóły z `ean13` i `pickup_code`, anulowanie gdy dozwolone, akceptacja korekty, ponowne zamówienie, ocena sklepu po odbiorze), `/api/v1/watches*` (lista, dodanie, usunięcie po ID lub parze obszar/ID z limitem `SettingKey::ShopWatch`) oraz `POST /api/v1/privacy/export` (`ExportAccount` z limitem `SettingKey::ExportIntervalMinutes`); w aplikacji ekrany Planowania, Koszyka, Zamówień i ustawień prywatności.
- **Pliki i obszary:** `app/Domain/Aquarium/{Actions/UpdatePlan.php,Actions/SimulatePlanStock.php,Data/PlanSimulationReport.php}`, `app/Domain/Shops/Actions/UnwatchRecord.php`, `app/Http/Api/{MobilePlanPayload,MobileShopPayload}.php`, `app/Http/Controllers/Api/V1/{PlanApiController,CartApiController,CustomerOrderApiController,WatchApiController,PrivacyApiController}.php`, `routes/api_mobile.php`, `mobile/src/features/{plans,cart,orders,privacy}/*`.
- **Testy:** `MobileCartAndOrdersTest` (atomowa wysyłka `SubmitCart` z `Idempotency-Key`, zmiana ceny wymaga akceptacji, progi dostawy, `ean13` i `pickup_code`, anulowanie gdy dozwolone, opinia tylko po odbiorze, cudze zamówienie `404`, gość `401`) oraz `MobilePlansAndWatchesTest` (CRUD planów, symulacja bez zapisu, lista zakupów, limity planów `PlanLimit` i obserwacji `ShopWatch` Free/Pro, limit częstotliwości eksportu `ExportIntervalMinutes`, cudze zasoby `404`, gość `401`).
- **Zależności:** Pakiet 1 i Pakiet 4.

### Etap 2: Subskrypcje Pro i integracja z Zoomni

#### Pakiet 8: Płatności i odnawianie planu Pro (`Fishroom`) oraz wydanie do sklepów
- **Zakres:** rozszerzenie modelu nadań `Fishroom` o źródło płatności i wersję ustawień cennika, weryfikacja serwerowych powiadomień subskrypcyjnych Apple App Store (StoreKit 2) i Google Play Billing (oraz płatności webowej), ekran porównania Free vs Pro i zarządzania subskrypcją w aplikacji, konfiguracja Universal Links / App Links i metadanych publikacji w sklepach.
- **Pliki i obszary:** migracja historii nadań `Fishroom`, `app/Domain/IdentityAccess/Actions/*`, `app/Http/Controllers/Api/V1/SubscriptionWebhookController.php`, `mobile/src/features/subscription/*`.
- **Testy:** testy przyznania, przedłużenia, anulowania i wygaśnięcia planu Pro z `Carbon::setTestNow()`, idempotencja webhooków operatorów, zachowanie dostępu do istniejących zbiorników po powrocie do Free.
- **Zależności:** Pakiet 1, Pakiet 7 oraz decyzja właściciela o cenniku i kanałach płatności.

#### Pakiet 9: Integracja API z Zoomni (oferty, koszyk partnerski i postback prowizji)
- **Zakres:** ustawienie `SettingKey::ZoomniIntegration`, kontrakt `ExternalPartnerOffers` i adapter `ZoomniClient` (cache, timeout 2 s, wyłącznik awaryjny), zapis kliknięć `click_id` w `App\Domain\Tracking`, odbiornik podpisanych webhooków konwersji `HMAC-SHA256`, prezentacja ofert Zoomni w skanerze EAN, „Moich zapasach” i liście zakupów planu.
- **Pliki i obszary:** `app/Domain/Settings/SettingKey.php`, `app/Domain/Shops/Contracts/ExternalPartnerOffers.php`, `app/Domain/Shops/Partner/ZoomniClient.php`, `app/Domain/Tracking/*`, `app/Http/Controllers/Api/V1/{PartnerOfferController,ZoomniWebhookController}.php`, `mobile/src/features/partner-offers/*`.
- **Testy:** `ZoomniIntegrationContractTest` z `Http::fake()` i `Http::preventStrayRequests()` (dopasowanie po EAN, brak danych osobowych w zapytaniach katalogowych i koszykowych, natychmiastowy fallback do ofert Aikwarium przy błędzie `503`/timeout Zoomni, weryfikacja podpisu HMAC i idempotencja rozliczenia prowizji).
- **Zależności:** Pakiet 5, Pakiet 7 oraz uzgodniony kontrakt endpointów po stronie Zoomni.

---

## 10. Ryzyka i decyzje do podjęcia przez właściciela

### 10.1. Główne ryzyka i sposoby ograniczenia

1. **Brak lub ograniczona obsługa języka polskiego przez Apple Intelligence i Gemini Nano (oraz wąska lista zgodnych telefonów):** przed wdrożeniem Pakietu 3 weryfikujemy rzeczywiste wsparcie `pl-PL` i jakość ekstrakcji polskich ułamków oraz przeczeń na obu platformach. *Plan B:* brak płatnego tłumaczenia - na platformach i telefonach bez obsługi polskiego od pierwszego dnia działa deterministyczny parser regułowy (`POST /api/v1/assistant/parse` + lokalny JS) z pytaniami doprecyzowującymi na gotowych przyciskach i kartą potwierdzenia „Zrozumiałem: ...”.
2. **Niskie pokrycie kodów EAN i dawkowania w `catalog_record_specs` na starcie:** jeśli użytkownik zeskanuje produkt nieopisany jeszcze kodem EAN, skaner nie pokaże karty od razu. *Ograniczenie:* priorytetowa weryfikacja w `/admin` 80-100 najpopularniejszych preparatów i pokarmów przed publikacją aplikacji oraz płynne przejście do wyszukiwarki po nazwie i ręcznego przypomnienia.
3. **Prowizje (15-30%) i reguły recenzji Apple App Store / Google Play dla planu Pro:** sprzedaż funkcji cyfrowej w aplikacji podlega regułom sklepów mobilnych. *Ograniczenie:* programy obniżonej prowizji 15% dla małych firm oraz wspólny model nadań `Fishroom` obsługujący zakup w aplikacji i na stronie WWW.
4. **Rozbieżność ocen między trybem offline a serwerem:** ryzyko innej oceny zgodności na telefonie niż w serwisie WWW. *Ograniczenie:* wspólny silnik JS pokryty złotymi testami zgodności z PHP w `composer check` oraz ponowna weryfikacja serwerowa przy każdym zapisie.
5. **Chwilowa niedostępność API Zoomni:** mogłaby spowolnić ekran zapasów. *Ograniczenie:* wywołania wyłącznie przez serwer Aikwarium z pamięcią podręczną, limitem 2 s i wyłącznikiem awaryjnym.

### 10.2. Krótka lista decyzji dla właściciela

1. **Cennik i kanały zakupu planu Pro (`Fishroom`):** zatwierdzenie ceny miesięcznej i ewentualnej rocznej oraz decyzja, czy sprzedajemy Pro bezpośrednio przez płatności Apple / Google w aplikacji (prowizja 15%), wyłącznie przez stronę WWW (z ograniczeniami linkowania w iOS), czy w obu kanałach równolegle.
2. **Zakres prognozy końca zapasu w planie Free (`Tank`):** potwierdzenie rekomendacji, że w Free automatyczna prognoza z etykiety i alert push działają w ramach limitu **5 aktywnych pozycji w 1 zbiorniku** (aby napędzać zamówienia w Aikwarium i Zoomni także wśród użytkowników bezpłatnych), czy też automatyczna prognoza ma być zarezerwowana wyłącznie dla Pro (a w Free tylko skaner z ręcznym przypomnieniem).
3. **Kolejność prezentacji ofert przy kończącym się zapasie (Aikwarium vs Zoomni):** potwierdzenie reguły domyślnej: najpierw preferowany sklep użytkownika w Aikwarium oraz dostępne oferty „Na stanie” w jego mieście, a obok/poniżej oferty wysyłkowe sklepów Aikwarium i oferty Zoomni posortowane po łącznej cenie z dostawą (bez płatnego wpływu na dopasowanie merytoryczne).
4. **Model integracji kont i prowizji z Zoomni na start:** potwierdzenie startu od bezkontowego przekierowania / przekazania koszyka z rozliczeniem afiliacyjnym po serwerowym postbacku `click_id` (bez łączenia kont użytkowników w Etapie 1; opcjonalne OAuth2 dopiero w kolejnym etapie).
5. **Konta wydawnicze i miejsce kodu aplikacji mobilnej:** założenie firmowych kont Apple Developer Program i Google Play Console oraz decyzja, czy katalog `mobile/` prowadzimy w obecnym repozytorium (łatwiejsze współdzielenie silnika `engine.js` i wspólne testy zgodności), czy w osobnym repozytorium.
