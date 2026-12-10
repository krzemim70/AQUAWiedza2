# Sprzedaż, konwersja, reklamy, zgody i SEO w Aikwarium

## 1. Co już istnieje i można użyć ponownie
- **Oferty i ceny (`app/Domain/Shops`)**: [`PublicOffers`](../../app/Domain/Shops/Contracts/PublicOffers.php) (`forRecords`, `forEan`, `forOffers`, `promoted`, `activeCities`), [`PublicOffer`](../../app/Domain/Shops/Data/PublicOffer.php), [`PromotedOfferCard`](../../app/Domain/Shops/Data/PromotedOfferCard.php), [`EffectivePrice`](../../app/Domain/Shops/EffectivePrice.php), [`PriceHistory`](../../app/Domain/Shops/PriceHistory.php) (najniższa cena z 30 dni, Omnibus), [`OfferAvailability`](../../app/Domain/Shops/OfferAvailability.php) (dopasowanie miasta i zasięgu dowozu), [`offer-price.blade.php`](../../resources/views/components/offer-price.blade.php).
- **Koszyk i próg darmowej dostawy**: [`ChangeCart`](../../app/Domain/Shops/Actions/ChangeCart.php), [`ListCart`](../../app/Domain/Shops/Actions/ListCart.php) (`countFor`, `handle`), [`CartController`](../../app/Http/Controllers/CartController.php) (`cart.show`, `cart.add`, `cart.update`, `cart.remove`), [`Location`](../../app/Domain/Shops/Models/Location.php) ma już gotowe kolumny `delivery_enabled`, `delivery_radius_km`, `delivery_fee_grosze`, `delivery_free_from_grosze` oraz metody `offersDelivery()` i `deliveryFeeFor($subtotal)`.
- **Wyszukiwarka, promocje, kampanie**: [`PublicSearchController`](../../app/Http/Controllers/PublicSearchController.php) (`catalog.search` `/szukaj`) + [`SearchCatalog`](../../app/Domain/Advisor/Actions/SearchCatalog.php) (obsługa nazw, ID i kodów EAN/UPC); [`PromotionsController`](../../app/Http/Controllers/PromotionsController.php) (`promotions.index` `/promocje`, `promotions.show` `/promocje/{campaign}`); [`Campaigns`](../../app/Domain/Campaigns/Contracts/Campaigns.php) (`active`, `findActiveBySlug`, `activeByIds`).
- **Katalog, zgodność i produkt**: [`Catalog`](../../app/Domain/KnowledgeBase/Contracts/Catalog.php) (`snapshot`, `find`, `labels`, `thumbnailPhotos`, `fold`), [`Area`](../../app/Domain/KnowledgeBase/Models/Area.php) (5 obszarów z `Decorations`), [`CompatibilityEngine`](../../app/Domain/Advisor/Engine/Compatibility/CompatibilityEngine.php) (z dowodami `Evidence`), [`CatalogController`](../../app/Http/Controllers/CatalogController.php) (`catalog.show`), [`AdvisorCardActions`](../../app/View/Components/AdvisorCardActions.php).
- **SEO, bezpieczeństwo i ustawienia**: [`PublicSeo`](../../app/Domain/Seo/Contracts/PublicSeo.php), [`SeoController`](../../app/Http/Controllers/SeoController.php) (`robots`, `sitemap`), [`RedirectLegacyUrls`](../../app/Http/Middleware/RedirectLegacyUrls.php), [`SecurityHeaders`](../../app/Http/Middleware/SecurityHeaders.php) (`CSP_ENFORCE`, `/csp-raport`), [`PageController`](../../app/Http/Controllers/PageController.php) (tabela ciasteczek na `/prywatnosc`), klucze [`SettingKey`](../../app/Domain/Settings/SettingKey.php) (`SearchMinChars`, `SearchMaxHits`, `ShopPromo`, `ShopLocalDelivery`, `ShopOrders`, `ShopBilling`, `SeoSitemapSections`, `DropCookieDays`).

## 2. Luki funkcjonalne i SEO
- **Wyszukiwarka i listy ofert**: `/szukaj` nie ma żadnych filtrów, sortowania, paginacji ani kolumny bocznej (sztywny limit `SearchMaxHits=20`); `/promocje` ma tylko prosty formularz górny (`miasto`, `obszar`), bez paginacji, szuflady mobilnej i miejsca na baner.
- **Reklamy i CSP**: brak modelu slotów/banerów; [`SecurityHeaders`](../../app/Http/Middleware/SecurityHeaders.php) ma stałą `self::CSP` bez `frame-src` i bez warunkowego dopuszczania hostów sieci reklamowych wyłącznie po zgodzie marketingowej.
- **Strona produktu**: brak sekcji podobnych rekordów z ofertami (zgodnych z parametrami bazy wiedzy) i brak wydzielonej sekcji ofert promowanych.
- **Koszyk (cross-sell)**: `CartController::add` robi twardy redirect do `/koszyk` bez okna potwierdzenia, paska postępu darmowej dostawy i propozycji z tej samej placówki sklepu.
- **Strona główna i zgoda na ciasteczka**: `/` nie pokazuje promowanych ofert; serwis nie ma banera zgód na ciasteczka (RODO/PKE) ani mechanizmu ciasteczek personalizacyjnych (ostatnio oglądane, miasto).
- **Luki SEO (z priorytetami)**:
  1. **[P0]** Brak JSON-LD `Product` + `AggregateOffer`/`Offer` na `/katalog/{area}/{id}` (obecnie tylko `BreadcrumbList`).
  2. **[P0]** Rozbieżność `BreadcrumbList` na `/katalog/{area}/{id}` (pozycja 2 bez `item` URL; HTML ma 4 poziomy, JSON-LD ma 3).
  3. **[P0]** `canonical` w [`layouts/public.blade.php`](../../resources/views/layouts/public.blade.php): `/szukaj?q=...` łączy `noindex` z `<link rel="canonical">`; brak `noindex` dla wariantów filtrowanych `/promocje?...`; przy paginacji `url()->current()` zetnie `?page=N` do strony 1 (trzeba self-canonical z `?page=N`).
  4. **[P0]** [`home.blade.php`](../../resources/views/public/home.blade.php): `Organization.logo` wskazuje `favicon.ico` (wymagane PNG/SVG >= 112 px), brak `SearchAction` w `WebSite`.
  5. **[P0]** [`SeoController::sitemap`](../../app/Http/Controllers/SeoController.php) pomija aktywne `/promocje/{campaign}` i `/sklepy/{shop}/opinie`; `SeoSitemapSections` nie wymienia jawnie `decorations`.
  6. **[P1]** Brak `og:type="product"` i wymiarów `og:image:width/height` dla zdjęć produktów; brak `BreadcrumbList` na `/szukaj` i `/promocje*`; brak paginacji na `/szukaj` i `/promocje`.
  7. **[P2]** Hero na `/` używa JPG bez WebP/AVIF; brak `<link rel="preload">` dla `inter-latin-ext-400` (polskie znaki na LCP); strony prawne „w przygotowaniu” są w `sitemap.xml` (ryzyko thin content).

## 3. Model danych, „Promowane” i ustawienia `SettingKey`
- **Rozróżnienie pojęć**: istniejące w kodzie „Promocja” (`promo_price_grosze` + `PriceHistory`) = obniżka ceny; nowe **„Promowane”** = wyróżnienie oferty (osobny byt, nie zmienia ceny ani rankingu Doradcy).
  - **Źródła „Promowane”**: etap 1 (pilot bez opłat): nadawane w `/admin` z okresem, slotem/zakresem i powodem w audycie; etap 2: płatny pakiet sklepu w `/panel-sklepu` (stała stawka za dni z `SettingKey`, limit per sklep, bez aukcji CPC).
  - **Ochrona twardej zasady**: wyróżnienie nigdy nie ingeruje w `DropEngine`, `TankEngine`, `Guide`, `Verifier`, `CompatibilityEngine` ani `WaterHintsEngine`; na stronie produktu i `/` trafia wyłącznie do wydzielonego bloku z etykietą „Promowane” i objaśnieniem plasowania (bez sugestii dopasowania biologicznego).
