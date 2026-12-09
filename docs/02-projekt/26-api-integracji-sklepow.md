# Publiczne API integracji dla sklepów i plan połączeń z systemami sprzedaży

Stan: projekt architektoniczny i kontrakt techniczny zgodny z decyzją właściciela z `docs/02-projekt/25-oferty-na-stanie.md`.  
Powiązane dokumenty: `docs/02-projekt/21-system-dla-sklepow.md` (§4–§6 — `StockItem`, `InStockEligibility`, `CancelInStockOrder`, porządek blokad), `docs/02-projekt/24-platnosci-online.md` (płatności Marketplace, zwroty i 6-cyfrowy kod odbioru), `docs/02-projekt/10-domena-sklepu.md`, `docs/02-projekt/11-model-domenowy.md` (§1, §6 i §8).

> **Cel biznesowy:** Sklepy akwarystyczne i zoologiczne posiadające własny program magazynowo-sprzedażowy albo własny sklep internetowy nie będą ręcznie przepisywać stanów ani zamówień w panelu. Publiczne API pozwala automatycznie synchronizować stany i ceny (zasilając wiążący status ofert **„Na stanie”**) oraz obsługiwać zamówienia i odbierać powiadomienia webhookowe bezpośrednio w systemie sklepu, z zachowaniem tych samych reguł domenowych co panel `/panel-sklepu`.

---

## 1. Zasady architektoniczne (`ponytail` i granice domeny)

1. **Cienka warstwa HTTP nad `App\Domain\Shops`:** Kontrolery w `app/Http/Controllers/Api/V1/Shop/*` odpowiadają wyłącznie za uwierzytelnienie tokenu, walidację formatu wejścia, obsługę klucza idempotencji i serializację JSON. Cała logika biznesowa wykonuje się w akcjach domenowych `App\Domain\Shops\Actions\*` (zgodnie z `tests/Architecture/ArchTest.php` domena nie zależy od `App\Http`).
2. **Jeden model uprawnień i blokad:** Mutacje z API podlegają dokładnie temu samemu globalnemu porządkowi blokad `lockForUpdate()` co koszyk klienta i panel sklepu (`Shop` → `Order` → `StockItem` → `StockBatch` → `Offer` → `Reservation` → `shop_ean_sequence` → `Location`), używają kwot całkowitych w groszach (`int`) i wyzwalają zadania zewnętrzne wyłącznie przez `DB::afterCommit`.
3. **Zależność frameworkowa (`laravel/sanctum`):** Zgodnie z architekturą projektu (`11-model-domenowy.md`) warstwa API korzysta ze standardowego pakietu `laravel/sanctum` w Laravel 13, bez budowania własnego mechanizmu skrótów tokenów dostępowych. Dodanie pakietu do `composer.json` wykonuje koordynator przed uruchomieniem pierwszego pakietu kodowego.
4. **Czyste JSON również dla błędów `500`:** W `app/Exceptions/Handler.php` ścieżka produkcyjna zwracająca widok `view('errors.500')` zostaje uzupełniona o warunek `$request->is('api/*')`, który zwraca statyczną kopertę JSON HTTP `500` bez dotykania sesji, bazy danych ani silnika Blade.

---

## 2. Uwierzytelnianie tokenem sklepu (Sanctum), zakresy uprawnień i limity

### 2.1. Token przypięty do encji `Shop` (nie do osobistego konta `User`)

1. **Dlaczego `Shop` jako `tokenable`:** Przypięcie cechy `Laravel\Sanctum\HasApiTokens` bezpośrednio do klasy `App\Domain\Shops\Models\Shop` (`personal_access_tokens.tokenable_type = Shop::class`, `tokenable_id = shops.id`) gwarantuje, że:
   - odejście pracownika ze sklepu lub zawieszenie jego prywatnego konta akwarysty nie przerywa działania integracji magazynowej sklepu,
   - token jest jednoznacznie związany z jednym sklepem (brak niejednoznaczności tenanta, gdy jedna osoba należy do dwóch sklepów),
   - w dziennikach `shop_order_events`, `shop_stock_movements` (`actor_id = null`) oraz `activity_log` jako sprawca operacji zapisywany jest sklep i identyfikator użytego tokenu (`token_id`, nazwa tokenu), bez ujawniania wartości sekretu.
2. **Cykl życia tokenu w `/panel-sklepu`:**
   - Tokenami zarządza **wyłącznie właściciel sklepu** (`Access::authorizeOwner`).
   - Przy generowaniu właściciel nadaje czytelną nazwę (np. `Kolektor placówka Mokotów`), wybiera zakresy uprawnień (`abilities`) oraz opcjonalną datę ważności (`expires_at`).
   - Pełny ciąg `Bearer akw_shop_<id>|<sekret>` (`config('sanctum.token_prefix') = 'akw_shop_'` ułatwiający automatyczne wykrywanie przypadkowo opublikowanych kluczy) jest wyświetlany **tylko jeden raz** w chwili utworzenia; w bazie spoczywa wyłącznie skrót `SHA-256`.
   - Panel pokazuje `last_used_at` (aktualizowane z odciążeniem zapisu nie częściej niż raz na 60 sekund, aby częste wsady nie blokowały wiersza tokenu) oraz pozwala natychmiast unieważnić wybrany token lub wszystkie tokeny sklepu.
   - Liczbę równocześnie aktywnych tokenów na sklep ogranicza ustawienie `max_tokens_per_shop` w `SettingKey::ShopIntegrationApi` (domyślnie `5`).
3. **Weryfikacja żądania (`EnsureShopApiToken`):**
   - Każde żądanie do `/api/v1/shop/*` wymaga nagłówka `Authorization: Bearer <token>` oraz `Accept: application/json`.
   - Middleware odrzuca żądanie kodem `401`, jeśli token nie istnieje, wygasł lub jego `tokenable` nie jest instancją `Shop`, oraz kodem `403` (`shop_suspended`), jeśli sklep jest w stanie `Zakończony` albo (dla zapisów stanów i zatwierdzania nowych rezerwacji) w stanie `Wstrzymany` — z wyjątkiem odczytu i obsługi już przyjętych zamówień, dokładnie jak w panelu sklepu (`10-domena-sklepu.md` §2).

### 2.2. Zakresy uprawnień (`abilities`)

Stosujemy zasadę najmniejszych uprawnień — np. prosty skrypt synchronizujący stany magazynowe nie potrzebuje dostępu do danych kontaktowych kupujących:

| Zakres (`ability`) | Do czego uprawnia | Zasada minimalizacji ryzyka |
|---|---|---|
| `stock:read` | `GET /status`, `GET /stock/by-code/{code}` | Tylko odczyt pozycji kartoteki sklepu (po `ean` i `internal_ean13`), stanów (wolny, zarezerwowany, kwarantanna) i powiązanych ofert — bez mutacji i bez danych klientów. |
| `stock:write` | `GET /status`, `GET /offers`, `PATCH /offers/{offerId}/mapping`, `POST /stock/batch` | Pozwala utrzymać ceny, mapowanie `external_sku` / `ean` i status „Na stanie” bez dostępu do zamówień i danych osobowych klientów. |
| `orders:read` | `GET /status`, `GET /orders`, `GET /orders/{publicId}` | Tylko odczyt zamówień i danych niezbędnych do przygotowania towaru oraz wystawienia paragonu/faktury. |
| `orders:write` | Operacje zmiany stanu zamówienia: `prepare`, `ready`, `confirm-pickup`, `cancel` oraz (dla „Do potwierdzenia”) `approve`, `reject` | Wymaga świadomego nadania przez właściciela systemowi realizującemu wydania i zwroty. |
| `webhooks:manage` | `GET /webhooks/endpoint`, `PUT /webhooks/endpoint`, `POST /webhooks/rotate-secret`, `POST /webhooks/ping`, `GET /webhooks/deliveries` | Administracja adresem docelowym i sekretami kryptograficznymi webhooków. |

Brak wymaganego zakresu na ważnym tokenie zwraca HTTP `403 Forbidden` z kodem `insufficient_scope`.

### 2.3. Limity zapytań (`RateLimiter`) i rozmiaru ładunku

