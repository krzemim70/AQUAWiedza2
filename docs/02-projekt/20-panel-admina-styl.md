# Projekt przebudowy panelu administratora i panelu sklepu w stylu Filament Demo Shop


Stan: projekt do wdrożenia; wzorzec: Filament Demo Shop.
## Stan wyjściowy repozytorium względem wcześniejszych przeglądów

Porównanie aktualnego kodu z przeglądem `docs/00-prompty/logs/AO2.raport.md` oraz specyfikacją `docs/00-prompty/logs/BC.raport.md` pokazuje dokładny stan prac:

- **Na `master` są już wdrożone**: część 1 porządków z `AO2.raport.md` (`APP_LOCALE=pl`, `brandName`, 3 grupy nawigacji i ikony w `/admin`, bramki `Gate`, potwierdzenia akcji i strefy czasowe w `app/Providers/Filament/AdminPanelProvider.php`) oraz zasób redakcji specyfikacji `app/Filament/Resources/RecordSpecs/RecordSpecResource.php`.
- **Gotowe na osobnych gałęziach (jeszcze niescalone z `master`)**:
  - *Pakiet 1 z `BC.raport.md`* (filtry, wyszukiwanie, układ 320 px, podgląd wsparcia `ViewOrder`) — zatwierdzony na gałęzi `krok/admin-filtry`.
  - *Pakiet 3 z `BC.raport.md`* (metadane SEO, podgląd wyniku wyszukiwania, przekierowania 301, sekcje mapy strony w `app/Filament/Resources/SeoEntries/SeoEntryResource.php` i `app/Filament/Resources/SeoRedirects/SeoRedirectResource.php`) — zatwierdzony na gałęzi `krok/admin-seo` (bieżąca kopia `aquawiedza-v2-konta`).
- **Jeszcze niewdrożone**: *Pakiet 2 z `BC.raport.md`* (pulpit zadań operatora i dziennik audytu `/admin/audyt`), *Pakiet 4 z `BC.raport.md`* (kampanie promocyjne i `/promocje`) oraz wszystkie elementy wzorca **Filament Demo Shop** w obu panelach (`/admin` i `/panel-sklepu`).

---

## 1. Wzorce z Filament Demo Shop do przeniesienia