- **Nowe tabele**:
  - `ad_slots` (`Campaigns`): `id`, `code` (`UQ`: `search_sidebar`, `promotions_sidebar`, `home_mid`, `product_bottom`), `name`, `mode` (`own_only`/`external_only`/`own_then_external`), `external_html` (sanitizowane/zaufane tylko dla admina, nullable), `external_provider` (nullable), `active`, `updated_by`.
  - `ad_banners` (`Campaigns`): `id`, `slot_id` (FK), `title`, `image_path`, `image_width`, `image_height`, `alt_text`, `target_url`, `starts_at`, `ends_at`, `priority`, `area_filter` (nullable), `city_key` (nullable), `active`, `created_by`; `IX(slot_id, active, starts_at, ends_at, priority)`.
  - `shop_featured_offers` (`Shops`): `id`, `offer_id` (FK `shop_offers`), `shop_id` (FK `shops`), `placement` (`home`/`product`/`all`), `source` (`admin`/`paid`), `starts_at`, `ends_at`, `priority`, `state` (`active`/`ended`), `created_by`, `reason`; `IX(state, placement, starts_at, ends_at, priority)`, `IX(shop_id, state)`.
- **Ciasteczka bez tabel PII**: `aikwarium_consent` (niezbędne, przechowuje wersję i wybory `{v, p, m}`, domyślnie brak zgody); opcjonalne tylko przy `p=true`: `aikwarium_recent` (do 10 par `area:id`, bez danych osobowych), `aikwarium_city` (wybrane miasto).
- **Lokalizacja i okolica (LOK1/START1)**: brak geolokalizacji po IP i zewnętrznych usług geokodowania. Źródła okolicy to wyłącznie wybór użytkownika: miasto z listy aktywnych miast (współrzędne jako średnia aktywnych placówek w mieście; miasta bez współrzędnych dopasowywane po nazwie) albo współrzędne z przeglądarki (`navigator.geolocation` tylko po kliknięciu, zaokrąglane do 2 miejsc po przecinku). Wybór zapisywany jest w sesji `home_location` bez zgody, a trwałe `aikwarium_city` wyłącznie dla miasta po zgodzie na personalizację (współrzędnych z przeglądarki nie zapisujemy w bazie ani w trwałym ciasteczku); parametry `miasto` i `promien` w URL mają zawsze pierwszeństwo, a „Cała Polska” czyści wybór. Oferty tylko do odbioru wymagają pełnego adresu placówki (ulica z numerem, kod pocztowy NN-NNN, miasto) i współrzędnych; niepełne są ukrywane w listingach z alertem w panelu sklepu. Przy pustej okolicy listingi pokazują oferty z wysyłką z całej Polski oraz prośbę „Powiadom mnie, gdy pojawi się sklep w moim mieście” (`shop_city_alerts`, `UNIQUE(user_id, city_key)`, limit `shops.city_alert_limit`).
- **Nowe klucze [`SettingKey`](../../app/Domain/Settings/SettingKey.php)**:
  - `CookieConsent` (`privacy.cookie_consent`): `{version, ttl_days: 180}`.
  - `AdSlotsPolicy` (`campaigns.ads`): `{enabled: true, external_enabled: false, csp_hosts: {script: [], frame: [], img: [], connect: []}}`.
  - `ShopFeatured` (`shops.featured`): `{home_limit: 8, product_limit: 4, max_days: 30, max_per_shop: 5, paid_enabled: false, daily_price_grosze: 0}`.
  - `CartUpsell` (`shops.cart.upsell`): `{enabled: true, free_delivery_multiplier: 1.2, max_items: 4}`.
  - `ListingConfig` (`advisor.search.listing`): `{per_page: 24, similar_limit: 4, recent_views_limit: 10}`.

## 4. Granice modułów i kontrakty
| Moduł | Własność | Kontrakty / Akcje (DTO, zero zapytań do cudzych tabel) |
|---|---|---|
| **Privacy** (nowy, wg `README.md`) | Stan zgody na ciasteczka (`necessary`/`personalization`/`marketing`) | `Privacy\Contracts\ConsentState` (`allowsPersonalization`, `allowsMarketing`, `needsBanner`), `SaveCookieConsent` |
| **Campaigns** | `ad_slots`, `ad_banners` (reklamy własne i zewnętrzne) | `Campaigns\Contracts\AdSlots::resolve(slot, area, city, marketingAllowed): ?AdSlotView`, `SaveAdBanner`, `SaveAdSlot` |
| **Shops** | `shop_featured_offers`, filtrowanie ofert, cross-sell koszyka | `PublicOffers::search(...)`, `PublicOffers::featured(...)`, `PublicOffers::forShopLocationInPriceRange(...)`, `Actions\SuggestCartAdditions`, `Actions\SaveFeaturedOffer` |
| **Advisor** | Dobór podobnych rekordów z KB (czysty PHP w `Engine`) | `Engine\SimilarRecords`, `Advisor\Contracts\SimilarCatalog::forRecord(Area, id, limit): list<SimilarRecord>` (z `Evidence`) |
| **Seo** | Dane strukturalne, `canonical`, `sitemap` | `Seo\StructuredData` (JSON-LD `Product`/`AggregateOffer`/`BreadcrumbList`/`SearchAction`), rozszerzenie `SeoController` |
| **Admin (Filament)** | Zarządzanie banerami, slotami i wyróżnieniami | `AdBannerResource`, `AdSlotResource`, `FeaturedOfferResource` (delegują do akcji domenowych, `activity_log`, Policy) |

## 5. Kolejność wdrożenia (6 pakietów kodu)
1. **Pakiet 1: Zgoda na ciasteczka i dynamiczne CSP**
   - Zmiany: `app/Domain/Privacy/*`, `app/Domain/Settings/SettingKey.php`, `app/Http/Controllers/CookieConsentController.php`, `routes/features/cookie-consent.php`, `app/Http/Middleware/SecurityHeaders.php`, `config/security.php`, `resources/views/components/cookie-banner.blade.php`, `resources/views/layouts/public.blade.php`, `resources/views/components/footer.blade.php`, `app/Http/Controllers/PageController.php`, `resources/views/public/page.blade.php`, `resources/js/app.js`.
   - Testy: domyślna odmowa; zapis/zmiana/cofnięcie zgody (JS i formularz POST bez JS); brak hostów reklamowych w CSP bez `marketing`; brak zewnętrznych hostów CSP na trasach prywatnych i w panelach; zaktualizowana tabela na `/prywatnosc`.
2. **Pakiet 2: Sloty reklamowe i panel admina (`Campaigns`)**
   - Zmiany: migracja `ad_slots` i `ad_banners`, `app/Domain/Campaigns/{Models,Data,Actions,Contracts/AdSlots.php}`, `app/Filament/Resources/{AdBannerResource,AdSlotResource}*`, `resources/views/components/ad-slot.blade.php`.
   - Testy: priorytet, okno `[starts_at, ends_at)`, filtr miasta/obszaru, całkowite pominięcie kodu zewnętrznego bez zgody `marketing`, autoryzacja/Policy i audyt w adminie, test Arch granic modułu.
3. **Pakiet 3: Układ kolumnowy, filtry sticky i szuflada mobilna (`/szukaj`, `/promocje`)**
   - Zmiany: `app/Domain/Advisor/Actions/SearchCatalog.php`, `app/Domain/Shops/Contracts/PublicOffers.php`, `app/Http/Controllers/{PublicSearchController,PromotionsController}.php`, `resources/views/public/search.blade.php`, `resources/views/promotions/{index,show,_filters}.blade.php`, komponent układu kolumnowego i szuflady mobilnej (`<dialog>`), `resources/css/app.css`, `resources/js/app.js`.
   - Testy: filtry (miasto, obszar, Na stanie, dowóz, zakres cen), sortowanie, paginacja, zachowanie parametrów w URL, wyszukiwanie po EAN z filtrami, obecność slotu banera.
4. **Pakiet 4: Model „Promowane” i sekcje na stronie produktu**
   - Zmiany: migracja `shop_featured_offers`, `app/Domain/Shops/{Models/FeaturedOffer.php,Actions/SaveFeaturedOffer.php,Contracts/PublicOffers.php}`, `app/Filament/Resources/FeaturedOfferResource*`, `app/Domain/Advisor/{Engine/SimilarRecords.php,Contracts/SimilarCatalog.php}`, `app/Http/Controllers/CatalogController.php`, `resources/views/public/catalog-product.blade.php`.
   - Testy: jednostkowe `SimilarRecords` dla 5 obszarów (brak danych -> pominięcie, wykluczenie sprzeczności opisu, dowód `Evidence`); Feature widoczności „Promowane”, wygaśnięcia, oznaczenia „Promowane” + Omnibus przy obniżce, niezmienności rankingu Doradcy; Arch czystości `Advisor\Engine`.