Wszystkie progi pochodzą z `SettingKey::ShopIntegrationApi` (sekcja 10.1):
- **Odczyty i pojedyncze operacje na zamówieniach:** kluczowane po `shop_id`, domyślnie `120` żądań / min (`requests_per_minute`).
- **Wsadowa aktualizacja stanów i cen (`POST /stock/batch`):** osobna pula kluczowana po `shop_id`, domyślnie `30` żądań / min (`stock_batch_per_minute`), maksymalnie `500` pozycji w jednym żądaniu (`stock_batch_max_items`) i maksymalny rozmiar ciała żądania `1048576` bajtów (1 MB; większe ciało zwraca HTTP `413`). Pozwala to zaktualizować 2 000 ofert w czterech wywołaniach w ciągu sekundy.
- **Nieudane próby uwierzytelnienia:** kluczowane po skrócie HMAC adresu IP, domyślnie `20` błędnych prób / min (`invalid_auth_per_minute`).
- Każda odpowiedź zawiera nagłówki `X-RateLimit-Limit` oraz `X-RateLimit-Remaining`, a przekroczenie limitu zwraca HTTP `429 Too Many Requests` z nagłówkiem `Retry-After` (liczba sekund do odnowienia okna).

---

## 3. Wersjonowanie i idempotencja żądań

### 3.1. Wersjonowanie kontraktu (`/api/v1/shop/...`)

1. Główna wersja kontraktu jest jawnie wpisana w prefiks ścieżki: `/api/v1/shop/...`.
2. **Zmiany kompatybilne wstecz (w obrębie `v1`):** dodanie nowego opcjonalnego pola w żądaniu, nowego pola w odpowiedzi JSON, nowego kodu powodu w słowniku (z zachowaniem dotychczasowych) lub nowego typu zdarzenia webhooka. Klienci API zobowiązani są ignorować nieznane klucze w obiektach JSON.
3. **Zmiany niekompatybilne (wymagające `/api/v2/shop/...`):** usunięcie lub zmiana nazwy pola, zmiana typu danych, zaostrzenie walidacji istniejących pól lub zmiana semantyki stanów. Wycofywana wersja zwraca nagłówki `Deprecation` oraz `Sunset` (RFC 8594) i jest utrzymywana równolegle przez okres `deprecation_days` z ustawień (domyślnie `90` dni, nigdy krócej niż minimalne wyprzedzenie z `SettingKey::ShopTermsNoticeDays` zgodne z rozporządzeniem P2B).

### 3.2. Idempotencja mutacji (`Idempotency-Key`)

Każde żądanie `POST` zmieniające stan biznesowy wymaga nagłówka `Idempotency-Key` (ciąg drukowalnych znaków ASCII o długości `8..64`, zalecany UUIDv4):

1. **Model zapisu (`shop_api_idempotency_keys`):**
   - Kolumny: `id BIGINT UNSIGNED PK`, `shop_id BIGINT UNSIGNED`, `endpoint VARCHAR(80)` (np. `POST /v1/shop/orders/{id}/cancel`), `idempotency_key VARCHAR(64)`, `request_hash CHAR(64)` (`SHA-256` ze znormalizowanej ścieżki i surowego ciała żądania), `state VARCHAR(16)` (`processing`, `completed`), `response_status SMALLINT UNSIGNED NULL`, `response_body JSON NULL`, `created_at DATETIME(6)`, `expires_at DATETIME(6)`.
   - Klucz unikalny: `UQ(shop_id, endpoint, idempotency_key)` oraz indeks czyszczenia `IX(expires_at, id)` (codzienne zadanie usuwa wpisy po `idempotency_ttl_hours`, domyślnie `24` h).
2. **Reguły wykonania:**
   - Brak nagłówka `Idempotency-Key` na wymagającym go endpoincie → HTTP `400` (`missing_idempotency_key`).
   - Istniejący wpis `completed` z **tym samym** `request_hash` → natychmiastowy zwrot zapisanego kodu `response_status` i ciała `response_body` z nagłówkiem `Idempotency-Replayed: true`, bez ponownego wywołania akcji domenowej.
   - Istniejący wpis z **innym** `request_hash` → HTTP `409` (`idempotency_key_payload_mismatch`).
   - Istniejący wpis w stanie `processing` (równoległe ponowienie w trakcie trwania pierwszego wywołania) → HTTP `409` (`idempotency_key_in_progress`).
   - Nieoczekiwany wyjątek serwera (`5xx`) wycofuje rezerwację klucza `processing`, dzięki czemu klient może bezpiecznie ponowić próbę z tym samym kluczem po awarii połączenia.

---

## 4. Zasoby i endpointy API (`/api/v1/shop`)

### 4.1. Zestawienie tras

| Metoda i ścieżka | Wymagany zakres | Idempotencja | Przeznaczenie |
|---|---|---|---|
| `GET /api/v1/shop/status` | dowolny ważny token | — | Stan sklepu, lista placówek, kwalifikacja „Na stanie”, wskaźnik anulowań, próg świeżości i uprawnienia tokenu. |
| `GET /api/v1/shop/stock/by-code/{code}` | `stock:read` | — | Wyszukanie pozycji kartoteki sklepu po fabrycznym `ean` lub wewnętrznym `internal_ean13` (`29…`); zwraca pozycję kartoteki, powiązane oferty oraz stany (`sellable_qty`, `reserved_qty`, `quarantine_qty`, `total_qty`). Opcjonalny filtr `?location_id=`. |
| `GET /api/v1/shop/offers` | `stock:write` | — | Kursorowa lista ofert sklepu (`offer_id`, `external_sku`, `ean`, `area`, `legacy_id`, ceny, `free_qty`, `reserved_qty`, `in_stock`), z opcjonalnym filtrem `ean`. |
| `PATCH /api/v1/shop/offers/{offerId}/mapping` | `stock:write` | natywna (`PATCH`) | Przypisanie lub usunięcie identyfikatora `external_sku` i/lub kodu kreskowego `ean` (EAN-13/EAN-8/UPC-A z cyfrą kontrolną) na ofercie placówki. |
| `POST /api/v1/shop/stock/batch` | `stock:write` | `Idempotency-Key` | Wsadowa aktualizacja stanów magazynowych, cen regularnych oraz opcjonalnie `ean` ofert (zasila status „Na stanie”). |
| `GET /api/v1/shop/orders` | `orders:read` | — | Kursorowa lista zamówień sklepu z filtrem `state`, `fulfilment_mode`, `location_id`, `updated_since`. |
| `GET /api/v1/shop/orders/{publicId}` | `orders:read` | — | Szczegóły zamówienia, pozycje, kontakt klienta i dane faktury z NIP (bez kodu odbioru klienta). |
| `POST /api/v1/shop/orders/{publicId}/prepare` | `orders:write` | `Idempotency-Key` | Oznaczenie rozpoczęcia kompletacji (`Preparing`). |
| `POST /api/v1/shop/orders/{publicId}/ready` | `orders:write` | `Idempotency-Key` | Oznaczenie gotowości do odbioru (`Ready`, generuje kod odbioru dla klienta i powiadomienie). |
| `POST /api/v1/shop/orders/{publicId}/confirm-pickup` | `orders:write` | `Idempotency-Key` | Potwierdzenie wydania towaru (`PickedUp`; dla zamówień `online` weryfikuje 6-cyfrowy `pickup_code`). |
| `POST /api/v1/shop/orders/{publicId}/cancel` | `orders:write` | `Idempotency-Key` | Anulowanie zamówienia z powodem (`CancelInStockOrder` / `CloseOrder`, automatyczny zwrot 100%). |
| `POST /api/v1/shop/orders/{publicId}/approve` | `orders:write` | `Idempotency-Key` | Zatwierdzenie zamówienia „Do potwierdzenia” (`New → Confirmed`). |
| `POST /api/v1/shop/orders/{publicId}/reject` | `orders:write` | `Idempotency-Key` | Odrzucenie zamówienia „Do potwierdzenia” (`New → Rejected` z kodem powodu). |
| `GET /api/v1/shop/webhooks/endpoint` | `webhooks:manage` | — | Odczyt konfiguracji aktywnego endpointu webhooków i jego stanu zdrowia. |
| `PUT /api/v1/shop/webhooks/endpoint` | `webhooks:manage` | natywna (`PUT`) | Zapis/aktualizacja adresu HTTPS i listy subskrybowanych zdarzeń (lub reaktywacja po awarii). |
| `POST /api/v1/shop/webhooks/rotate-secret` | `webhooks:manage` | `Idempotency-Key` | Wygenerowanie nowego sekretu HMAC z oknem przejściowym dla poprzedniego klucza. |
| `POST /api/v1/shop/webhooks/ping` | `webhooks:manage` | `Idempotency-Key` | Wysłanie zdarzenia testowego `webhook.ping`. |
| `GET /api/v1/shop/webhooks/deliveries` | `webhooks:manage` | — | Lista ostatnich prób dostarczenia webhooków (status HTTP, czas, liczba prób). |

