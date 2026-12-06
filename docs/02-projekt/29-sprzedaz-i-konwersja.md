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