5. **Pakiet 5: Okno po „Dodaj do koszyka” z progiem darmowej dostawy**
   - Zmiany: `app/Domain/Shops/Actions/SuggestCartAdditions.php`, `app/Domain/Shops/Contracts/PublicOffers.php` (`forShopLocationInPriceRange`), `app/Http/Controllers/CartController.php` (`add` JSON + fallback redirect), `resources/views/components/cart-added-modal.blade.php`, `resources/views/layouts/public.blade.php`, `resources/js/app.js`.
   - Testy: brakująca kwota do `delivery_free_from_grosze`, dobór ofert tej samej placówki w przedziale `1 gr` do `round(missing * multiplier)`, zmiana mnożnika w `SettingKey`, wykluczenie pozycji z koszyka i własnego sklepu, dodanie kolejnej pozycji z modala, fallback bez JS.
6. **Pakiet 6: Personalizowane promowane na stronie głównej i poprawki SEO**
   - Zmiany: zapis `aikwarium_recent`/`aikwarium_city` przy zgodzie `personalization`, `app/Http/Controllers/HomeController.php`, `resources/views/public/home.blade.php`, `app/Domain/Seo/StructuredData.php`, `app/Http/Controllers/SeoController.php`, `resources/views/layouts/public.blade.php`, `resources/views/public/{catalog-product,search}.blade.php`, `resources/views/promotions/*.blade.php`.
   - Testy: zero ciasteczek personalizacji bez zgody i fallback do `user->city`/ogólnych promowanych; personalizacja po zgodzie (ostatnio oglądane, koszyk, miasto, `Accept-Language`/urządzenie); poprawność JSON-LD (`Product`, `AggregateOffer`, `BreadcrumbList`, `SearchAction`, PNG logo), `canonical`/`noindex` na filtrach i `?page=N`, rozszerzona `sitemap.xml`.

## 6. Ryzyka prawne i decyzje

Decyzje przyjęte na start (06.12.2026) są w rejestrze decyzji, punkt „Sprzedaż i konwersja”.

- **RODO i PKE (art. 399-400)**: ciasteczka personalizacyjne i kody sieci reklamowych wymagają uprzedniej, dobrowolnej zgody z domyślną odmową i równorzędnymi przyciskami („Akceptuj wszystkie” / „Tylko niezbędne” / „Ustawienia”) oraz stałego linku cofnięcia w stopce. Do aktualizacji Polityka prywatności (`/prywatnosc`) i przegląd prawnika (także wobec wcześniejszego wpisu w `00-decyzje.md` o braku banera).
- **Omnibus (art. 12a UPK), DSA (art. 26) i ustawa o zwalczaniu nieuczciwej konkurencji**: oferty promowane wymagają jednoznacznego oznaczenia „Promowane” i jawnej informacji o parametrach plasowania oraz o tym, kto sfinansował wyróżnienie; przy równoczesnej obniżce ceny nadal obowiązuje 30-dniowa historia `PriceHistory`.
- **CSP i zewnętrzne reklamy**: kod sieci reklamowej niesie ryzyko XSS/wycieku danych z koszyka; należy bezwzględnie wyłączyć reklamy zewnętrzne na stronach prywatnych, logowaniu, koszyku, płatnościach i w panelach, a hosty dopuszczać jawną białą listą (testowaną w `Report-Only` przed `CSP_ENFORCE=true`).
- **Decyzje do podjęcia przez właściciela**:
  1. **Model „Promowane” na start**: tylko ręczne wyróżnienia w `/admin` w okresie pilota, czy od razu płatny cennik dla sklepów?
  2. **Dowóz lokalny a próg darmowej dostawy**: `Location` ma już wdrożony dowóz z `delivery_free_from_grosze` (mimo starszej notatki o rezygnacji w `00-decyzje.md` L192), potwierdzić, czy próg w modalu koszyka opieramy na `shop_locations.delivery_free_from_grosze` (tylko dla placówek z `delivery_enabled=true`).
  3. **Indeksowanie stron z filtrami**: czy `/promocje?miasto=X` mają mieć `noindex` (zalecane na start, bez kanibalizacji), czy budować osobne kanoniczne landingi miast?
  4. **Sieć reklamowa**: konkretny dostawca zewnętrzny (np. Google AdSense) do wpisania ścisłej listy domen CSP w `campaigns.ads.csp_hosts` i w Polityce prywatności.
  5. **Strony prawne „w przygotowaniu”**: wyłączyć je z `sitemap.xml` / dać `noindex` do czasu publikacji gotowych tekstów?

### 7.7. Klasyczny sklep (plan scalony, 06.12.2026)

Pakiety 4-6 z sekcji 5 zastępuje poniższy podział. Wzorem funkcji był sklep drugiego serwisu właściciela (bez wspólnego kodu i bazy).

### 7.1. Stan obecny w kodzie i luki wobec wzorca
- **Już w `master`:** zgody na ciasteczka i dynamiczne CSP ([ConsentState.php](../../app/Domain/Privacy/Contracts/ConsentState.php), [SecurityHeaders.php](../../app/Http/Middleware/SecurityHeaders.php), `<x-cookie-banner />`, `SettingKey::CookieConsent`, `AdSlotsPolicy`); kontrakty ofert i cen ([PublicOffers.php](../../app/Domain/Shops/Contracts/PublicOffers.php), [PublicShops.php](../../app/Domain/Shops/Contracts/PublicShops.php), [ShopRatings.php](../../app/Domain/Shops/Contracts/ShopRatings.php), `EffectivePrice`, `PriceHistory` z Omnibus 30 dni, `InStockEligibility`, `OfferAvailability` z zasięgiem dowozu); koszyk grupowany po sklepie z progiem darmowego dowozu ([CartController.php](../../app/Http/Controllers/CartController.php), `Location::delivery_free_from_grosze`); 5 obszarów bazy wiedzy ([Area.php](../../app/Domain/KnowledgeBase/Models/Area.php), [Catalog.php](../../app/Domain/KnowledgeBase/Contracts/Catalog.php), [StructuredSpecs.php](../../app/Domain/KnowledgeBase/Contracts/StructuredSpecs.php)); strony `/katalog/{area}/{id}`, `/szukaj`, `/promocje`, `/promocje/{campaign}`, `/sklepy/{id}/opinie`; edycja SEO i 301 ([PublicSeo.php](../../app/Domain/Seo/Contracts/PublicSeo.php), [SeoController.php](../../app/Http/Controllers/SeoController.php)).
- **W toku (SPR2-SPR3, poza `master` w tej kopii):** sloty reklamowe `Campaigns` oraz `listing-shell` z filtrami bocznymi w `/szukaj` i `/promocje`.
- **Kluczowe luki:** brak publicznej listy ofert z drzewem kategorii (`/sklep*`), brak dedykowanej karty pojedynczej oferty (`/oferta/{id}-{slug}` z 301 i 410), brak publicznej wizytówki sklepu z katalogiem (`/sklepy/{slug}`), brak modelu „Promowane” i sekcji rekomendacji (`Podobne`, `Przyda się`, `Nowe`, `Więcej ze sklepu`), brak modala po „Dodaj do koszyka” i cross-sell w koszyku, strona główna `/` bez ofert i personalizacji, niepełne SEO (JSON-LD `Product`/`Offer`, `SearchAction`, PNG logo, `canonical` przy paginacji/filtrach, sitemap ofert, kategorii i sklepów).

### 7.2. Struktura kategorii, adresy URL i lista ofert
- **Źródło taksonomii:** 5 obszarów `Area` jako poziom 1, podkategorie (poziom 2, płaskie, bez mega-menu w nagłówku) mapowane na istniejące kolumny `catalog_entries.fields` z [Area.php](../../app/Domain/KnowledgeBase/Models/Area.php) i [Vocabulary.php](../../app/Domain/Advisor/Engine/Vocabulary.php):
  1. `/sklep/ryby` (`fauna`; podkategorie po `Typ`: `/sklep/ryby/ryby-akwariowe`, `/sklep/ryby/krewetki-i-skorupiaki`, `/sklep/ryby/slimaki`),
  2. `/sklep/rosliny` (`flora`; po `Strefa`: `przod`, `srodek`, `tlo`, `na-dekoracje`, `plywajace`),
  3. `/sklep/sprzet` (`equipment`; po `kategoria_glowna`: `filtracja`, `oswietlenie-led`, `ogrzewanie`, `dozowanie-co2`),
  4. `/sklep/pielegnacja` (`care`; po `kategoria_zadania` lub `obszar`: `start-i-przygotowanie`, `pielegnacja-na-co-dzien`, `zapobieganie-i-kontrola` albo użytkowe `pokarmy`, `nawozy`, `uzdatniacze`, `testy`),
  5. `/sklep/dekoracje` (`decorations`; po `rodzaj` = `Area::DECORATION_KINDS`: `skaly`, `korzenie`, `podloza`, `ozdoby`).