### 4.2. Wsadowa aktualizacja stanów i cen (`POST /api/v1/shop/stock/batch`)

Rozszerzamy `shop_offers` o opcjonalną kolumnę `external_sku VARCHAR(64) NULL` z kluczem unikalnym `UQ(shop_id, location_id, external_sku)`, pozwalającą systemowi sklepu posługiwać się własnym symbolem towaru zamiast wewnętrznego `offer_id`.

1. **Ochrona przed podwójną sprzedażą przy opóźnieniu webhooka (`quantity_mode`):**
   Lokalny program magazynowy wysyłający zrzut stanów co kilka minut może jeszcze nie uwzględnić zamówienia opłaconego 3 sekundy wcześniej w Aikwarium. Aby wykluczyć nadpisanie wolnej puli zawyżoną wartością, żądanie wsadowe jawnie określa `quantity_mode`:
   - **`physical_minus_reserved` (zalecany i domyślny dla programów stacjonarnych):** sklep przesyła całkowity stan fizyczny towaru na półce `physical_qty`, a akcja `SyncShopStockBatch` pod blokadą `Offer::lockForUpdate()` wylicza wolną ilość jako `free_qty = max(0, physical_qty - offer->reserved_qty)`. Dopóki zamówienie Aikwarium nie zostanie wydane przy ladzie (`PickedUp`) i nabite na kasę w sklepie, rezerwacja chroni sztuki przed ponowną sprzedażą niezależnie od opóźnień sieciowych.
   - **`explicit_free` (dla platform e-commerce odejmujących rezerwacje po własnej stronie):** sklep przesyła bezpośrednio wyliczoną wolną pulę `free_qty`.
2. **Aktualizacja ceny regularnej z zachowaniem historii Omnibus (`PriceHistory`):**
   - Każda pozycja wsadu może opcjonalnie podać `price_grosze` (`int`, cena regularna brutto w groszach).
   - Wartość przechodzi tę samą walidację granic co `SaveOffer` (`SettingKey::ShopMinPrice` oraz `SettingKey::ShopOfferBounds`). Jeżeli na ofercie trwa aktywna promocja (`EffectivePrice::promoActive($offer)`) i nowe `price_grosze <= promo_price_grosze`, pozycja zostaje odrzucona kodem `price_below_active_promo` (bez cichego modyfikowania promocji). Przy poprawnej zmianie ceny akcja podbija `terms_version`, `version` i wywołuje `PriceHistory::changeRegular($offer)`.
3. **Atomowość per pozycja i częściowy sukces wsadu:**
   - Oferty we wsadzie są sortowane i blokowane rosnąco po `offer_id` (zgodnie z globalnym porządkiem blokad).
   - Błąd biznesowy pojedynczej pozycji (nieznane `external_sku`, przekroczone `max_qty`, próba nadpisania oferty z `stock_source = 'backoffice'`, cena poniżej promocji) nie wycofuje pozostałych poprawnych pozycji wsadu: odpowiedź HTTP `200` zwraca liczniki `updated_count`, `unchanged_count`, `failed_count` oraz tablicę wyników per pozycja.
   - Dla każdej poprawnie zweryfikowanej pozycji (również gdy ilość i cena nie uległy zmianie — `unchanged`) ustawiamy `stock_source = 'integration'` oraz **`stock_synced_at = now()`**, utrzymując ciągłość statusu „Na stanie”.

### 4.3. Obsługa zamówień przez API (`orders:read` / `orders:write`)

1. **Identyfikator publiczny i izolacja tenantów:**
   - Na `shop_orders` dodajemy kolumnę `public_id CHAR(30) NOT NULL UNIQUE` (np. `ord_01J...` generowane z ULID przy tworzeniu zamówienia). Odwołanie do cudzego lub nieistniejącego `public_id` zawsze zwraca HTTP `404` (`resource_not_found` — nie ujawnia istnienia zamówienia w innym sklepie).
2. **Prywatność i bezpieczeństwo na odczycie (`GET /orders`, `GET /orders/{publicId}`):**
   - Zamówienia „Na stanie” będące jeszcze w 15-minutowym oknie płatności (`state = confirmed`, `paid_grosze = 0`) są domyślnie pomijane na liście do realizacji (sklep kompletuje je dopiero od stanu `paid`), a nawet przy jawnym filtrze diagnostycznym nie udostępniają danych osobowych klienta przed opłaceniem.
   - Po upływie terminu retencji (`!$order->contactVisible()`, domyślnie 90 dni od stanu końcowego lub po usunięciu konta kupującego) obiekty `contact` i `invoice` zwracają `null`, a pole `pseudonymized` przyjmuje wartość `true`.
   - **API sklepu nigdy nie zwraca 6-cyfrowego kodu odbioru (`pickup_code`)** — zna go wyłącznie kupujący, który podaje kod sprzedawcy przy odbiorze w lokalu.
   - Jeśli kupujący zażądał faktury VAT (`invoice !== null`), odpowiedź eksponuje `buyer_nip`, `company_name` i `address` wraz z flagą `requires_nip_on_receipt: true` (przypomnienie o art. 106b ust. 5 ustawy o VAT przed fiskalizacją paragonu).
3. **Potwierdzenie wydania (`POST /orders/{publicId}/confirm-pickup`) i anulowanie (`POST /orders/{publicId}/cancel`):**
   - `confirm-pickup` wywołuje akcję `CompleteOrderPickup`: wymaga stanu `ready`; dla zamówień `payment_mode = 'online'` sprawdza 6-cyfrowy `pickup_code` (błędny kod zwraca HTTP `422` z kodem `invalid_pickup_code` i `remaining_attempts`, a po przekroczeniu limitu z ustawień — `pickup_code_locked`). Po poprawnej weryfikacji przechodzi do `picked_up`, oznacza rezerwacje jako `consumed` i (gdy włączono `payout_hold_until_pickup`) zwalnia wypłatę środków u operatora.
   - `cancel` przyjmuje `reason_code` (`livestock_mortality_or_illness`, `damaged_or_expired`, `stock_discrepancy`, `other`) oraz opcjonalne `note`. Dla zamówień „Na stanie” wywołuje `CancelInStockOrder`: zleca pełny zwrot 100% wpłaty przez `PaymentGateway`, zeruje `Offer.free_qty = 0` na anulowanych pozycjach (chroniąc przed natychmiastową ponowną sprzedażą brakującego towaru przed następnym wsadem stanów), zapisuje `cancelled_by_shop = true` i przelicza wskaźnik anulowań `EvaluateShopInStockStanding`, zwracając w odpowiedzi bieżący stan wskaźnika sklepu.

---

## 5. Próg świeżości stanu i automatyczna utrata statusu „Na stanie”

Zgodnie z `docs/02-projekt/25-oferty-na-stanie.md` (§1 i §2) status **„Na stanie”** dla ofert zasilanych przez API zależy od ciągłego potwierdzania aktualności stanu:

1. **Warunek świeżości:**
   - W `POST /api/v1/shop/stock/batch` sklep może przekazać opcjonalny znacznik `source_captured_at` (ISO-8601 UTC) określający chwilę odczytu stanów z własnej bazy. Jeżeli `source_captured_at` jest starszy niż `integration_freshness_minutes` (domyślnie `15` min w `SettingKey::ShopInStockPolicy`) lub wybiega w przyszłość o więcej niż `60` sekund, całe żądanie zostaje odrzucone kodem HTTP `422` (`stale_source_snapshot`), aby zaległa kolejka po awarii nie uaktywniła nieaktualnych stanów jako wiążących.
   - Znacznik świeżości na ofercie ustala się jako `min(now(), source_captured_at ?? now())`. Oferta utrzymuje status „Na stanie” dopóki `stock_synced_at >= now()->subMinutes($freshnessMinutes)`.