Wzorcem referencyjnym jest [demo.filamentphp.com/shop](https://demo.filamentphp.com/shop) oraz repozytorium [`filamentphp/demo` (gałąź `5.x`)](https://github.com/filamentphp/demo/tree/5.x). Poniższa tabela zestawia konkretne pliki źródłowe demo z lukami w naszych panelach (`app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/Filament/ShopPanelProvider.php`, `app/Filament/**`).

| Wzorzec w `filamentphp/demo` (`5.x`) | Pliki referencyjne w demo | Stan obecny w Aikwarium | Co przenosimy (z uwagą o Filament 5.12) |
|---|---|---|---|
| **Powłoka panelu, motyw, skróty i dzwonek** | `app/Providers/Filament/AdminPanelProvider.php` | Domyślny `Color::Amber` obcy marce, brak logo/faviconu, brak zwijania paska bocznego, brak skrótów `Ctrl+K` i dzwonka powiadomień | Paleta marki Aikwarium (`#176b68`), `viteTheme`, lokalny font `Inter` (`latin-ext`), `brandLogo`, `sidebarCollapsibleOnDesktop()`, `unsavedChangesAlerts()`, `globalSearchKeyBindings(['command+k', 'ctrl+k'])`, `databaseNotifications()` |
| **Pulpit z filtrem dat, mini-wykresami i wykresami** | `app/Filament/Pages/Dashboard.php`, `Widgets/StatsOverviewWidget.php`, `Widgets/OrdersChart.php`, `Widgets/CustomersChart.php`, `Widgets/LatestOrders.php` | W `/admin` nadal `FilamentInfoWidget`; w `/panel-sklepu` brak wykresów i listy nowych zamówień | Własny `Dashboard` z `HasFiltersForm` (`filtersForm(Schema $schema)`), karty `Stat` z `->chart([...])`, po 2 wykresy `ChartWidget` oraz `TableWidget` ostatnich zamówień i błędów kolejki |
| **Nawigacja z grupami i licznikami spraw** | `Shop/OrderResource.php` (`getNavigationBadge`, `getNavigationBadgeColor`) | Grupy są tylko w `/admin`; w `/panel-sklepu` płaska lista bez grup i większości ikon; zero liczników w obu panelach | Grupy i ikony w `/panel-sklepu`; liczniki spraw wymagających działania (`warning`/`danger`/`info`) w obu panelach |
| **Globalne wyszukiwanie** | `Shop/OrderResource.php`, `ProductResource.php`, `CustomerResource.php` (`$recordTitleAttribute`, `getGloballySearchableAttributes`, `getGlobalSearchResultDetails`) | Nieaktywne — żaden zasób nie deklaruje atrybutów wyszukiwania | Wyszukiwanie globalne w kluczowych zasobach z detalami wyniku i jawnym `getGlobalSearchResultUrl()` dla zasobów bez stron `view`/`edit` |
| **Zakładki statusów nad tabelą i widżet nagłówkowy** | `Shop/OrderResource/Pages/ListOrders.php` (`getTabs`, `getHeaderWidgets`), `Widgets/OrderStats.php` | Tylko ukryte filtry w rozwijanym lejku | Pasek `getTabs()` (`Filament\Schemas\Components\Tabs\Tab` z `->badge()`) na listach zamówień, zgłoszeń, sklepów, kont, katalogu, zdjęć, specyfikacji i ofert + widżet `OrderStats` nad zamówieniami |
| **Tabele: kolorowe odznaki z ikonami, grupowanie, stopki sum i akcje grupowe** | `Shop/OrderResource.php`, `ProductResource.php`, `CategoryResource.php`, `BrandResource.php` (`Group::make`, `Sum::make`, `BulkActionGroup`) | Większość `badge()` ma jeden kolor; brak grupowań i sum; w `app/Filament/Shop/Resources/Offers/OfferResource.php` 9 kolumn i 7 przycisków w wierszu | Spójna mapa kolorów i Heroicon dla wszystkich stanów, `groups()` i `Sum::make()` na zamówieniach i ofertach, `BulkActionGroup` dla bezpiecznych operacji masowych, ścisłe `ActionGroup` i `toggleable()` pod 320 px |
| **Formularze i karty w układzie `2/3 + 1/3` (boczny panel) oraz `->aside()`** | `Shop/ProductResource.php`, `CustomerResource.php` (`Grid::make(3)` z główną treścią `columnSpan(2)` i panelem bocznym `columnSpan(1)`) | Sekcje rozciągnięte na pełną szerokość (`columnSpanFull()`), metadane zajmują osobny pas u góry | Siatka `Grid::make(['default' => 1, 'lg' => 3])`: 2 kolumny treści merytorycznej + 1 kolumna bocznego panelu statusu/audytu; `Section::make()->aside()` dla ustawień |
| **Relacje w zakładkach pod rekordem** | `OrderResource/RelationManagers/PaymentsRelationManager.php`, `ProductResource/.../CommentsRelationManager.php` | Tylko `PhotosRelationManager` (bez miniatury i z surowymi polami `url`/`file_path`) | Uporządkowany `PhotosRelationManager` z miniaturą, nowa strona `ViewShop` z relacjami placówek i odstępstw od progu, tabela ofert kampanii przez kontrakt |

**Czego z Filament Demo Shop świadomie NIE przenosimy**:
1. **Kreatora tworzenia zamówienia (`Wizard` w `OrderResource` demo) i edycji zamówień w `/admin`** — w Aikwarium zamówienia powstają wyłącznie z koszyka klienta (`docs/02-projekt/10-domena-sklepu.md`), a `/admin/zamowienia` służy wyłącznie do wsparcia bez dostępu do `shop_order_contacts`.
2. **Klastrów (`Filament\Clusters\Cluster` jak `Clusters/Products` w demo)** — przy 3–6 zasobach na grupę dodatkowy poziom podnawigacji utrudnia obsługę na ekranie 320 px; zostajemy przy czytelnych grupach bocznych (oraz istniejącym `$navigationParentItem = 'Oferty'` na `app/Filament/Shop/Pages/OfferImport.php`).
3. **Zewnętrznej paczki `flowframe/laravel-trend` i trybu `spa()`** — szeregi dzienne do wykresów liczymy prostym zapytaniem `GROUP BY` wewnątrz kontraktu modułu (zasada braku zbędnych zależności), a rezygnacja ze `spa()` chroni nagłówki CSP i osobne logowanie administratora (`app/Filament/Auth/AdminLogin.php`).

---

## 2. Projekt nowego wyglądu i struktury paneli Aikwarium

### 2.1. Motyw marki, typografia i powiadomienia
Oba panele zastępują przypadkowy `Color::Amber` wspólną konfiguracją `App\Filament\PanelTheme` opartą bezpośrednio na tokenach z `resources/css/app.css` i znaku `public/icons/aikwarium-icon.svg`:

- **Kolorystyka (`Filament\Support\Colors\Color`)**:
  - `primary` → `Color::hex('#176b68')` (`--color-aqua`, pełna paleta `oklch` 50–950 z automatyczną weryfikacją kontrastu WCAG AA ≥ 4,5:1 w `vendor/filament/support/src/Colors/Color.php`),
  - `danger` → `Color::hex('#943432')` (`--color-danger`),
  - `gray` → dedykowana 11-stopniowa chłodna skala morska zsynchronizowana z `--color-canvas` (`#fafbfa`), `--color-line` (`#e3e9e7`), `--color-ink` (`#14201f`) i trybem ciemnym `--color-dark` (`#0b2523`),
  - `success` → `Color::Emerald`, `warning` → `Color::Amber`, `info` → `Color::Sky`.
- **Fonty i arkusz Vite (`resources/css/filament/admin/theme.css`)**:
  - `->font('Inter', provider: LocalFontProvider::class)` oraz arkusz kompilowany przez Vite (`@import '../../../../vendor/filament/filament/resources/css/theme.css';`), wykorzystujący lokalne pliki `/fonts/inter/inter-latin-ext-*.woff2` z `resources/css/app.css` (pełne polskie znaki bez zapytań do zewnętrznych serwerów czcionek).
  - Arkusz ustawia obrys fokusu `3px solid #2f8f88` (`--color-focus`), minimalną wysokość przycisków akcji `2.75rem` (44 px) i reguły zawijania na 320 px.
- **Powiadomienia w pasku górnym (`databaseNotifications`)**:
  - Standardowa migracja tabeli `notifications` (model `app/Models/User.php` ma już trait `Notifiable`), leniwe ładowanie dzwonka z odpytywaniem co `60s`.
  - Aby zachować czystość granic egzekwowaną przez `tests/Architecture/ArchTest.php` (`App\Domain` bez `Filament`), w `App\Domain\Notifications\Contracts\PanelAlerts` definiujemy prosty interfejs domenowy zbindowany w `app/Providers/AppServiceProvider.php` do adaptera `App\Filament\Notifications\FilamentPanelAlerts` (wysyłającego powiadomienia `afterCommit`):
    - **do administratorów**: nowe zgłoszenie sklepu do weryfikacji, wyłączenie zweryfikowanej specyfikacji po aktywacji partii katalogu;
    - **do zespołu sklepu**: nowe zamówienie do rozpatrzenia (**bez nicku, e-maila i telefonu klienta** — wyłącznie numer zamówienia i odnośnik do widoku w panelu sklepu) oraz zakończenie importu CSV ofert.

### 2.2. Pulpity z widżetami i wykresami na naszych danych

**Pulpit `/admin` (`App\Filament\Pages\Dashboard` z `HasFiltersForm`: przełącznik okresu `7 dni` / `30 dni` / `90 dni`)**:
Wszystkie dane przechodzą przez akcję `BuildOperatorSummary` wywołującą wyłącznie kontrakty modułów-właścicieli (zero zapytań między modułami, zero wymyślonych wskaźników):
1. **`AdminOverviewWidget` (`StatsOverviewWidget`, rząd 1)** — 5 kart `Stat` z kolorami stanu, ikonami i mini-wykresami `->chart(...)`:
   - *Zgłoszenia sklepów*: oczekujące na weryfikację (`warning` gdy > 0, inaczej `success`), opis z liczbą aktywnych sklepów, link do `/admin/zgloszenia-sklepow`.
   - *Zamówienia sklepów (okres)*: liczba zamówień i łączna kwota w zł z wybranego okresu + mini-wykres dzienny, opis z liczbą zamówień w stanie `Nowe`, link do `/admin/zamowienia`.
   - *Baza wiedzy i redakcja*: suma niezatwierdzonych zdjęć (`verified = false`) oraz specyfikacji `do_weryfikacji` / `wyłączonych`, opis z ID i datą aktywnej partii katalogu, link do `/admin/zdjecia?filters[verified][value]=0`.
   - *Konta użytkowników*: liczba aktywnych kont (w opisach podział Tank / aktywny Fishroom) + mini-wykres nowych rejestracji w okresie, link do `/admin/uzytkownicy`.
   - *Kolejka i błędy w tle*: liczba rekordów w `failed_jobs` (`danger` gdy > 0, inaczej `success`) i oczekujących zadań w `jobs`.
2. **`AdminOrdersChart` (`ChartWidget`, słupkowy, rząd 2 — lewa połowa)**: dzienna liczba zamówień złożonych względem odebranych w wybranym okresie (strefa `app.display_timezone`).
3. **`AdminEcosystemChart` (`ChartWidget`, liniowy, rząd 2 — prawa połowa)**: dzienna liczba nowych kont użytkowników oraz nowych ofert opublikowanych przez sklepy w wybranym okresie.
4. **`LatestOrdersWidget` (`TableWidget`, pełna szerokość, rząd 3)**: 8 najnowszych zamówień (nr, EAN-13, sklep, kolorowy badge statusu z ikoną, kwota, data, link do `/admin/zamowienia/{record}`) — **bez danych kontaktowych klienta**.
5. **`FailedJobsWidget` (`TableWidget`, pełna szerokość, rząd 4)**: 10 ostatnich błędów kolejki z modalem wyjątku (bez surowego `payload` i bez przycisków ponawiania/kasowania).

**Pulpit `/panel-sklepu` (dane bieżącego tenanta `Support::shop()`)**:
1. **`MissingCity` (sort `-10`)**: istniejący baner ostrzegawczy dla placówek bez wpisanego miasta.
2. **`ShopOverviewWidget` (rozbudowa `app/Filament/Shop/Widgets/ActivationProgress.php`, sort `1`)** — 4 karty `Stat`:
   - *Nowe zamówienia do decyzji* (`OrderState::New`, `warning` gdy > 0, link do zakładki `nowe`),
   - *W realizacji i do wydania* (`Confirmed`, `Paid`, `Preparing`, `Ready`),
   - *Opublikowane oferty i próg aktywacji* (`live / limit` oraz stan sklepu i postęp `qualifying / próg`),
   - *Opinie i popyt w okolicy* (średnia ocena tylko od progu 3 widocznych opinii — poniżej progu jawny tekst „brak średniej (mniej niż 3 opinie)” zgodnie z twardą zasadą; w opisie liczba aktywnych pozycji popytu z `ListLocalDemand`).
3. **`ShopOrdersChart` (sort `2`, lewa połowa)**: dzienna liczba zamówień złożonych i odebranych w sklepie (30 dni).
4. **`ShopOffersByAreaChart` (sort `3`, prawa połowa)**: liczba opublikowanych ofert sklepu w podziale na `Fauna`, `Flora`, `Sprzęt`, `Pielęgnacja` (z opisem liczby ofert wygasających w ciągu 7 dni).
5. **`ShopNewOrdersWidget` (`TableWidget`, sort `4`, pełna szerokość)**: kolejka zamówień sklepu w stanie `Nowe` z przyciskiem przejścia do rozpatrzenia.

### 2.3. Nawigacja, liczniki, wyszukiwanie globalne, zakładki i układ formularzy/tabel

- **Nawigacja i liczniki (`getNavigationBadge`)**:
  - `/admin`:
    - *Konta i sklepy*: Użytkownicy, Zgłoszenia sklepów *(licznik oczekujących, `warning`)*, Sklepy, Zamówienia sklepów *(licznik `Nowe`, `info`)*, Opinie o sklepach, Kampanie promocyjne *(licznik trwających, `success`)*.
    - *Baza wiedzy*: Baza wiedzy, Zdjęcia katalogu *(licznik niezatwierdzonych, `warning`)*, Importy katalogu *(licznik `pending`, `info`)*, Redakcja specyfikacji *(licznik szkiców i wyłączonych: `danger` gdy są wyłączone, inaczej `warning`)*.
    - *System*: Ustawienia, Dziennik audytu, Metadane i mapa strony, Przekierowania 301.
  - `/panel-sklepu` (nowe 3 grupy nawigacji w `app/Providers/Filament/ShopPanelProvider.php`):
    - *Sprzedaż*: Zamówienia *(licznik `Nowe`, `warning`)*, Oferty *(licznik opublikowanych, `gray`)*, Import ofert (podrzędny do Ofert).
    - *Analizy i opinie*: Popyt w okolicy, Opinie o sklepie.
    - *Sklep*: Placówki *(licznik placówek bez miasta, `danger`, tylko właściciel)*, Zespół *(tylko właściciel)*.
- **Wyszukiwanie globalne (`Ctrl+K` / `⌘K`)**:
  - W `/admin` obejmuje: `UserResource` (`name`, `email`), `ShopResource` (`name`, `nip`), `ShopApplicationResource` (`company_name`, `nip`), `OrderResource` (`ean13`, `id` — **nigdy** pola kontaktu klienta), `EntryResource` (`record.legacy_id` i zapytanie po `search_text`), `RecordSpecResource` (`ean`, `record.legacy_id`), `SeoEntryResource` (`path`, `title`), `CampaignResource` (`name`, `slug`).
  - W `/panel-sklepu` obejmuje: `OrderResource` (`ean13`, `id`) i `OfferResource` (`legacy_id`, `variant`) — automatycznie ograniczone zakresem tenanta Filamenta.
  - **Ważny szczegół Filament 5.12** (`vendor/filament/filament/src/Resources/Resource/Concerns/HasGlobalSearch.php`): dla zasobów posiadających wyłącznie stronę `index` (np. `ShopApplicationResource`, `Shop\OfferResource`), domyślne `getGlobalSearchResultUrl()` zwraca `null` i wycina wyniki — należy w nich nadpisać `getGlobalSearchResultUrl()` na `static::getUrl('index', ['search' => ...])`.
- **Zakładki filtrów (`Filament\Schemas\Components\Tabs\Tab`), grupowanie i podsumowania tabel**:
  - Paski zakładek nad tabelami: `ListOrders` (w obu panelach, wraz z 3-kartowym widżetem `OrderStats` w `getHeaderWidgets()`), `ListShopApplications`, `ListShops`, `ListUsers`, `ListEntries` (zakładki 4 obszarów katalogu), `ListPhotos`, `ListRecordSpecs`, `ListReviews`, `ListActivityLogs`, `ListCampaigns` oraz `Shop\ListOffers` (*Wszystkie*, *Opublikowane*, *W promocji*, *Brak ilości*, *Szkice i wycofane*).
  - Tabele zamówień dostają `->groups([Group::make('state'), Group::make('created_at')->date()])` i `Sum::make()` na `total_grosze` (formatowane z groszy na `zł`), a tabela ofert sklepu `Sum::make()` na `free_qty` i `reserved_qty` oraz `BulkActionGroup` (*Opublikuj zaznaczone*, *Wycofaj zaznaczone* z potwierdzeniem, delegujące do `PublishOffer` i `WithdrawOffer`).
  - Centralny pomocnik `App\Filament\StatusBadges` przypisuje kolor i ikonę Heroicon wszystkim enumom (`OrderState`, `ShopState`, `OfferState`, `RecordSpecStatus`, `CampaignState`, `Area`, `Tier`).
- **Układ formularzy i kart szczegółów `2/3 + 1/3` (boczny panel) i 320 px**:
  - Wszystkie wielosekcyjne formularze i infolisty (`SeoEntryResource`, `RecordSpecResource`, `CampaignResource`, `ViewOrder` w obu panelach, `ViewUser`, `ViewShop`, `ViewEntry`, `ViewActivityLog`) stosują `Grid::make(['default' => 1, 'lg' => 3])`: lewy obszar (`columnSpan(['lg' => 2])`) zawiera pola treści, pozycje zamówienia, podgląd SERP lub tabele atrybutów; prawy panel boczny (`columnSpan(['lg' => 1])`) grupuje status, daty w `app.display_timezone`, wersję, autora decyzji i powód zmiany. Na ekranie 320 px siatka płynnie przechodzi w jedną kolumnę.

---

## 3. Scalony plan wdrożeniowy (z uwzględnieniem `BC.raport.md`, bez dublowania)

### Krok 0 (koordynator przed startem fal): scalenie gotowych gałęzi z `BC.raport.md`
Przed rozpisaniem nowych gałęzi scalamy do `master` dwie ukończone już gałęzie z `BC.raport.md`:
1. `krok/admin-filtry` (*Pakiet 1 z BC*: filtry bazowe, układ 320 px w `/admin`, strona `ViewOrder` bez kontaktu klienta, ukrycie wycofanych ustawień w `SettingsPage`).
2. `krok/admin-seo` (*Pakiet 3 z BC*: moduł `App\Domain\Seo`, `SeoEntryResource`, `SeoRedirectResource`, podgląd SERP, sekcje `/sitemap.xml`).

Dzięki temu poniższe 5 pakietów nie dubluje żadnej pracy z Pakietów 1 i 3 `BC.raport.md`, a niewdrożone Pakiety 2 i 4 z `BC.raport.md` wchłania w całości od razu w docelowym standardzie Filament Demo Shop.

| Pakiet | Fala równoległa | Zakres | Migracje | Wykonawca |
|---|---|---|---|---|
| **Pakiet 1: Motyw marki Aikwarium, powłoka paneli i dzwonek powiadomień** | Fala I (kopia 1) | Paleta `#176b68`, `viteTheme`, lokalny `Inter`, logo, skróty `Ctrl+K`, odznaki statusów, tabela `notifications` i adapter `PanelAlerts` | `2026_12_18_100000_create_notifications_table.php` | wykonawca** |
| **Pakiet 2: Pulpit analityczno-operacyjny `/admin` i dziennik audytu `/admin/audyt`** *(wchłania Pakiet 2 z BC)* | Fala I (kopia 2) | Filtr okresu pulpitu, 5 kart `Stat` z mini-wykresami, 2 wykresy `ChartWidget`, `LatestOrdersWidget`, `FailedJobsWidget`, polski audyt i `ActivityLogResource` | Brak | wykonawca** *(zapas: wykonawca `high`)* |
| **Pakiet 3: Kampanie promocyjne i strony `/promocje`** *(wchłania Pakiet 4 z BC w układzie Demo Shop)* | Fala I (kopia 3) | Moduł `Campaigns`, walidacja Omnibus 30 dni, powiązanie w `OfferResource`, strony `/promocje`, `CampaignResource` z zakładkami, panelem bocznym i tabelą ofert | `2026_12_17_100000_*`, `2026_12_17_100100_*` | wykonawca** |
| **Pakiet 4: Zasoby `/admin` w stylu Demo Shop (liczniki, `Ctrl+K`, zakładki, panel boczny `2/3+1/3`, relacje)** | Fala II (po kroku 0 i Pakiecie 1) | Liczniki nawigacji, globalne wyszukiwanie, `getTabs()`, `OrderStatsWidget`, grupowanie i stopki sum, układ `2/3+1/3`, `ViewShop` z relacjami, miniatura w `PhotosRelationManager` | Brak | wykonawca** |
| **Pakiet 5: Panel sklepu `/panel-sklepu` w stylu Demo Shop i responsywność 320 px** | Fala II (po Pakiecie 1 i 3) | Grupy i liczniki menu sklepu, pulpit sklepu z 2 wykresami i tabelą nowych zamówień, zakładki, `BulkActionGroup`, `ActionGroup`/`toggleable` na 320 px i układ `2/3+1/3` w `Shop\ViewOrder` | Brak | wykonawca** *(drobne poprawki/tłumaczenia po bramce: **3.8 wykonawca)* |

### Szczegóły pakietów i kryteria odbioru sprawdzalne testami

#### Pakiet 1: Motyw marki Aikwarium, powłoka paneli i dzwonek powiadomień — wykonawca**
- **Pliki nowe**: `database/migrations/2026_12_18_100000_create_notifications_table.php`, `resources/css/filament/admin/theme.css`, `app/Filament/PanelTheme.php`, `app/Filament/StatusBadges.php`, `app/Domain/Notifications/Contracts/PanelAlerts.php`, `app/Filament/Notifications/FilamentPanelAlerts.php`, `tests/Feature/Admin/PanelThemeAndNotificationsTest.php`.
- **Pliki modyfikowane**: `vite.config.js` (dodanie `resources/css/filament/admin/theme.css` do `input`), `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/Filament/ShopPanelProvider.php` (wspólne wywołanie `PanelTheme::apply($panel)`, usunięcie `FilamentInfoWidget::class`, dodanie 3 grup nawigacji w `ShopPanelProvider`), `app/Providers/AppServiceProvider.php` (bindowanie `PanelAlerts`), `SubmitCart.php`, `ApplyOfferImport.php`, `RegisterAccount.php` (przy zgłoszeniu sklepu), `ActivateBatch.php` (wywołanie `PanelAlerts` po `DB::afterCommit`).
- **Kryteria odbioru (testy + `npm run build`)**:
  1. `AdminPanelProvider` i `ShopPanelProvider` rejestrują paletę z `#176b68`, lokalny font `Inter`, `databaseNotifications()` i skróty `Ctrl+K`; `npm run build` kompiluje motyw bez błędów.
  2. Złożenie koszyka zapisuje powiadomienie w `notifications` dla członków sklepu w formacie Filamenta, **nie zawierając** w `data` nicku, e-maila ani telefonu klienta; nowe zgłoszenie sklepu zapisuje powiadomienie dla aktywnych administratorów.
  3. Zielony `composer check` (w tym `ArchTest`: brak importów `Filament` w `App\Domain`).

#### Pakiet 2: Pulpit analityczno-operacyjny `/admin` i dziennik audytu `/admin/audyt` — wykonawca**
- **Pliki nowe**: kontrakty i DTO z Pakietu 2 `BC.raport.md` (`IdentityAccess\Contracts\OperatorCounts`, `KnowledgeBase\Contracts\OperatorSummary`, `Shops\Contracts\ModerationSummary`, `Admin\Data\OperatorSummary`, `Admin\Actions\BuildOperatorSummary` — rozszerzone o szeregi dzienne pod wykresy i 8 ostatnich zamówień bez kontaktu klienta), `app/Filament/Pages/Dashboard.php` (z `HasFiltersForm`), widżety `AdminOverviewWidget.php`, `AdminOrdersChart.php`, `AdminEcosystemChart.php`, `LatestOrdersWidget.php`, `FailedJobsWidget.php`, zasób `app/Filament/Resources/ActivityLogs/ActivityLogResource.php` + `ListActivityLogs.php` (z `getTabs()`) i `ViewActivityLog.php` (układ `2/3 + 1/3`), `tests/Feature/Admin/AdminDashboardAndAuditTest.php`.
- **Pliki modyfikowane**: 9 akcji domenowych z Pakietu 2 `BC.raport.md` (`ApproveShopApplication.php`, `RejectShopApplication.php` + ujednolicenie polskich komunikatów `activity_log` w 7 akcjach z zachowaniem zgodności z istniejącymi testami); w `AdminPanelProvider.php` podmiana `Dashboard::class` na `App\Filament\Pages\Dashboard::class` (po Pakiecie 1 lub w `discoverPages`).
- **Kryteria odbioru (testy)**:
  1. `/admin` renderuje filtr okresu, `AdminOverviewWidget` z dokładnymi licznikami i `chart()`, oba wykresy `ChartWidget`, `LatestOrdersWidget` (bez danych kontaktowych klientów) i `FailedJobsWidget` (bez surowego `payload`), nie renderując `FilamentInfoWidget`.
  2. Zatwierdzenie i odrzucenie zgłoszenia sklepu tworzy polskie wpisy w `activity_log`.
  3. `/admin/audyt` i `/admin/audyt/{id}` zwracają 200 dla admina, 403 dla zwykłego konta, działają zakładki i filtry, a `canCreate/canEdit/canDelete` zwracają `false`.

#### Pakiet 3: Kampanie promocyjne i strony `/promocje` — wykonawca**
- **Pliki**: komplet plików i migracji z Pakietu 4 `BC.raport.md` (`2026_12_17_100000_create_campaigns_table.php`, `2026_12_17_100100_add_campaign_id_to_shop_offers_table.php`, `App\Domain\Campaigns\**`, modyfikacje w `Shops` i `OfferResource.php`, kontroler i widoki `/promocje`), przy czym `CampaignResource` od razu otrzymuje `getNavigationBadge()`, globalne wyszukiwanie, `getTabs()` na `ListCampaigns`, formularz `2/3 + 1/3` z bocznym panelem stanu oraz sekcję podglądu podpiętych ofert pobieranych przez kontrakt `PublicOffers` (`tests/Feature/Campaigns/CampaignsTest.php`).
- **Kryteria odbioru (testy)**:
  1. Walidacja okna i minimalnej obniżki kampanii w groszach w `SetOfferPromotion` i `SaveOffer`, blokada zawężania dat i podnoszenia progu po publikacji.
  2. `/promocje` i `/promocje/{slug}` pokazują wyłącznie widoczne oferty z historią cen z 30 dni przed `promo_from`, z plakietką kampanii i najniższą ceną z 30 dni — zero cen przekreślonych i procentów rabatu.
  3. Test silnika Doradcy (`TankEngine` i `Guide`) potwierdza identyczną kolejność rekomendacji przed i po przypięciu oferty do aktywnej kampanii.

#### Pakiet 4: Zasoby `/admin` w stylu Demo Shop — wykonawca**
- **Pliki nowe**: `app/Filament/Resources/Orders/Widgets/OrderStatsWidget.php`, `app/Filament/Resources/Shops/Pages/ViewShop.php`, `app/Filament/Resources/Shops/RelationManagers/LocationsRelationManager.php`, `ActivationExceptionsRelationManager.php`, `tests/Feature/Admin/AdminDemoShopPatternsTest.php`.
- **Pliki modyfikowane** (na bazie scalonych `krok/admin-filtry` i `krok/admin-seo`): `UserResource.php` + `ListUsers.php` + `ViewUser.php`, `ShopApplicationResource.php` + `ListShopApplications.php`, `ShopResource.php` + `ListShops.php`, `OrderResource.php` + `ListOrders.php` + `ViewOrder.php`, `ReviewResource.php` + `ListReviews.php`, `EntryResource.php` + `ListEntries.php` + `ViewEntry.php` + `PhotosRelationManager.php`, `PhotoResource.php` + `ListPhotos.php`, `BatchResource.php`, `RecordSpecResource.php` + `ListRecordSpecs.php`, `SeoEntryResource.php`, `SettingsPage.php`.
- **Kryteria odbioru (testy)**:
  1. `getNavigationBadge()` zwraca właściwe liczniki dla oczekujących zgłoszeń, nowych zamówień, niezatwierdzonych zdjęć, partii `pending` oraz szkiców/wyłączonych specyfikacji.
  2. Globalne wyszukiwanie znajduje użytkownika, sklep, zgłoszenie sklepu (z przekierowaniem `?search=`), zamówienie po EAN-13 (bez wyszukiwania po danych klienta), rekord katalogu, specyfikację i wpis SEO.
  3. Zakładki `getTabs()`, widżet `OrderStatsWidget`, podsumowanie `Sum` na `OrderResource`, masowa weryfikacja w `RecordSpecResource` oraz widok `/admin/sklepy/{record}` z relacjami placówek i odstępstw przechodzą testy Livewire/Pest.

#### Pakiet 5: Panel sklepu `/panel-sklepu` w stylu Demo Shop i responsywność 320 px — wykonawca** *(poprawki po bramce / brakujące klucze `lang/pl/`: **3.8 wykonawca)*
- **Pliki nowe**: `app/Filament/Shop/Widgets/ShopOrdersChart.php`, `ShopOffersByAreaChart.php`, `ShopNewOrdersWidget.php`, `app/Filament/Shop/Resources/Orders/Widgets/ShopOrderStatsWidget.php`, `tests/Feature/Shops/ShopPanelUxTest.php`.
- **Pliki modyfikowane**: `app/Filament/Shop/Widgets/ActivationProgress.php` (rozbudowa kart `Stat`), `app/Filament/Shop/Resources/Orders/OrderResource.php` + `ListOrders.php`, `app/Filament/Shop/Resources/Offers/OfferResource.php` + `ListOffers.php`, `app/Filament/Shop/Resources/Locations/LocationResource.php`, `app/Filament/Shop/Resources/Members/MemberResource.php`, `app/Filament/Shop/Resources/Reviews/ReviewResource.php`, `app/Filament/Shop/Pages/LocalDemand.php`, `app/Filament/Shop/Pages/OfferImport.php`.
- **Kryteria odbioru (testy)**:
  1. Pulpit `/panel-sklepu/{tenant}` renderuje karty operacyjne (z poszanowaniem progu 3 opinii dla średniej oceny), oba wykresy i tabelę nowych zamówień wyłącznie dla bieżącego sklepu (pełna izolacja tenantów).
  2. `Shop\OfferResource` i `Shop\OrderResource` mają zakładki `getTabs()`, `ActionGroup` i `toggleable()` (maks. 4 kolumny domyślne pod 320 px), układ `2/3 + 1/3` w `ViewOrder`, grupowe publikowanie/wycofywanie ofert przez `PublishOffer`/`WithdrawOffer` oraz globalne wyszukiwanie w granicach sklepu.

---

## Źródła

- Demo referencyjne: [Filament Demo — Shop](https://demo.filamentphp.com/shop) oraz repozytorium [`filamentphp/demo` (gałąź `5.x`)](https://github.com/filamentphp/demo/tree/5.x) (`AdminPanelProvider.php`, `Pages/Dashboard.php`, `Shop/Widgets/*`, `Resources/Shop/*`).
- Specyfikacje i przeglądy projektu: `docs/00-prompty/logs/AO2.raport.md`, `docs/00-prompty/logs/BC.raport.md`, `docs/02-projekt/00-decyzje.md`, `docs/02-projekt/10-domena-sklepu.md`, `docs/02-projekt/11-model-domenowy.md`, `docs/02-projekt/12-nowe-funkcje.md`, `docs/02-projekt/16-zakupy-i-platnosci.md`.
- Kod aplikacji i Filament 5.12: `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/Filament/ShopPanelProvider.php`, `resources/css/app.css`, `tests/Architecture/ArchTest.php`, `vendor/filament/filament/src/Panel.php`, `vendor/filament/support/src/Colors/Color.php`, `vendor/filament/filament/src/Resources/Concerns/HasTabs.php`, `vendor/filament/filament/src/Resources/Resource/Concerns/HasGlobalSearch.php`, `vendor/filament/notifications/src/Notification.php`.