- **Oferty bez rekordu KB:** w [SaveOffer.php](../../app/Domain/Shops/Actions/SaveOffer.php) każda oferta wymaga `(area, legacy_id)` z `Catalog::labels`; prywatne pozycje (`area = null`) istnieją tylko w [StockItem.php](../../app/Domain/Shops/Models/StockItem.php) do sprzedaży z lady. Nie tworzymy ofert bez rekordu KB, więc 100% ofert wpada automatycznie do kategorii bez ręcznego przypisywania.
- **Lista ofert (`/sklep`, `/sklep/{slug}`, `/sklep/{parent}/{slug}`):** oparta na `listing-shell` (SPR3). Dodatki: drzewo 5 działów i aktywnych podkategorii w lewej kolumnie sticky (bez mega-menu), okruszki, H1, krótki wstęp `intro`, chipy podkategorii z liczbą ofert, dłuższy opis `description` pod paginacją, na 1. stronie bez filtrów pasek do 3 „Promowanych w kategorii”, slot `shop_inline` po 8. ofercie i boczny `shop_sidebar`, filtry (fraza, miasto/dowóz, cena od/do, „Na stanie”, dowóz, promocje, producent/marka), sortowanie po cenie efektywnej/nowości/„Na stanie”.

### 7.3. Karta oferty, rekomendacje, sklep, główna i koszyk
- **Karta oferty vs karta produktu:** `/katalog/{area}/{id}` zostaje jako kanoniczna karta wiedzy i porównywarka wszystkich sklepów (`AggregateOffer`, „Dodaj do akwarium”, „Czy razem?”, „Daj znać”). Nowa trasa `/oferta/{id}-{slug}` to klasyczna karta konkretnej oferty sklepu: 301 przy złym slugu, **410 Gone** dla wygasłej/wycofanej/wstrzymanej oferty (z linkiem do `/katalog/{area}/{id}` i podobnymi), 404 dla nieistniejącego ID. Sekcje: galeria z `CatalogEntry::$photos` (atrybucja i zgłoszenie DSA), wariant, etykieta „Na stanie” / „Do potwierdzenia”, cena + Omnibus (`<x-offer-price />`), ilość i „Dodaj do koszyka”, odbiór osobisty i dowóz z „Darmowy od X zł”, karta sprzedawcy z oceną i linkiem do `/sklepy/{slug}`, skrót parametrów + link do bazy wiedzy.
- **Karuzele na `/oferta/{id}-{slug}` (twarda zasada i `Evidence`, spięte z pakietem 4 z dok. 29):**
  1. **Podobne** (`Advisor\Engine\SimilarRecords`): ten sam obszar i klasa, zgodne pasma `Temperatura`/`pH`/`WielkośćAkwarium`/`CO2`, odrzucanie sprzeczności tabela-opis (`DescriptionRange`; sprzeczne są tylko zakresy rozłączne, nakładające się uznajemy za zgodne), etykieta z dowodem `Evidence`, brak danych = pominięcie.
  2. **Przyda się** (`Advisor\Engine\ComplementaryRecords`): wyłącznie z danych KB (bez zgadywania): `Fauna` -> pokarmy z `Care` po `obszar` (jak [Verifier.php](../../app/Domain/Advisor/Engine/Verifier.php) `supporting()`) oraz grzałki/filtry z `Equipment` zgodne z `WielkośćAkwarium`; `Flora` -> nawozy z `Care` (`obszar`), przy `CO2` `Wskazany`/`Niezbędny` sprzęt `Dozowanie CO2` i podłoża `Decorations`; pozostałe obszary bez wymyślonych reguł (sekcja ukryta przy braku dowodu).
  3. **Slot `offer_bottom`**, następnie **Promowane oferty** (etykieta i zasady plasowania) i **Więcej z tego sklepu** (`PublicOffers` tej samej placówki/sklepu).
- **Strona sklepu (`/sklepy/{slug}`):** kolizji z kategoriami unikamy rozdzielając prefiksy (`/sklep/{kategoria}` vs `/sklepy/{slug}`, gdzie działa już `/sklepy/{id}/opinie`). Pokazuje dane Omnibus, placówki, oceny i opinie (301 z `/sklepy/{id}/opinie` na `/sklepy/{slug}/opinie`) oraz katalog ofert `listing-shell` zawężony do `shop_id`.
- **Strona główna (`/`):** łączy Doradcę z witryną sklepu: hero z CTA Doradca/Kreator + „Przeglądaj sklep”, kafle 5 działów z liczbą ofert (`/sklep/{slug}`), karuzela „Promowane oferty” (8, personalizowana po zgodzie przez `aikwarium_recent`, koszyk i `aikwarium_city`, bez zgody fallback `user->city`/ogólne), slot `home_mid`, „Nowe oferty” (8, siatka 4 kolumny), blok zaufania (weryfikacja NIP, opinie po odbiorze, „Na stanie”, dane z KB); w [header.blade.php](../../resources/views/components/header.blade.php) linki „Sklep” i „Promocje”.
- **Koszyk (SPR5):** `/koszyk` ma już grupowanie po sklepie i wyliczanie `deliveryFreeFromGrosze`. Do dodania: JSON w `CartController::add` (z fallbackiem redirect bez JS), globalny natywny `<dialog>` `<x-cart-added-modal />` z paskiem progu darmowego dowozu i do 6 propozycjami z tej samej placówki w przedziale `[1 gr, round(missing * multiplier)]` (`SettingKey::CartUpsell`, domyślnie `1.2`) + do 4 propozycji pod grupą sklepu w `/koszyk`.

### 7.4. SEO całego sklepu
- **JSON-LD (`Seo\StructuredData`):** `/` = `Organization` (PNG >= 112 px zamiast `favicon.ico`) + `WebSite` z `SearchAction` (`/szukaj?q={search_term_string}`); `/oferta/{id}-{slug}` = `Product` + `Offer` (`gtin13`, `availability`, `seller`, `priceValidUntil`); `/katalog/{area}/{id}` = `Product` + `AggregateOffer`; spójny `BreadcrumbList` na wszystkich listach i kartach.
- **Canonical, noindex, HTTP i sitemap:** tytuły z ` | Aikwarium` (limit 65 zn. w adminie); `canonical` bez filtrów, ale self-canonical dla `?page=N`; `noindex,follow` bez sprzecznego `canonical` dla filtrów, fraz `/szukaj?q=...` i stron prawnych w przygotowaniu; 301 dla złych slugów i starych URL; 410 dla zakończonych ofert; `/sitemap.xml` jako indeks podmap (`/sitemap-{pages,categories,catalog,offers,shops,promotions}.xml`) z jawnym `decorations`, kategoriami, ofertami i sklepami w `SeoSitemapSections`.

### 7.5. Model danych i ustawienia `SettingKey`
- **`shop_categories` (`Shops`):** `id`, `parent_id` (FK self, nullable), `slug` (`UQ`), `name`, `area`, `filter_column`, `filter_value`, `intro`, `description`, `seo_title`, `seo_description`, `sort_order`, `active`, `updated_by`; edytowalne w Filament `ShopCategoryResource` z audytem.
- **`shop_featured_offers` (`Shops`):** `id`, `offer_id`, `shop_id`, `placement` (`home`/`category`/`product`/`all`), `source` (`admin`/`paid`), `starts_at`, `ends_at`, `priority`, `state`, `created_by`, `reason`; indeksy pod odczyt i limity per sklep.
- **`shop_offer_views` (`Shops`, opcjonalnie):** `offer_id`, `view_date`, `views` (`PK(offer_id, view_date)`) bez PII, zapis 1x na sesję z filtrem botów.
- **Nowe/rozszerzone `SettingKey`:** `ShopFeatured` (`shops.featured`: limity dla `/`, kategorii, produktu, `max_days`, `max_per_shop`, `paid_enabled`, `daily_price_grosze`), `CartUpsell` (`shops.cart.upsell`: `enabled`, `free_delivery_multiplier: 1.2`, `modal_items: 6`, `cart_items: 4`), `ListingConfig` (`advisor.search.listing`: `per_page: 24`, `shop_per_page: 12`, `similar_limit: 4`, `complementary_limit: 4`, `recent_views_limit: 10`), rozszerzenie `SeoSitemapSections` (`decorations`, `categories`, `offers`, `shops`). Nowe kody slotów w `ad_slots`: `shop_sidebar`, `shop_inline`, `offer_bottom`.