2. **Zalecany rytm pracy integracji i zachowanie po zamknięciu sklepu na noc:**
   - Zalecany interwał wysyłania wsadu przez konektor sklepu to **co 3–5 minut** (przy progu 15 minut pojedynczy błąd sieciowy nie powoduje utraty statusu „Na stanie”) oraz natychmiast po lokalnej sprzedaży lub przyjęciu towaru, jeśli system sklepu to wspiera.
   - Gdy stacjonarny sklep wyłącza komputer na zapleczu po zamknięciu lokalu (np. o godz. 19:00), po 15 minutach wszystkie oferty `stock_source = 'integration'` **samoczynnie i bez udziału zadań cron przechodzą w widokach publicznych i koszyku w tryb „Do potwierdzenia”** (`in_stock = false`). Kupujący wieczorem nadal mogą składać rezerwacje do potwierdzenia rano, a sklep nie ponosi ryzyka wiążącego zakupu „Na stanie” przy nieaktywnym kolektorze. Rano, po pierwszym wsadzie z komputera sklepu, oferty natychmiast odzyskują status „Na stanie”.
3. **Pozostałe przyczyny utraty statusu „Na stanie”:**
   - przekroczenie progu wskaźnika anulowań (`shops.in_stock_suspended_at !== null` — obowiązuje do ręcznego przeglądu i odblokowania przez operatora w `/admin`),
   - brak lub utrata statusu `kyc_status = 'verified'` konta sklepu u operatora płatności online,
   - wstrzymanie sklepu przez administratora lub spadek `free_qty` do `0`.

---

## 6. Webhooki wychodzące do sklepu (podpis HMAC-SHA256 i ponowienia)

### 6.1. Model subskrypcji i ochrona przed SSRF