### 7.6. Granice modułów i kontrakty
| Moduł | Własność | Kontrakty / Akcje (DTO, zero zapytań do cudzych tabel) |
|---|---|---|
| `Shops` | `shop_categories`, `shop_featured_offers`, `shop_offer_views`, koszyk, oferty | `Contracts\ShopCatalog` (listing, kategorie, nowe oferty, karta oferty), `Contracts\FeaturedOffers`, `Contracts\PublicShops::findActiveBySlug`, `Contracts\PublicOffers::forShopLocationInPriceRange`, `Actions\SaveShopCategory`, `Actions\SaveFeaturedOffer`, `Actions\SuggestCartAdditions` |
| `KnowledgeBase` | `catalog_entries`, `catalog_record_specs` | Rozszerzenie `Contracts\Catalog`: lekkie mapowanie `(area, legacy_id) => filter_values` dla aktywnej partii (cache per batch) |
| `Advisor` | Czyste silniki w `Engine` (bez Illuminate) | `Engine\SimilarRecords`, `Engine\ComplementaryRecords`, `Contracts\ProductRecommendations` (z `Evidence`) |
| `Privacy` | Ciasteczka personalizacji po zgodzie | `Actions\RecordPersonalization` (zapis `aikwarium_recent` i `aikwarium_city` tylko przy `ConsentState::allowsPersonalization()`) |
| `Seo` | JSON-LD, sitemap index, metadane | `Seo\StructuredData`, rozszerzenie `SeoController` i `SeoSitemapSections` |
| `Campaigns` | Sloty reklamowe (z SPR2) | Rejestracja dodatkowych kodów slotów (`shop_sidebar`, `shop_inline`, `offer_bottom`) |

### 7.7. Scalony podział pakietów (SPR4-SPR10, z równoległością)
Kolejność po scaleniu SPR2 i SPR3. Pakiety w jednej fali mają rozłączne pliki i mogą iść równolegle w osobnych kopiach roboczych (osobne daty migracji).
1. **Fala A - SPR4: Kategorie sklepu, panel admina i listing `/sklep*`**
   - Pliki: migracja `shop_categories`, `app/Domain/Shops/{Models/ShopCategory,Actions/SaveShopCategory,Contracts/ShopCatalog,Data/*}.php`, `app/Domain/KnowledgeBase/Contracts/Catalog.php` (mapa pól kategorii), `app/Filament/Resources/ShopCategoryResource*`, `app/Http/Controllers/ShopCatalogController.php`, `routes/features/shop-catalog.php`, `resources/views/shop/{index,_category-tree,_offer-card}.blade.php`.
   - Testy: `/sklep`, `/sklep/{slug}`, `/sklep/{parent}/{slug}`, filtry `listing-shell`, liczniki, paginacja, admin CRUD/Policy/audyt, Arch.
2. **Fala A - SPR5: Okno po „Dodaj do koszyka” i cross-sell w koszyku (pakiet 5 z dok. 29)**
   - Pliki: `app/Domain/Shops/{Actions/SuggestCartAdditions,Contracts/PublicOffers}.php`, `app/Domain/Settings/SettingKey.php` (`CartUpsell`), `app/Http/Controllers/CartController.php`, `resources/views/components/cart-added-modal.blade.php`, `resources/views/cart/show.blade.php`, `resources/views/layouts/public.blade.php`, `resources/js/{cart-modal.js,app.js}`.
   - Testy: JSON + fallback redirect, pasek darmowego dowozu, zakres `[1 gr, round(missing * multiplier)]`, wykluczenie pozycji z koszyka i własnego sklepu, dodanie 1-klikiem, blok w `/koszyk`.
3. **Fala B - SPR6: „Promowane”, `SimilarRecords` + `ComplementaryRecords` i sekcje na `/katalog/{area}/{id}` (pakiet 4 z dok. 29)**
   - Pliki: migracja `shop_featured_offers`, `app/Domain/Shops/{Models/FeaturedOffer,Actions/SaveFeaturedOffer,Contracts/FeaturedOffers}.php`, `app/Filament/Resources/FeaturedOfferResource*`, `app/Domain/Advisor/{Engine/SimilarRecords,Engine/ComplementaryRecords,Contracts/ProductRecommendations}.php`, `app/Domain/Settings/SettingKey.php` (`ShopFeatured`, `ListingConfig`), `app/Http/Controllers/CatalogController.php`, `resources/views/public/catalog-product.blade.php`.
   - Testy: Unit `SimilarRecords` i `ComplementaryRecords` (5 obszarów, `Evidence`, brak danych, sprzeczność opisu), Feature promowanych + Omnibus + niezmienność Doradcy, Arch.
4. **Fala B - SPR7: Publiczna strona sklepu `/sklepy/{slug}` i opinie po slugu**
   - Pliki: `app/Domain/Shops/Contracts/PublicShops.php`, `app/Http/Controllers/{PublicShopController,ShopReviewController}.php`, `routes/features/{public-shop,reviews}.php`, `resources/views/shops/{show,reviews}.blade.php`, `resources/views/components/shop-rating.blade.php`.
   - Testy: `/sklepy/{slug}` z katalogiem sklepu i filtrami, 404/410 dla nieaktywnego, `/sklepy/{slug}/opinie` i 301 z `/sklepy/{id}/opinie`.
5. **Fala C - SPR8: Karta oferty `/oferta/{id}-{slug}`, 301/410, 4 karuzele i wyświetlenia**
   - Pliki: migracja `shop_offer_views`, `app/Http/Controllers/{OfferController,ShopCatalogController}.php`, `routes/features/offer.php`, `resources/views/shop/{offer,index,_offer-card}.blade.php`, `resources/views/components/offer-carousel.blade.php`, `resources/views/advisor/_offers.blade.php`.
   - Testy: 200/301/410/404, 4 karuzele z `Evidence`, slot `offer_bottom`, promowane w kategorii (str. 1 bez filtrów), licznik 1x/sesję bez botów.
6. **Fala C - SPR9: Strona główna jako witryna sklepu, personalizacja po zgodzie i nawigacja (pakiet 6 cz. 1)**
   - Pliki: `app/Domain/Privacy/Actions/RecordPersonalization.php`, `app/Http/Middleware/TrackRecentView.php`, `app/Http/Controllers/HomeController.php`, `resources/views/public/home.blade.php`, `resources/views/components/header.blade.php`.
   - Testy: zero ciasteczek personalizacji bez zgody, fallback do `user->city`/ogólnych, personalizacja po zgodzie, kafle 5 działów, promowane, nowe oferty, slot `home_mid`, blok zaufania, nagłówek.
7. **Fala D - SPR10: SEO całego sklepu (JSON-LD, canonical/noindex, sitemap index; pakiet 6 cz. 2)**
   - Pliki: `app/Domain/Seo/StructuredData.php`, `app/Http/Controllers/SeoController.php`, `routes/features/seo-sitemaps.php`, `app/Domain/Settings/SettingKey.php` (`SeoSitemapSections`), `resources/views/layouts/public.blade.php`, `resources/views/public/{home,catalog-product,search,page}.blade.php`, `resources/views/shop/{index,offer}.blade.php`, `resources/views/shops/show.blade.php`, `resources/views/promotions/*.blade.php`.
   - Testy: JSON-LD (`Organization` PNG, `SearchAction`, `Product`/`Offer`/`AggregateOffer`, `BreadcrumbList`), `canonical`/`?page=N`/`noindex,follow`, sitemap index i podmapy.