1. **Tabela `shop_webhook_endpoints`:** `id`, `shop_id UNIQUE`, `url VARCHAR(512)`, `signing_secret_encrypted TEXT`, `previous_secret_encrypted TEXT NULL`, `previous_secret_expires_at DATETIME(6) NULL`, `events JSON`, `active TINYINT(1)`, `consecutive_failures SMALLINT UNSIGNED DEFAULT 0`, `disabled_at DATETIME(6) NULL`, `disabled_reason VARCHAR(255) NULL`, `timestamps`.
2. **Tabela `shop_webhook_deliveries`:** `id`, `public_id CHAR(30) UNIQUE` (`whd_...`), `shop_id`, `endpoint_id`, `event_type VARCHAR(48)`, `order_id BIGINT UNSIGNED NULL`, `order_version INT UNSIGNED NULL`, `payload JSON`, `state VARCHAR(16)` (`pending`, `delivered`, `failed`, `exhausted`), `attempts TINYINT UNSIGNED DEFAULT 0`, `last_http_status SMALLINT UNSIGNED NULL`, `last_error VARCHAR(255) NULL`, `next_attempt_at DATETIME(6)`, `delivered_at DATETIME(6) NULL`, `created_at DATETIME(6)`; `UQ(shop_id, event_type, order_id, order_version)` (gwarantuje wygenerowanie co najwyżej jednej przesyłki na daną zmianę wersji zamówienia) oraz `IX(state, next_attempt_at, id)`.
3. **Bezpieczeństwo sieciowe (SSRF):**
   - Dozwolony jest wyłącznie schemat `https://` na porcie `443` (wyjątek dla `http://` wyłącznie gdy `app()->environment('local', 'testing')`).
   - Zarówno przy zapisie `PUT /webhooks/endpoint`, jak i bezpośrednio przed nawiązaniem połączenia w `DeliverShopWebhookJob` resolver DNS weryfikuje, że żaden adres docelowy A/AAAA nie należy do pul prywatnych, pętli zwrotnej, link-local ani metadanych chmurowych (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.0.0/16`, `100.64.0.0/10`, `::1`, `fc00::/7`, `fe80::/10`). Klient `Http::` ma wyłączone podążanie za przekierowaniami (`withoutRedirecting()`) i sztywny limit czasu odpowiedzi `webhook_timeout_seconds` (domyślnie `5` s).

### 6.2. Zdarzenia, minimalizacja danych RODO i podpis HMAC-SHA256

1. **Typy zdarzeń:**
   - `order.created` — emitowane, gdy zamówienie staje się gotowe do działania sklepu: dla zamówień „Na stanie” (`in_stock`) **dopiero w chwili potwierdzenia wpłaty online (`Confirmed → Paid`)**; dla zamówień „Do potwierdzenia” (`to_confirm`) po złożeniu w stanie `new`.
   - `order.state_changed` — emitowane przy każdej zmianie stanu zamówienia (`confirmed`, `awaiting_customer`, `paid`, `preparing`, `ready`, `picked_up`, `rejected`, `closed`), zawiera `from_state`, `to_state` i rosnące `order_version` (system sklepu ignoruje zdarzenia o `order_version` mniejszym lub równym już zapisanemu, co uodparnia go na zmianę kolejności dostarczenia).
   - `stock.in_stock_status_changed` — emitowane przy zawieszeniu lub przywróceniu kwalifikacji sklepu do ofert „Na stanie”.
   - `webhook.ping` — wywołanie testowe.
2. **Minimalizacja danych osobowych (RODO):** Ładunek webhooka zawiera identyfikatory zamówienia (`public_id`, `ean13`), stany, terminy, kwoty w groszach i pozycje towarowe (`offer_id`, `external_sku`, `qty`, `qty_confirmed`, `price_grosze`), **bez wysyłania e-maila, telefonu ani danych z faktury kupującego**. System sklepu pobiera dane kontaktowe na żądanie przez uwierzytelniony `GET /api/v1/shop/orders/{publicId}`.
3. **Nagłówki i weryfikacja podpisu HMAC-SHA256:**
   - `X-Aikwarium-Event: order.created`
   - `X-Aikwarium-Delivery-Id: whd_01JDP8...` (stały identyfikator przesyłki we wszystkich ponowieniach tego zdarzenia — klucz deduplikacji odbiorcy)
   - `X-Aikwarium-Timestamp: 1796084400` (sekundy epoki UTC chwili bieżącej próby)
   - `X-Aikwarium-Signature: t=1796084400,v1=<hex_hmac>` (oraz dodatkowe `,v1=<hex_hmac_poprzedni>`, jeśli trwa okno rotacji sekretu `previous_secret_expires_at > now()`).
   - Ciąg podpisywany to dokładnie `"{$timestamp}.{$rawJsonBody}"`, a skrót wyliczany jest przez `hash_hmac('sha256', "{$timestamp}.{$rawJsonBody}", $secret)`. Odbiorca sprawdza `abs(time() - $t) <= 300` oraz porównuje podpis w stałym czasie (`hash_equals`).

### 6.3. Ponowienia i wyłącznik awaryjny (*circuit breaker*)

- Zadanie `DeliverShopWebhookJob` startuje po `DB::afterCommit`. Odpowiedź HTTP `200..299` oznacza sukces (`delivered`, zeruje `consecutive_failures`).
- Każdy inny kod HTTP, przekroczenie limitu czasu lub błąd połączenia zwiększa `attempts` oraz `consecutive_failures` i planuje kolejną próbę według tablicy odstępów z `SettingKey::ShopIntegrationApi['webhook_backoff_seconds']` (domyślnie: `[60, 300, 1800, 7200, 28800]` — 1 min, 5 min, 30 min, 2 h, 8 h; łącznie 6 prób).
- Po osiągnięciu `webhook_circuit_breaker_failures` kolejnych niepowodzeń na endpoincie (domyślnie `20`) endpoint przechodzi w stan `active = false` (`disabled_reason`), a właściciel sklepu otrzymuje powiadomienie e-mail oraz alert w `/panel-sklepu`. Po przywróceniu działania swojego serwera sklep włącza endpoint i pobiera pominięte zamówienia wywołaniem `GET /api/v1/shop/orders?updated_since=...`.

---

## 7. Format błędów oraz przykładowe żądania i odpowiedzi JSON

### 7.1. Ujednolicona koperta błędów

Każdy błąd `4xx` i `5xx` na trasach `/api/*` zwraca `Content-Type: application/json` o stałej strukturze:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "Podane dane są nieprawidłowe.",
    "request_id": "req_01JDP94M8K7V2R5T9X1Z3C4B6N",
    "details": {
      "pickup_code": ["Podany kod odbioru jest nieprawidłowy. Pozostało prób: 4."]
    }
  }
}
```

| Kod HTTP | Stabilny `error.code` | Kiedy występuje |
|---|---|---|
| `400` | `missing_idempotency_key` / `malformed_json` | Brak wymaganego nagłówka `Idempotency-Key` lub uszkodzone ciało JSON. |
| `401` | `unauthenticated` | Brak tokenu, token nieprawidłowy, unieważniony lub wygasły. |
| `403` | `insufficient_scope` / `shop_suspended` | Token nie posiada wymaganego zakresu `ability` albo sklep jest zawieszony w zakresie tej operacji. |
| `404` | `resource_not_found` | Oferta lub zamówienie nie istnieje albo należy do innego sklepu. |
| `409` | `order_state_conflict` / `idempotency_key_payload_mismatch` / `idempotency_key_in_progress` | Niedozwolone przejście stanu zamówienia albo kolizja klucza idempotencji. |
| `413` | `payload_too_large` | Przekroczony maksymalny rozmiar ciała żądania. |
| `422` | `validation_failed` / `stale_source_snapshot` / `invalid_pickup_code` / `pickup_code_locked` | Błąd walidacji pól, przeterminowany zrzut stanów lub błędny kod odbioru. |
| `429` | `rate_limit_exceeded` | Przekroczony limit żądań w oknie czasowym (z nagłówkiem `Retry-After`). |
| `500` | `internal_error` | Nieobsłużony błąd serwera (bez śladu stosu na produkcji). |

### 7.2. Przykład 1: Wsadowa aktualizacja stanów i cen (`POST /api/v1/shop/stock/batch`)

**Żądanie:**
```http
POST /api/v1/shop/stock/batch HTTP/1.1
Host: aikwarium.pl
Authorization: Bearer akw_shop_14|9f8e7d6c5b4a...
Accept: application/json
Content-Type: application/json
Idempotency-Key: 550e8400-e29b-41d4-a716-446655440000
```
```json
{
  "quantity_mode": "physical_minus_reserved",
  "source_captured_at": "2026-12-01T11:40:05Z",
  "items": [
    {
      "location_id": 12,
      "external_sku": "RYB-NEON-INNESA-M",
      "physical_qty": 35,
      "price_grosze": 650
    },
    {
      "offer_id": 842,
      "physical_qty": 4,
      "price_grosze": 18900
    },
    {
      "location_id": 12,
      "external_sku": "NIEZNANY-KOD",
      "physical_qty": 2
    }
  ]
}
```

**Odpowiedź (`200 OK`):** *(dla pierwszej pozycji 5 sztuk jest już w `reserved_qty`, więc `free_qty` wynosi `30`; trzecia pozycja zwraca błąd bez blokowania dwóch pierwszych)*
```json
{
  "data": {
    "synced_at": "2026-12-01T11:40:06Z",
    "fresh_until": "2026-12-01T11:55:05Z",
    "shop_in_stock_eligible": true,
    "updated_count": 2,
    "unchanged_count": 0,
    "failed_count": 1,
    "results": [
      {
        "index": 0,
        "offer_id": 510,
        "external_sku": "RYB-NEON-INNESA-M",
        "status": "updated",
        "free_qty": 30,
        "reserved_qty": 5,
        "price_grosze": 650,
        "in_stock": true
      },
      {
        "index": 1,
        "offer_id": 842,
        "external_sku": "FILTR-KASKADA-200",
        "status": "updated",
        "free_qty": 4,
        "reserved_qty": 0,
        "price_grosze": 18900,
        "in_stock": true
      },
      {
        "index": 2,
        "offer_id": null,
        "external_sku": "NIEZNANY-KOD",
        "status": "failed",
        "error_code": "offer_mapping_not_found",
        "message": "Nie znaleziono oferty dla podanego location_id i external_sku."
      }
    ]
  }
}
```

### 7.3. Przykład 2: Szczegóły zamówienia (`GET /api/v1/shop/orders/ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4`)

**Odpowiedź (`200 OK`):**
```json
{
  "data": {
    "public_id": "ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4",
    "ean13": "2001200001457",
    "order_version": 3,
    "state": "paid",
    "fulfilment_mode": "in_stock",
    "payment_mode": "online",
    "currency": "PLN",
    "total_grosze": 3250,
    "paid_grosze": 3250,
    "refunded_grosze": 0,
    "commission_bps": 0,
    "commission_grosze": 0,
    "location": {
      "id": 12,
      "name": "Sklep Mokotów",
      "city": "Warszawa",
      "address": "ul. Puławska 100"
    },
    "deadlines": {
      "decision_due_at": null,
      "payment_due_at": null,
      "pickup_due_at": null
    },
    "requires_pickup_code": true,
    "requires_nip_on_receipt": true,
    "pseudonymized": false,
    "contact": {
      "nick": "Marek_Akwarium",
      "email": "marek@example.pl",
      "phone": "+48 600 100 200"
    },
    "invoice": {
      "buyer_nip": "5252674798",
      "company_name": "Pracownia Zieleni Sp. z o.o.",
      "address": "ul. Kwiatowa 4, 02-500 Warszawa"
    },
    "items": [
      {
        "id": 901,
        "offer_id": 510,
        "external_sku": "RYB-NEON-INNESA-M",
        "area": "fauna",
        "legacy_id": "FN0001",
        "name": "Neon Innesa (Paracheirodon innesi)",
        "variant": "Rozmiar M (2–2,5 cm)",
        "price_grosze": 650,
        "qty_requested": 5,
        "qty_confirmed": 5,
        "refunded_qty": 0
      }
    ],
    "created_at": "2026-12-01T11:41:10Z",
    "paid_at": "2026-12-01T11:41:48Z"
  }
}
```

### 7.4. Przykład 3: Potwierdzenie wydania oraz anulowanie z powodem

**Potwierdzenie wydania (`POST /api/v1/shop/orders/ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4/confirm-pickup`):**
```json
{
  "pickup_code": "482917"
}
```
Odpowiedź (`200 OK`):
```json
{
  "data": {
    "public_id": "ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4",
    "state": "picked_up",
    "order_version": 5,
    "picked_up_at": "2026-12-01T16:12:04Z"
  }
}
```

**Anulowanie zamówienia „Na stanie” przez sklep (`POST /api/v1/shop/orders/ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4/cancel`):**
```json
{
  "reason_code": "livestock_mortality_or_illness",
  "note": "Objawy choroby w zbiorniku sprzedażowym przed odłowem"
}
```
Odpowiedź (`200 OK`):
```json
{
  "data": {
    "public_id": "ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4",
    "state": "closed",
    "order_version": 4,
    "refund": {
      "status": "pending",
      "amount_grosze": 3250
    },
    "cancellation_standing": {
      "window_days": 30,
      "cancelled_in_stock_count": 1,
      "paid_in_stock_count": 18,
      "rate_bps": 555,
      "max_bps": 500,
      "in_stock_suspended": true
    }
  }
}
```

### 7.5. Przykład 4: Wychodzący webhook do systemu sklepu

```http
POST /webhooks/aikwarium HTTP/1.1
Host: erp.sklep-przyklad.pl
Content-Type: application/json; charset=utf-8
X-Aikwarium-Event: order.created
X-Aikwarium-Delivery-Id: whd_01JDP8A1B2C3D4E5F6G7H8J9K0
X-Aikwarium-Timestamp: 1796115709
X-Aikwarium-Signature: t=1796115709,v1=7c4a8d09ca3762af61e59520943dc26494f8941b88a1e6f2c9a0d3b5e7f1a2c4
```
```json
{
  "delivery_id": "whd_01JDP8A1B2C3D4E5F6G7H8J9K0",
  "event": "order.created",
  "occurred_at": "2026-12-01T11:41:48Z",
  "shop_id": 14,
  "data": {
    "public_id": "ord_01JDP7K9V3R8M2N4Q6T8W0Y2Z4",
    "ean13": "2001200001457",
    "order_version": 3,
    "state": "paid",
    "fulfilment_mode": "in_stock",
    "payment_mode": "online",
    "location_id": 12,
    "total_grosze": 3250,
    "paid_grosze": 3250,
    "items": [
      {
        "offer_id": 510,
        "external_sku": "RYB-NEON-INNESA-M",
        "qty": 5,
        "price_grosze": 650
      }
    ]
  }
}
```

---

## 8. Testy kontraktowe (`tests/Feature/Shops/Api/`)

Wszystkie testy wykonują się lokalnie w ramach `composer check` bez ruchu sieciowego (`Http::preventStrayRequests()`, `Http::fake()` dla wychodzących webhooków i `FakePaymentGateway` dla zwrotów):

1. **Uwierzytelnianie, zakresy i izolacja (`ShopApiAuthContractTest`):**
   - brak nagłówka `Bearer`, niepoprawny sekret, unieważniony lub przeterminowany token → HTTP `401` ze spójną kopertą `error.code = 'unauthenticated'`,
   - token z samym `stock:write` wywołujący `GET /orders` lub `POST /orders/{id}/cancel` → HTTP `403` (`insufficient_scope`),
   - próba odczytu i mutacji oferty oraz zamówienia należącego do innego sklepu → HTTP `404` (`resource_not_found`),
   - wymuszony wyjątek w akcji na trasie `/api/*` przy `config('app.debug' => false)` → odpowiedź JSON `500` (`internal_error`) zamiast szablonu HTML.
2. **Wsadowe stany, ceny Omnibus i próg świeżości (`ShopApiStockBatchContractTest`):**
   - tryb `physical_minus_reserved`: przy `physical_qty = 10` i aktywnej rezerwacji `reserved_qty = 3` oferta otrzymuje `free_qty = 7` (brak nadpisania zarezerwowanych sztuk),
   - zmiana `price_grosze` tworzy nowy wpis w `shop_offer_price_history`, a cena niższa lub równa aktywnej promocji odrzuca tylko tę pozycję kodem `price_below_active_promo`,
   - próba nadpisania przez API oferty z `stock_source = 'backoffice'` odrzuca pozycję kodem `managed_by_backoffice`,
   - z użyciem `Carbon::setTestNow()`: świeżo zsynchronizowana oferta ma `inStock = true` w `PublicOffers`; przesunięcie czasu o `integration_freshness_minutes + 1` minutę bez kolejnego wsadu zmienia `inStock` na `false` („Do potwierdzenia”), a kolejny wsad (także bez zmiany liczby sztuk) przywraca `inStock = true`,
   - odrzucenie wsadu ze znacznikiem `source_captured_at` starszym niż próg świeżości (`422 stale_source_snapshot`).
3. **Idempotencja i limity (`ShopApiIdempotencyAndRateLimitTest`):**
   - brak `Idempotency-Key` na `POST` → `400`, powtórzenie tego samego żądania → identyczny kod i ciało z `Idempotency-Replayed: true` i pojedynczy wpis ruchu w bazie, inne ciało pod tym samym kluczem → `409`,
   - przekroczenie limitu `stock_batch_per_minute` i `requests_per_minute` → `429` z nagłówkiem `Retry-After`.
4. **Cykl zamówienia i webhooki HMAC (`ShopApiOrdersAndWebhooksContractTest`):**
   - zamówienie „Na stanie” nie emituje webhooka `order.created` ani kontaktu klienta w stanie nieopłaconym; przejście do `paid` wysyła po `afterCommit` webhook z podpisem `X-Aikwarium-Signature` weryfikowalnym funkcją `hash_hmac('sha256', ...)` i bez danych osobowych w ładunku,
   - rotacja sekretu webhooka dołącza dwa podpisy `v1=` w oknie przejściowym i jeden po jego upływie,
   - `confirm-pickup` odrzuca błędny `pickup_code`, blokuje zgadywanie po 5 nieudanych próbach i wydaje zamówienie przy poprawnym kodzie,
   - `cancel` z powodem na opłaconym zamówieniu „Na stanie” zleca zwrot 100%, zeruje `Offer.free_qty`, nalicza wskaźnik anulowań i po przekroczeniu progu zawiesza status „Na stanie” sklepu,
   - blokada adresów prywatnych i lokalnych (SSRF) przy zapisie i wysyłce webhooka, harmonogram ponowień po kodzie `503` oraz automatyczne wyłączenie endpointu po serii błędów (`webhook_circuit_breaker_failures`).

---

## 9. Plan wtyczek i połączeń z popularnymi systemami sprzedaży

Zgodnie z `docs/02-projekt/25-oferty-na-stanie.md` (§4) gotowe połączenia będziemy budować w kolejności wynikającej z rozmów z pierwszymi partnerskimi sklepami. Nie zakładamy z góry nazw ani kształtu cudzych interfejsów — każdy gotowy konektor lub wtyczka musi rozmawiać z Aikwarium **wyłącznie przez opisane wyżej publiczne API `/api/v1/shop`**, dzięki czemu rdzeń platformy pozostaje czysty i niezależny od zmian u dostawców zewnętrznych.

### 9.1. Trzy klasy środowisk spotykane w sklepach akwarystycznych

| Klasa systemu w sklepie | Typowa topologia techniczna | Sposób spięcia z `/api/v1/shop` |
|---|---|---|
| **1. Stacjonarne programy magazynowo-sprzedażowe na komputerze Windows w sklepie** | Lokalny silnik bazy danych na zapleczu sklepu, komputer za routerem operatora komórkowego/kablowego (NAT, brak publicznego adresu IP i certyfikatu HTTPS), często wyłączany po zamknięciu sklepu. | Lekki lokalny konektor działający w tle na komputerze sklepu: co 3–5 min wysyła wychodzący `POST /stock/batch` (`physical_minus_reserved`) i odpytuje `GET /orders?updated_since=...` (brak konieczności otwierania portów przychodzących na routerze sklepu; po wyłączeniu komputera na noc oferty bezpiecznie przechodzą na „Do potwierdzenia”). |
| **2. Chmurowe programy magazynowo-fakturowe i chmurowe systemy kasowe POS** | Dostęp przez przeglądarkę/terminal, dane na serwerach dostawcy systemu, często dostępny zdalny interfejs REST oraz powiadomienia o zmianie stanu po sprzedaży. | Dwukierunkowy mostek serwerowy (lub wbudowana integracja): odbiera webhooki z Aikwarium (`order.created`, `order.state_changed`) i przesyła zmiany stanów do `POST /stock/batch` z odświeżeniem okresowym pod próg świeżości. |
| **3. Platformy sklepów internetowych (SaaS oraz instalacje własne open-source)** | Sklep prowadzi już własną sprzedaż wysyłkową sprzętu i pokarmów w internecie, ma publiczne HTTPS i ustrukturyzowaną kartotekę produktów z kodami EAN/SKU. | Instalowalna wtyczka lub moduł integracyjny w panelu sklepu internetowego: mapuje wybrane kategorie/produkty na katalog Aikwarium, odbiera webhooki zamówień lokalnych z odbiorem osobistym i synchronizuje stany oraz ceny. |

### 9.2. Co należy sprawdzić przed budową połączenia z konkretnym systemem (checklista analityczna)

Przed podjęciem decyzji o budowie dedykowanej wtyczki lub konektora dla wskazanego przez sklepy programu należy zweryfikować w oficjalnej dokumentacji producenta oraz na żywej instalacji testowej siedem punktów:

1. **Dostępność i koszt licencji integracyjnej po stronie sklepu:** czy oficjalny mechanizm odczytu stanów i zapisu rezerwacji/zamówień jest dostępny w podstawowym pakiecie używanym przez sklep, czy wymaga dokupienia przez właściciela sklepu płatnego rozszerzenia producenta (wysoka dopłata licencyjna u dostawcy zewnętrznego może zdyskwalifikować integrację dla mikro-sklepu).
2. **Oficjalna ścieżka dostępu do danych (zakaz bezpośredniego zapisu do cudzych tabel SQL):** czy producent udostępnia udokumentowany, wspierany interfejs programistyczny (lokalną bibliotekę obiektową, lokalną usługę HTTP albo zdalne API REST/GraphQL) gwarantujący zachowanie spójności indeksów i uprawnień przy aktualizacjach programu sklepu.
3. **Model stanów i rezerwacji w programie sklepu:** czy program rozróżnia stan fizyczny od stanu dyspozycyjnego (pomniejszonego o rezerwacje), jak obsługuje wiele magazynów/placówek w ramach jednej firmy oraz czy pozwala utworzyć rezerwację ilościową pod opłacone zamówienie z Aikwarium przed wystawieniem paragonu fiskalnego przy odbiorze.
4. **Sposób wykrywania zmian i własne limity systemu sklepu:** czy system sklepu udostępnia filtr „zmienione od czasu T” (*delta*) dla stanów i cen, czy wymaga okresowego odczytu pełnej listy towarów, oraz jakie nakłada limity zapytań na minutę/dobę w planach chmurowych.
5. **Identyfikacja żywych zwierząt i roślin bez fabrycznych kodów EAN:** sprzęt i pokarmy mają kody EAN producenta, natomiast ryby i rośliny w programach sklepów mają wyłącznie wewnętrzne symbole lub nazwy własne — trzeba sprawdzić, które pole kartoteki (symbol/SKU, kod wewnętrzny PLU, pole dodatkowe) jest stabilne i posłuży jako `external_sku` w `PATCH /offers/{offerId}/mapping`.
6. **Jednostki miary i podzielność:** jak program sklepu zapisuje sztuki vs porcje/wagę (w Aikwarium ilości zamówień `qty` są liczbami całkowitymi, więc pozycje ważone wymagają przeliczenia na zdefiniowane warianty jednostkowe, np. porcja 100 g / koszyczek).
7. **Obieg fiskalizacji przedpłaty online i NIP nabywcy:** w jaki sposób sprzedawca w danym programie zatwierdza wydanie zamówienia już opłaconego online przez operatora płatności (forma płatności „przedpłata / operator zewnętrzny” zamiast „gotówka”, automatyczne przeniesienie `buyer_nip` na paragon fiskalny z art. 106b ust. 5 VAT oraz obsługa ewentualnego anulowania przed wydaniem).

---

## 10. Ustawienia `SettingKey` i pakiety wdrożenia

### 10.1. Nowy klucz `SettingKey::ShopIntegrationApi` (`shops.integration.api`, grupa `Sklepy`)

Wszystkie limity i progi techniczno-biznesowe API są wersjonowanymi ustawieniami w panelu `/admin` (sekrety kryptograficzne nigdy nie trafiają do tego klucza):

| Pole w `shops.integration.api` | Typ i reguła walidacji | Wartość domyślna | Znaczenie |
|---|---|---|---|
| `enabled` | `bool` | `true` | Globalny wyłącznik publicznego API integracji sklepów. |
| `max_tokens_per_shop` | `int`, `1..50` | `5` | Maksymalna liczba aktywnych tokenów Sanctum na jeden sklep. |
| `requests_per_minute` | `int`, `10..6000` | `120` | Limit żądań odczytu i pojedynczych operacji na minutę per sklep. |
| `stock_batch_per_minute` | `int`, `1..600` | `30` | Limit wywołań `POST /stock/batch` na minutę per sklep. |
| `stock_batch_max_items` | `int`, `1..2000` | `500` | Maksymalna liczba pozycji w jednym wsadzie aktualizacji stanów i cen. |
| `max_payload_bytes` | `int`, `16384..5242880` | `1048576` | Maksymalny rozmiar ciała żądania JSON (1 MB). |
| `invalid_auth_per_minute` | `int`, `5..300` | `20` | Limit błędnych prób uwierzytelnienia tokenem na minutę per IP. |
| `idempotency_ttl_hours` | `int`, `1..168` | `24` | Czas przechowywania kluczy `Idempotency-Key` i ich zapisanych odpowiedzi. |
| `pickup_code_max_attempts` | `int`, `3..20` | `5` | Limit nieudanych prób weryfikacji kodu odbioru (spójny z panelem sklepu). |
| `webhook_timeout_seconds` | `int`, `2..15` | `5` | Limit czasu oczekiwania na odpowiedź HTTP `2xx` z serwera sklepu. |
| `webhook_backoff_seconds` | `list<int>`, `1..10` pozycji | `[60, 300, 1800, 7200, 28800]` | Kolejne odstępy ponowień nieudanego webhooka (w sekundach). |
| `webhook_circuit_breaker_failures` | `int`, `3..200` | `20` | Liczba kolejnych błędów dostarczenia wyłączająca automatycznie endpoint sklepu. |
| `webhook_secret_grace_hours` | `int`, `1..168` | `24` | Czas równoległego podpisywania poprzednim sekretem po rotacji klucza HMAC. |
| `webhook_log_retention_days` | `int`, `1..90` | `14` | Okres przechowywania wpisów w `shop_webhook_deliveries`. |
| `deprecation_days` | `int`, `15..365` | `90` | Minimalny okres równoległego utrzymania wycofywanej wersji API. |

*(Próg świeżości stanu `integration_freshness_minutes` oraz parametry wskaźnika anulowań znajdują się we wspólnym kluczu `SettingKey::ShopInStockPolicy` zdefiniowanym w `docs/02-projekt/21-system-dla-sklepow.md` §5.4).*

### 10.2. Pakiety wdrożenia dopasowane do wykonawców, zależności i kryteria odbioru

Przed uruchomieniem Pakietu 1 koordynator jednorazowo dodaje pakiet `laravel/sanctum` do `composer.json`. Pozostałe prace nie wymagają żadnych zewnętrznych bibliotek.

```mermaid
flowchart LR
    wymagania["Wymaganie wstępne: Magazyn 1–4 (21-system-dla-sklepow.md) + Płatności 1–2 (24-platnosci-online.md) + laravel/sanctum"] --> fundament_api["1. Fundament Sanctum, SettingKey, idempotencja i błędy JSON"]
    fundament_api --> wsad_stanow["2. Wsad stanów i cen (POST /stock/batch) oraz świeżość Na stanie"]
    fundament_api --> zamowienia_webhooki["3. Endpointy zamówień i wychodzące webhooki HMAC-SHA256"]
    wsad_stanow --> panele_api["4. Ekrany tokenów i webhooków w /panel-sklepu i /admin + instrukcja integracji"]
    zamowienia_webhooki --> panele_api
```

| Kolejność i nazwa pakietu | Profil wykonawcy | Zależności | Zakres prac i główne elementy | Kryteria odbioru sprawdzalne testami Pest (`composer check`) |
|---|---|---|---|---|
| **1. Fundament Sanctum tokenu sklepu, `SettingKey::ShopIntegrationApi`, idempotencja i koperta błędów** | **Złożona logika** | Pakiety 1–4 z `21-system-dla-sklepow.md`, `laravel/sanctum` w `composer.json` | Dodanie `HasApiTokens` na `Shop` i prefiksu `akw_shop_`; migracje: `personal_access_tokens`, `shop_offers.external_sku`, `shop_orders.public_id`, `shop_api_idempotency_keys`; `SettingKey::ShopIntegrationApi`; rejestracja `routes/api.php` w `bootstrap/app.php`, poprawka JSON `500` dla `api/*` w `app/Exceptions/Handler.php`; middleware `EnsureShopApiToken`, `RequireApiIdempotency`, `RateLimiter`; akcje tworzenia/unieważniania tokenów sklepu; endpointy `GET /status`, `GET /offers`, `PATCH /offers/{offerId}/mapping`. | 1) `SettingsTest` potwierdza reguły `SettingKey::ShopIntegrationApi`;<br>2) Testy kontraktowe potwierdzają kody `400`, `401`, `403` (`insufficient_scope`, `shop_suspended`), `404` (izolacja między sklepami), `409` (kolizja `Idempotency-Key`), `429` (`Retry-After`) oraz `500` w formacie JSON bez HTML;<br>3) `ArchTest` pozostaje zielony (brak `App\Http` w `App\Domain`). |
| **2. Wsadowa synchronizacja stanów i cen (`POST /stock/batch`) oraz świeżość „Na stanie”** | **Złożona logika** | Pakiet API 1 *(może iść równolegle z Pakietem API 3 w osobnej kopii roboczej)* | Akcja domenowa `SyncShopStockBatch` (blokady rosnąco po `offer_id`, tryby `physical_minus_reserved` i `explicit_free`, kontrola `source_captured_at`, walidacja cen i zapis `PriceHistory` Omnibus, blokada ofert z `stock_source = 'backoffice'`, aktualizacja `stock_synced_at`); kontroler `StockBatchController` z limitem rozmiaru ładunku i dedykowanym `RateLimiter`. | 1) W trybie `physical_minus_reserved` aktywne `reserved_qty` pomniejsza `free_qty` bez ryzyka podwójnej sprzedaży;<br>2) Częściowo błędny wsad aktualizuje poprawne pozycje i zwraca precyzyjny raport błędów dla odrzuconych wierszy;<br>3) `Carbon::setTestNow()` potwierdza utratę statusu „Na stanie” dokładnie po `integration_freshness_minutes` i jego natychmiastowy powrót po kolejnym wsadzie. |
| **3. Endpointy zamówień i wychodzące webhooki z podpisem HMAC-SHA256** | **Złożona logika** | Pakiet API 1 *(równolegle z Pakietem API 2)* | Migracja `shop_webhook_endpoints` i `shop_webhook_deliveries`; walidator URL i ochrona SSRF (prywatne IP, brak przekierowań); podpis HMAC-SHA256 z dwukluczową rotacją sekretu, zadanie `DeliverShopWebhookJob` (`afterCommit`, wykładnicze ponowienia, wyłącznik awaryjny i czyszczenie retencji); endpointy `GET /orders`, `GET /orders/{publicId}`, `POST .../prepare`, `ready`, `confirm-pickup`, `cancel`, `approve`, `reject` oraz endpointy `/webhooks/*`. | 1) Zamówienie „Na stanie” emituje `order.created` dopiero po `Confirmed → Paid`, bez danych osobowych w ładunku i z podpisem `X-Aikwarium-Signature` zgodnym z wektorem testowym;<br>2) `confirm-pickup` egzekwuje 6-cyfrowy `pickup_code` i blokadę po 5 błędnych próbach; `cancel` wywołuje `CancelInStockOrder`, zleca zwrot 100%, zeruje `Offer.free_qty` i aktualizuje wskaźnik anulowań;<br>3) Adresy lokalne/prywatne w URL webhooka są odrzucane, a seria niepowodzeń uruchamia wyłącznik awaryjny. |
| **4. Panel sklepu (`/panel-sklepu`), panel `/admin` i instrukcja dla integratorów** | **UI** + **Proste** | Pakiet API 2 i Pakiet API 3 | Strona *Integracja API* w `/panel-sklepu` (tworzenie tokenów wyłącznie przez właściciela z jednorazowym wyświetleniem i kopiowaniem sekretu, unieważnianie, `last_used_at`, formularz URL webhooka, przycisk *Wyślij testowy ping*, tabela ostatnich dostarczeń); pole `external_sku` w formularzu oferty i eksporcie/imporcie CSV; widok diagnostyczny wyłączonych endpointów webhooków w `/admin`; zwięzła strona pomocy technicznej z opisem nagłówków i przykładami wywołań. | 1) Pracownik sklepu nie może utworzyć tokenu ani podejrzeć sekretów webhooka (`403`), właściciel widzi pełny token wyłącznie przy utworzeniu;<br>2) Przycisk *Wyślij testowy ping* rejestruje przesyłkę `webhook.ping` i pokazuje wynik dostarczenia (`Http::fake()`);<br>3) Administrator widzi sklepy z wyłącznikiem awaryjnym webhooka bez dostępu do jawnych sekretów podpisu. |

---

## 11. API konta akwarysty i aplikacji mobilnej (`/api/v1`)

Obok `/api/v1/shop/*` w `routes/api.php` dołączany jest osobny plik `routes/api_mobile.php` (prefiks `/api/v1`, nazwy `api.v1.*`) obsługujący konto akwarysty w oparciu o `HasApiTokens` na `App\Models\User` i tę samą kopertę błędów `ApiError`.

### 11.1. Izolacja tokenów, wygasanie i ustawienie `SettingKey::MobileApi`

- Tokeny mobilne mają `tokenable_type = App\Models\User` i jedną zdolność `mobile:app`. Middleware `EnsureMobileApiToken` odrzuca tokeny sklepu (`Shop`), a `EnsureShopApiToken` odrzuca tokeny użytkownika (`User`).
- Parametry steruje wersjonowane ustawienie `SettingKey::MobileApi` (`mobile.api`): `enabled`, `min_app_version`, `max_devices_per_user` (domyślnie `5`), `idle_days` (`60` dni od `last_used_at`), `max_age_days` (`365` dni od `created_at`), `login_per_ip_per_minute` (`20`), `login_per_email_per_minute` (`5`), `requests_per_minute` (`120`).
- Wygasły token jest usuwany i zwraca `401 token_expired`. `EnsureMobileApiToken` weryfikuje ponadto zawieszenie (`403 account_suspended`), niepotwierdzony e-mail (`403 email_unverified`) i aktualność zgód (`403 consents_required` z `details.required_version`), odświeża `last_used_at` maksymalnie raz na 60 s oraz dodaje nagłówki `X-Request-Id` i `X-Min-App-Version`.
- Zmiana hasła, reset hasła, zawieszenie konta i jego usunięcie odwołują wszystkie tokeny użytkownika w akcjach domeny (`ChangePassword`, `ChangeAccess`, `DeleteAccount`).

### 11.2. Zestawienie endpointów pakietu 1

| Metoda i ścieżka | Dostęp | Działanie |
|---|---|---|
| `GET /api/v1/bootstrap` | Publiczny | Zwraca `enabled`, `min_app_version`, wersję wymaganych zgód oraz podsumowanie planów Free (`tank`) i Pro (`fishroom`). |
| `POST /api/v1/auth/register` | Publiczny (limit IP `RegistrationRate`) | Rejestracja konta akwarysty przez `RegisterAccount` z wymaganymi zgodami; nie wydaje tokenu przed potwierdzeniem e-maila (`status: verification_required`). |
| `POST /api/v1/auth/login` | Publiczny (limity per IP i per e-mail) | Weryfikacja hasła (z migracją skrótów WordPressa), jednolity błąd `401 invalid_credentials`, limit urządzeń z usuwaniem najdawniej używanego tokenu, wpis w dzienniku aktywności, zwrot tokenu i danych konta (`Free` / `Pro`). |
| `POST /api/v1/auth/logout` | Token `mobile:app` (bez wymogu aktualnych zgód) | Odwołuje bieżący token urządzenia. |
| `GET /api/v1/auth/devices` | Token `mobile:app` (bez wymogu aktualnych zgód) | Lista aktywnych urządzeń konta (`name`, `created_at`, `last_used_at`, `is_current`). |
| `DELETE /api/v1/auth/devices/{id}` | Token `mobile:app` (bez wymogu aktualnych zgód) | Odwołuje wskazane własne urządzenie (cudze lub nieistniejące zwraca `404`). |
| `DELETE /api/v1/auth/devices` | Token `mobile:app` (bez wymogu aktualnych zgód) | Wylogowuje wszystkie urządzenia konta oprócz bieżącego. |
| `GET /api/v1/me` | Token `mobile:app` + aktualne zgody | Profil konta, poziom (`tank` / `fishroom`, `Free` / `Pro`) i mapa uprawnień z `ResolveAccess`. |
| `PATCH /api/v1/me` | Token `mobile:app` + aktualne zgody | Aktualizacja pól profilu (`name`, `city`) przez wspólną akcję `UpdateAccountProfile`. |
| `POST /api/v1/consents` | Token `mobile:app` (bez wymogu aktualnych zgód) | Akceptacja aktualnej wersji dokumentów przez `AcceptConsents`. |
| `DELETE /api/v1/me` | Token `mobile:app` (bez wymogu aktualnych zgód) | Usunięcie konta przez `DeleteAccount` po potwierdzeniu polem `current_password`. |