### 7.8. Ryzyka i decyzje dla właściciela
- **Ryzyka:** kanibalizacja SEO między `/katalog/{area}/{id}` a `/oferta/{id}-{slug}` (mitygacja: różna intencja, `AggregateOffer` na katalogu vs pojedynczy `Offer` ze sprzedawcą na ofercie, wyraźny link między nimi); błędy merytoryczne w karuzeli „Przyda się” (mitygacja: twarda zasada i `Evidence`, brak dopasowania = pominięcie); rozrost `sitemap.xml` przy wielu ofertach (mitygacja: indeks podmap w cache); DSA/Omnibus przy „Promowanych” (jawna etykieta i strona zasad plasowania).
- **Decyzje dla właściciela:**
  1. **Podkategorie pielęgnacji (`/sklep/pielegnacja/*`):** grupować po `kategoria_zadania` (3 grupy z Doradcy) czy po `obszar` (bardziej sklepowe: Pokarmy, Nawozy, Uzdatniacze, Testy)?
  2. **Kanibalizacja / indeksowanie ofert:** czy indeksować każdą `/oferta/{id}-{slug}` w `sitemap-offers.xml` (rekomendowane pod long-tail i Google Shopping), czy tylko `/katalog/{area}/{id}`?
  3. **Karta oferty dla gościa:** przycisk „Dodaj do koszyka” przekierowuje do logowania/rejestracji z powrotem `wroc` (jak dziś) czy planujemy w przyszłości koszyk gościa?
  4. **Płatne „Promowane” i licznik wyświetleń:** w pilocie tylko admin (`paid_enabled=false`) i czy zbierać anonimowe `shop_offer_views` już w SPR8 pod statystyki sklepów?
  5. **Strona zasad plasowania:** dodać krótką podstronę `/zasady-plasowania` (wymóg DSA/Omnibus dla „Promowanych” i kolejności ofert) jako nową pozycję w [PageController.php](../../app/Http/Controllers/PageController.php)?

### 8.8. Usługi i ogłoszenia (06.12.2026)

Decyzje na start przyjęte zgodnie z rekomendacją (rejestr decyzji, punkt „Usługi w marketplace”).

### 8.1. Kto może ogłaszać usługi, profile, rejestracja, dostęp i panel
- **Profile na istniejącym `Shop` (`profile_type` enum `ShopProfile`: `shop`, `service_provider`, `both`, domyślnie `shop`):** jeden NIP to nadal jeden podmiot i jeden tenant w `/panel-sklepu` ([Shop.php](../../app/Domain/Shops/Models/Shop.php), [ShopPanelProvider.php](../../app/Providers/Filament/ShopPanelProvider.php)), z tymi samymi rolami `shop_members` (`owner`, `staff`). Istniejący sklep może przełączyć się na `both` bez ponownej weryfikacji NIP.
- **Rejestracja i weryfikacja:** `/rejestracja/sklep` rozszerzamy o wybór profilu (sklep, usługodawca, oba), zapisywany w `shop_applications.profile_type` ([RegisterController.php](../../app/Http/Controllers/Auth/RegisterController.php), [RegisterAccount.php](../../app/Domain/IdentityAccess/Actions/RegisterAccount.php)) i przekazywany w [ApproveShopApplication.php](../../app/Domain/IdentityAccess/Actions/ApproveShopApplication.php) -> [OpenShop.php](../../app/Domain/Shops/Actions/OpenShop.php). NIP, dane firmy, telefon i regulamin partnerów pozostają obowiązkowe; oświadczenie IGO/gatunki zakazane wymagane dla `shop` i `both`, pomijane dla `service_provider`.
- **Aktywacja ([EvaluateShop.php](../../app/Domain/Shops/Actions/EvaluateShop.php)):** czysty `service_provider` nie może podlegać progowi 50 ofert produktowych. Po akceptacji admina i dodaniu co najmniej jednej bazy/lokalizacji (lub aktywacji od razu po weryfikacji) przechodzi w `ShopState::Active`; próg 50 ofert dotyczy wyłącznie części produktowej (`shop`, `both` dla ofert towarowych).
- **Dostęp i panel:** `Feature::ShopPanel` w [ResolveAccess.php](../../app/Domain/IdentityAccess/Actions/ResolveAccess.php) bez zmian (`isShopMember()`). W [Access.php](../../app/Domain/Shops/Access.php) dodajemy `supportsProducts(Shop)` i `supportsServices(Shop)`; `ShopBackofficeRead`/`ShopBackofficeWrite` odmawiają dostępu czystemu `service_provider`. W Filament `ShopPanelProvider` zasoby produktowe (`OfferResource`, `OrderResource`, grupa `Magazyn`) sprawdzają `supportsProducts`, a nowe `ServiceOfferResource` i `ServiceRequestResource` są widoczne dla `supportsServices` (u `shop` z linkiem do włączenia usług w profilu).
- **Osoby prywatne (ryzyka prawne, do potwierdzenia przez prawnika):** DSA (art. 30-31: rozróżnienie przedsiębiorcy i osoby prywatnej, ostrzeżenie o braku praw konsumenta w C2C), UPK, limity działalności nierejestrowanej, brak OC przy szkodach (np. zalanie), potencjalne raportowanie DAC7 przy pośrednictwie płatniczym. **Rekomendacja na start:** dopuszczać wyłącznie podmioty z NIP (spójne z `SellerProfileData::$isBusiness = true` w [PublicShops.php](../../app/Domain/Shops/Contracts/PublicShops.php)); C2C odłożyć na osobny etap po weryfikacji prawnej i wdrożeniu procedury KYC osób fizycznych.

### 8.2. Model danych usług
- **`service_categories`:** 2-poziomowe drzewo edytowane w `/admin` (`id`, `parent_id NULL FK`, `slug UQ`, `name`, `intro NULL`, `description NULL`, `seo_title NULL`, `seo_description NULL`, `sort_order`, `active`, `updated_by NULL`). **Propozycja startowa (6 działów):** `zakladanie-akwarium` (Zakładanie i aranżacja), `serwis-i-czyszczenie` (Serwis i czyszczenie), `szkolenia-i-konsultacje` (Szkolenia i konsultacje), `opieka-wakacyjna` (Opieka wakacyjna), `przeprowadzka-akwarium` (Przeprowadzka i relokacja), `sprzet-i-pomiary` (Montaż sprzętu i testy wody).
- **`service_offers` (bez wymogu rekordu bazy wiedzy):** `id`, `shop_id FK`, `location_id FK` (baza/placówka z `shop_locations`, współrzędne jak w [Location.php](../../app/Domain/Shops/Models/Location.php); dodać na `shop_locations` opcjonalną flagę `hide_street_address` dla firm mobilnych), `category_id FK`, `title`, `slug`, `description TEXT`, `price_from_grosze INT UNSIGNED`, `price_to_grosze INT UNSIGNED NULL` (`CHECK price_to IS NULL OR price_to >= price_from`), `price_unit` (`service`, `hour`, `liter`), `service_mode` (`stationary`, `onsite`, `both`), `service_radius_km SMALLINT UNSIGNED NULL`, `travel_fee_grosze INT UNSIGNED NULL` (`0` = w cenie, `NULL` = wycena indywidualna), `lead_time_label VARCHAR(80) NULL`, `state` (`draft`, `pending_moderation`, `published`, `rejected`, `withdrawn`), `moderation_reason NULL`, `published_at NULL`, `version`. Moderacja sterowana ustawieniem (domyślnie wyłączona, jak w [PublishOffer.php](../../app/Domain/Shops/Actions/PublishOffer.php)).
- **`service_offer_photos`:** `id`, `service_offer_id FK CASCADE`, `path`, `alt_text NULL`, `sort_order`, `verification_state` (`pending`/`approved`/`rejected`, spójnie z `SettingKey::ShopPhotosRequireApproval`), `verified_by NULL`, `verified_at NULL`.

### 8.3. Zgłoszenie usługi, wiadomości, powiadomienia i retencja
- **Tabele:** `service_requests` (`id`, `public_id UQ` `srv_...`, `service_offer_id FK`, `shop_id FK`, `user_id NULL FK`, `state`: `new`, `accepted`, `rejected`, `completed`, `cancelled`, migawki tytułu/ceny/jednostki, `city`, `preferred_date NULL`, `preferred_time_note NULL`, `tank_volume_l NULL`, `description TEXT NULL`, `rejection_reason NULL`, `version`, `decided_at NULL`, `finished_at NULL`, `pseudonymize_at NULL`, `pseudonymized_at NULL`), `service_request_contacts` (`request_id PK`, `name`, `email`, `phone`, `address NULL`), `service_request_events` (historia stanów), `service_request_messages` + `service_request_message_notices` (identyczny wzorzec jak [OrderMessage.php](../../app/Domain/Shops/Models/OrderMessage.php) i [SendOrderMessage.php](../../app/Domain/Shops/Actions/SendOrderMessage.php): limit długości, throttling powiadomień, okno po zakończeniu, brak klikalnych linków).
- **Anty-spam (goście i zalogowani):** wzorzec z [RegisterController.php](../../app/Http/Controllers/Auth/RegisterController.php): CSRF, ukryty honeypot (`fax`), podpisany `form_token` z czasem wypełnienia, `RateLimiter` po HMAC(IP) i limity dzienne dla konta/e-maila, blokada zgłoszenia własnej usługi. Gość dostaje potwierdzenie e-mail i kontakt zwrotny od firmy; wątek wiadomości w panelu klienta (`/moje-konto/uslugi/{id}`) tylko dla zalogowanych (bez anonimowego czatu).
- **Powiadomienia:** nowy `Topic::ServiceRequests` w [Topic.php](../../app/Domain/Notifications/Topic.php) i kolejkowane `ServiceRequestNotice` (`ShouldQueueAfterCommit` + `WebPushNotification`, jak [OrderMessageNotice.php](../../app/Domain/Shops/Notifications/OrderMessageNotice.php)): do `shop_members` (e-mail + push, bez danych klienta w temacie/treści, link do `/panel-sklepu`), do klienta/gościa przy `accepted`/`rejected`/`completed`.
- **RODO i retencja:** codzienne zadanie `PseudonymizeServiceRequests` w [routes/console.php](../../routes/console.php) (90 dni od stanu końcowego) i rozszerzenie [AccountData.php](../../app/Domain/Shops/Contracts/AccountData.php) (`exportFor`/`eraseFor`): usuwa `service_request_contacts`, czyści `description`, `rejection_reason` i `service_request_messages`, odłącza `user_id`, ukrywa kontakt przy odczycie po `pseudonymize_at` (jak [PseudonymizeOrders.php](../../app/Domain/Shops/Actions/PseudonymizeOrders.php)).

### 8.4. Prezentacja, filtr okolicy, SEO i opinie
- **Katalog i karta:** dział „Usługi” pod `/sklep/uslugi` i `/sklep/uslugi/{kategoria}` (wspólny `listing-shell`, drzewo podkategorii, filtry: miasto, tryb stacjonarny/dojazd, cena od/do, sortowanie) oraz strona oferty `/usluga/{id}-{slug}` (301 dla złego slugu, 410 dla wycofanej/nieaktywnej, 404 dla nieistniejącej) z galerią, ceną „od”, zasięgiem, kartą firmy i osadzonym formularzem „Zamów usługę” (działa bez JS).
- **Filtr „w mojej okolicy”:** miasto z URL -> `user->city` -> `aikwarium_city` (po zgodzie). Dopasowanie używa istniejącego [OfferAvailability.php](../../app/Domain/Shops/OfferAvailability.php), `shop_delivery_localities` i [GeoDistance.php](../../app/Domain/Shops/GeoDistance.php): usługa pasuje, gdy tryb stacjonarny ma zgodny `cityKey(location.city)` albo tryb dojazdowy ma `distance(location, locality) <= service_radius_km`.
- **Kafelek:** jeden komponent dla produktów i usług (klik prowadzi na `/usluga/{id}-{slug}`, wyjątek link do `/sklepy/{slug}`), bez stanu magazynowego, cena „od X zł” + jednostka, etykieta zasięgu, przycisk „Zamów usługę”.
- **SEO:** JSON-LD `Service` (`serviceType`, `provider`: `LocalBusiness`, `areaServed`: `GeoCircle`/`City`, `offers`: `Offer` z `priceSpecification` zawierającym `minPrice`, opcjonalnie `maxPrice` i `priceCurrency: PLN`), `BreadcrumbList`, `noindex,follow` dla filtrów, podmapa `/sitemap-services.xml` w `SeoSitemapSections`.
- **Opinie:** `shop_reviews` dostaje `service_request_id NULL UQ FK` ([Review.php](../../app/Domain/Shops/Models/Review.php), [SubmitReview.php](../../app/Domain/Shops/Actions/SubmitReview.php), [ReviewPolicy.php](../../app/Domain/Shops/Policies/ReviewPolicy.php)). Zalogowany klient ocenia zrealizowaną usługę (`completed`) w oknie 30 dni (goście nie wystawiają opinii, aby spełnić wymóg weryfikacji opinii Omnibus). Opinie wliczają się do średniej w [ShopRatings.php](../../app/Domain/Shops/Contracts/ShopRatings.php) z opisem „opinie wyłącznie po odebranym zamówieniu lub zrealizowanej usłudze”.

### 8.5. Uogólnienie ofert bez spekulatywnego kodu
- **Baza osobno, prezentacja wspólnie:** nie łączymy `shop_offers` i `service_offers` w jedną tabelę (różne inwarianty: katalog KB, magazyn, rezerwacje, `PriceHistory` vs kategorie, promień, formularz).
- **Minimum uogólnienia:** enum `ListingKind` (`product`, `service`) + lekki DTO kafelka `CatalogCard` (`kind`, `title`, `url`, `imageUrl`, `shopName`, `shopSlug`, `shopRating`, `pricePrefix`, `priceGrosze`, `priceUnitLabel`, `fulfilmentLabel`, `available`, `ctaKind`: `add_to_cart`|`request_service`, `ctaTarget`) i jeden komponent Blade `<x-offer-card :card="$card" />`. Przyszłe ogłoszenia (np. hodowcy ryb) dodadzą własny przypadek `ListingKind` i adapter DTO bez przebudowy listingu, kafelka ani strony `/sklepy/{slug}`.

### 8.6. Granice modułów, kontrakty i `SettingKey`
- **Granice:** rozszerzenie `app/Domain/Shops` o podprzestrzeń `App\Domain\Shops\Services\*` (nie nowy moduł `Services`), identycznie jak magazyn w `21-system-dla-sklepow.md` §4. Powód: twardy zakaz zapytań do tabel innego modułu przy wspólnym `Shop`, `Location`, `shop_members`, `DeliveryLocality`, `shop_reviews`, `AccountData` i tenancie Filament.
- **Kontrakty:** nowy `Shops\Contracts\PublicServices` (`search`, `findActive`, `categoriesWithCounts`, `forShop`, `activeCities`), rozszerzenie `Shops\Contracts\AccountData` i `ShopRatings` (bez zmiany publicznej sygnatury).
- **Nowe klucze w [SettingKey.php](../../app/Domain/Settings/SettingKey.php):**
  - `ServiceOffers` (`shops.services.offers`): `moderation_enabled` (`false`), `max_per_shop` (`50`), `max_radius_km` (`150`), `min_price_grosze` (`100`), `max_price_grosze` (`10000000`), `max_photos` (`6`), `photo_max_mb` (`5`).
  - `ServiceRequests` (`shops.services.requests`): `guest_enabled` (`true`), `rate_per_ip` (`5/3600s`), `daily_per_user` (`10`), `form_timer` (`3-3600s`), `pseudonymize_days` (`90`), `messages_after_finish_days` (`14`).
  - `SeoSitemapSections`: dopisanie klucza `services` (w ostatnim pakiecie).

### 8.7. Podział na 4 pakiety kodu (minimalizacja konfliktów)
Pakiety USL1-USL3 nie modyfikują `routes/web.php` (osobne `routes/features/*.php`), koszyka (`CartController`, `ChangeCart`), banerów (`Campaigns`) ani katalogu produktów (`/sklep`).
1. **USL1: Profile firm, kategorie i oferty usług (fundament + panele).** Migracje (`shops.profile_type`, `shop_applications.profile_type`, `shop_locations.hide_street_address`, `service_categories`, `service_offers`, `service_offer_photos`), `App\Domain\Shops\Services\{Models,Actions}`, `SettingKey::ServiceOffers`, aktualizacje rejestracji, `ApproveShopApplication`, `OpenShop`, `EvaluateShop`, `Access`, `ResolveAccess`, zasoby Filament admin (`ServiceCategoryResource`, moderacja) i shop (`ServiceOfferResource` + widoczność zasobów wg profilu). Testy: 3 profile, brak progu 50 ofert i blokada magazynu dla `service_provider`, CRUD/limity/moderacja, Arch.
2. **USL2: Zgłoszenia usług, wiadomości, powiadomienia i RODO.** Migracje (`service_requests`, `service_request_contacts`, `service_request_events`, `service_request_messages`, `service_request_message_notices`), akcje `Submit/Decide/Complete/CancelServiceRequest`, `SendServiceRequestMessage`, `PseudonymizeServiceRequests`, `ServiceRequestPolicy`, `Topic::ServiceRequests`, `ServiceRequestNotice`, `SettingKey::ServiceRequests`, `routes/console.php`, `AccountData`, Filament shop `ServiceRequestResource` + Livewire wątku, strefa klienta `routes/features/service-requests.php`. Testy: gość i zalogowany, anty-spam, automat stanów, e-mail/push z throttlingiem, eksport/usunięcie konta, pseudonimizacja 90 dni.
3. **USL3: Publiczny katalog `/sklep/uslugi*`, `/usluga/{id}-{slug}` i wspólny kafelek.** `ListingKind`, `CatalogCard`, `<x-offer-card />`, `PublicServices`, `ServiceCatalogController`, `routes/features/services-public.php`, widoki `resources/views/services/{index,show,_request-form}.blade.php` na bazie `listing-shell`. Testy: drzewo kategorii, filtr „w mojej okolicy” (stacjonarne + `GeoDistance`), 200/301/410/404, formularz bez JS.
4. **USL4: Integracja po scaleniu pakietów katalogu `/sklep` i SEO (opinie, JSON-LD, sitemap, `/sklepy/{slug}`).** Migracja `shop_reviews.service_request_id`, rozszerzenie `SubmitReview`/`ReviewPolicy`/`ShopRatings`, JSON-LD `Service` w `Seo\StructuredData`, `services` w `SeoSitemapSections` i `SeoController`, sekcja usług na `/sklepy/{slug}` i dział „Usługi” w `/sklep`. Testy: opinia po `completed` (30 dni, blokada gości), JSON-LD `Service`, `/sitemap-services.xml`, widok sklepu.

**Decyzje do potwierdzenia przez właściciela:** 1) start wyłącznie dla firm z NIP (bez osób prywatnych), 2) aktywacja `service_provider` bez progu 50 ofert, 3) brak opinii od gości (tylko zalogowani po `completed`), 4) lista 6 startowych kategorii usług.

## 9. Kafelek oferty i lista kategorii: analiza (06.12.2026)

### 9.1. Wzorce polskich sklepów

Przejrzane listy: x-kom (siatka „Polecane w kategorii” i lista z filtrami), zooplus, Allegro i Ceneo (znany układ). Wspólne cechy:

- Cały kafelek prowadzi do strony produktu. Nie ma osobnego przycisku „Zobacz produkt”.
- Kolejność od góry: zdjęcie, nazwa (najwyżej dwie linie), ocena, cena, informacja o dostawie, przycisk.
- Cena to najmocniejszy element kafelka: duża, pogrubiona, tuż nad przyciskiem. Przy promocji obok stoi cena przekreślona lub najniższa z 30 dni.
- Etykiety pokazują tylko wyjątki („Promocja”, „-15%”, „Darmowa dostawa”, „Niedostępny”) i leżą na zdjęciu w rogu. „Dostępny” jest domyślne i nie zajmuje miejsca.
- Sprzedawca to mała szara linia. Liczby sztuk na liście nie ma.
- Przycisk koszyka ma pełną szerokość, jest wypełniony kolorem marki i siedzi przy dolnej krawędzi. Dzięki temu przyciski w jednym rzędzie leżą na tej samej wysokości.
- Na telefonie są dwie kolumny kafelków albo lista z miniaturą, nie jeden kafelek na cały ekran.
- Filtry i kategorie są zwinięte do pierwszego poziomu. Rozwinięta jest tylko bieżąca gałąź, a dłuższe listy mają „Więcej (N)”.

### 9.2. Błędy obecnego kafelka

1. Dwa przyciski obrysowane o tej samej wadze. Akcja zakupu nie wyróżnia się, a „Zobacz produkt” dubluje kliknięcie kafelka.
2. Przyciski nie mają pełnej szerokości, a ich wysokość w rzędzie zależy od długości tekstu nad nimi.
3. „Dostępna ilość: 19” jest na liście, choć ustalenie mówi, że listy nie pokazują sztuk.
4. Etykiety „Fauna” i „Na stanie” nie niosą informacji. Dział wynika z kategorii, a stan jest domyślny.
5. Cena leży pod sprzedawcą, w środku kafelka, i nie jest najmocniejszym elementem.
6. Linia sklepu, miasta i dowozu łamie się w przypadkowych miejscach („Kraków · / Dowóz do 50 km”).
7. Zdjęcie siedzi w osobnej ramce wewnątrz ramki kafelka, a pod nim i nad przyciskami są zbędne odstępy i linia oddzielająca.
8. Nazwa nie ma ograniczenia linii, więc kafelki w rzędzie mają różną wysokość.
9. Na telefonie jeden kafelek zajmuje cały ekran, więc jednocześnie widać jedną ofertę.
10. Część zdjęć się nie ładuje: adres zdjęcia jest budowany z `APP_URL` (`http://localhost:8000/storage/...`), więc z innego komputera wskazuje na niego samego. Katalog wiedzy podaje już adres względny `/storage/...`, a kafelek powinien robić tak samo. Po błędzie ładowania pokazujemy neutralny zastępnik zamiast tekstu alternatywnego.
11. Wielkie litery w nazwie zwyczajowej („Miedzik Obrzeżony”) pochodzą z danych bazy wiedzy. Kafelek ich nie przerabia, bo nazwy łacińskie i odmiany hodowlane wymagają zachowania pisowni. To poprawka danych, osobno.
12. Zdjęcia z oznaczeniem © JJPhoto.dk są pokazywane publicznie. Wymaga to potwierdzenia licencji, tak samo jak dla wycinanych modeli ryb.

### 9.3. Nowy układ kafelka

- Cały kafelek jest jednym linkiem do strony produktu lub oferty (rozciągnięty link na nazwie). Nad nim, przez `z-index`, leżą tylko link sklepu i przycisk koszyka.
- Zdjęcie o stałych proporcjach 4:3, `object-fit: cover`, bez wewnętrznej ramki. Etykiety „Promocja” i „Niedostępna” leżą w lewym górnym rogu zdjęcia.
- Nazwa w dwóch liniach z wielokropkiem, wariant w jednej linii.
- Mała szara linia: sklep (link), miasto. Pod nią jedna linia dostawy z ikoną („Dowóz do 50 km”, „Odbiór osobisty”, a po wdrożeniu wysyłki „Wysyłka kurierem”).
- Cena: duża i pogrubiona. Przy promocji dochodzi mała linia Omnibus z najniższą ceną z 30 dni (bez zmian w `offer-price`).
- Przycisk „Dodaj do koszyka”: pełna szerokość, co najmniej 44 px, wypełniony kolorem akcentu `#176b68`, ikona koszyka. Przyklejony do dołu kafelka (`margin-top: auto`), żeby przyciski w rzędzie były równo.
- Gość widzi ten sam zielony przycisk „Dodaj do koszyka”, który prowadzi do logowania z powrotem na stronę. Napis „Zaloguj się, aby kupić” zniechęca, a koszyk nadal wymaga konta.
- Oferta niedostępna: wyszarzone zdjęcie, etykieta „Niedostępna”, brak przycisku, kafelek nadal klikalny.
- Najechanie: delikatny cień i podkreślenie nazwy. Fokus klawiatury: widoczny obrys całego kafelka.
- Siatka: dwie kolumny od 360 px, trzy od 1024 px i cztery od 1280 px, gdy nie ma panelu bocznego. Na telefonie mniejsze odstępy i cena o stopień mniejsza.

### 9.4. Lista kategorii w sklepie

- Panel „Kategorie” pokazuje domyślnie tylko działy z liczbą ofert. Podkategorie są zwinięte natywnym `<details>`.
- Rozwinięty jest tylko dział, w którym jest użytkownik. Bieżąca pozycja ma `aria-current="page"`.
- Rząd przycisków nad listą pokazuje podkategorie bieżącego działu. Na stronie głównej sklepu pokazuje działy, bez powtarzania całego drzewa.
