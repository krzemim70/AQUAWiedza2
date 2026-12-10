<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SubmitReview;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\ReviewData;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopCategory;
use App\Http\Controllers\SeoController;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Zwraca wszystkie bloki JSON-LD z HTML i weryfikuje, że każdy jest poprawnym JSON ze schema.org.
 *
 * @return list<array<string, mixed>>
 */
function seoTestExtractJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);
    expect($matches[1])->not->toBeEmpty();

    $blocks = [];
    foreach ($matches[1] as $raw) {
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        expect($decoded)->toBeArray()
            ->and($decoded['@context'] ?? null)->toBe('https://schema.org');
        $blocks[] = $decoded;
    }

    return $blocks;
}

/**
 * Spłaszcza wszystkie węzły JSON-LD (w tym wewnątrz `@graph`) i znajduje pierwszy o wskazanym `@type`.
 *
 * @param  list<array<string, mixed>>  $blocks
 * @return array<string, mixed>|null
 */
function seoTestFindNodeByType(array $blocks, string $type): ?array
{
    foreach ($blocks as $block) {
        if (($block['@type'] ?? null) === $type) {
            return $block;
        }
        if (is_array($block['@graph'] ?? null)) {
            foreach ($block['@graph'] as $node) {
                if (is_array($node) && ($node['@type'] ?? null) === $type) {
                    return $node;
                }
            }
        }
    }

    return null;
}

/**
 * Zlicza poziomy okruszków w `<nav aria-label="Ścieżka nawigacji">`.
 */
function seoTestCountHtmlBreadcrumbs(string $html): int
{
    preg_match('#<nav[^>]*aria-label="Ścieżka nawigacji"[^>]*>(.*?)</nav>#s', $html, $nav);
    expect($nav[1] ?? '')->not->toBe('');
    preg_match_all('#<li\b[^>]*>#', $nav[1], $items);

    return count($items[0]);
}

function seoTestPublishOffer(
    User $actor,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze,
    int $qty = 5,
    string $variant = '',
    ?string $ean = null,
): Offer {
    $draft = app(SaveOffer::class)->handle($actor, $shop, new OfferData(
        locationId: $location->id,
        area: $area,
        legacyId: $legacyId,
        variant: $variant,
        priceGrosze: $priceGrosze,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: $qty,
        ean: $ean,
        updateEan: $ean !== null,
    ));

    return app(PublishOffer::class)->handle($actor, $draft);
}

function seoTestAddReview(Shop $shop, Location $location, int $rating, ?string $comment = null): void
{
    $customer = aquarist();
    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => (string) Str::uuid(),
        'business_date' => today(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);
    $order = $checkout->orders()->create([
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $customer->id,
        'state' => OrderState::PickedUp,
        'version' => 1,
        'total_grosze' => 1500,
        'finished_at' => now(),
    ]);
    $order->events()->create([
        'shop_id' => $shop->id,
        'order_version' => $order->version,
        'from_state' => OrderState::Ready,
        'to_state' => OrderState::PickedUp,
        'occurred_at' => now(),
    ]);

    app(SubmitReview::class)->handle($customer, $order, new ReviewData($rating, $comment));
}

it('outputs Organization PNG logo (>=112px), WebSite SearchAction JSON-LD and inter-latin-ext preload on home page', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $html = $this->get('/')->assertOk()->getContent();
    $blocks = seoTestExtractJsonLd($html);

    $org = seoTestFindNodeByType($blocks, 'Organization');
    $site = seoTestFindNodeByType($blocks, 'WebSite');

    expect($org)->not->toBeNull()
        ->and($org['name'])->toBe('Aikwarium')
        ->and($org['logo']['@type'] ?? null)->toBe('ImageObject')
        ->and((string) ($org['logo']['url'] ?? ''))->toContain('aikwarium-512.png')->not->toContain('favicon.ico')
        ->and((int) ($org['logo']['width'] ?? 0))->toBeGreaterThanOrEqual(112)
        ->and((int) ($org['logo']['height'] ?? 0))->toBeGreaterThanOrEqual(112)
        ->and($site)->not->toBeNull()
        ->and($site['potentialAction']['@type'] ?? null)->toBe('SearchAction')
        ->and($site['potentialAction']['target']['urlTemplate'] ?? null)->toBe(route('catalog.search').'?q={search_term_string}')
        ->and($html)->toContain('fonts/inter/inter-latin-ext-400-normal.woff2" as="font" type="font/woff2" crossorigin');
});

it('outputs Product with AggregateOffer, og:type product, image dimensions and matching BreadcrumbList on /katalog/{area}/{id}', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Bez ofert: Product bez AggregateOffer, og:type="product" i domyślne og:image z wymiarami
    $noOffersHtml = $this->get('/katalog/fauna/FN0013')->assertOk()->getContent();
    $noOffersBlocks = seoTestExtractJsonLd($noOffersHtml);
    $noOffersProduct = seoTestFindNodeByType($noOffersBlocks, 'Product');

    expect($noOffersProduct)->not->toBeNull()
        ->and($noOffersProduct['sku'])->toBe('FN0013')
        ->and($noOffersProduct)->not->toHaveKey('offers')
        ->and($noOffersHtml)->toContain('<meta property="og:type" content="product">')
        ->toContain('<meta property="og:image:width" content="1600">')
        ->toContain('<meta property="og:image:height" content="1000">');

    // Dodajemy lokalne zdjęcie PNG 2x2 na dysku publicznym
    Storage::fake('public');
    $pngData = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAADklEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        true,
    );
    Storage::disk('public')->put('kb/test-ryba.png', (string) $pngData);
    $record = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0013')->firstOrFail();
    Photo::query()->create([
        'record_id' => $record->id,
        'file_path' => 'kb/test-ryba.png',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    // Dodajemy dwie oferty z różnymi cenami (jedna dostępna, jedna z ilością 0)
    [$shop1, $owner1, $loc1] = openShop('5260250274', 'Sklep A');
    [$shop2, $owner2, $loc2] = openShop('7740001454', 'Sklep B');
    seoTestPublishOffer($owner1, $shop1, $loc1, Area::Fauna, 'FN0013', 1250, qty: 0);
    seoTestPublishOffer($owner2, $shop2, $loc2, Area::Fauna, 'FN0013', 2490, qty: 4);

    $html = $this->get('/katalog/fauna/FN0013')->assertOk()->getContent();
    $blocks = seoTestExtractJsonLd($html);
    $product = seoTestFindNodeByType($blocks, 'Product');
    $breadcrumbs = seoTestFindNodeByType($blocks, 'BreadcrumbList');

    expect($product)->not->toBeNull()
        ->and($product['offers']['@type'] ?? null)->toBe('AggregateOffer')
        ->and($product['offers']['priceCurrency'] ?? null)->toBe('PLN')
        ->and($product['offers']['lowPrice'] ?? null)->toBe('12.50')
        ->and($product['offers']['highPrice'] ?? null)->toBe('24.90')
        ->and($product['offers']['offerCount'] ?? null)->toBe(2)
        ->and($product['offers']['availability'] ?? null)->toBe('https://schema.org/InStock')
        ->and($html)->toContain('<meta property="og:type" content="product">')
        ->toContain('<meta property="og:image:width" content="2">')
        ->toContain('<meta property="og:image:height" content="2">')
        ->and($breadcrumbs)->not->toBeNull()
        ->and(count($breadcrumbs['itemListElement']))->toBe(seoTestCountHtmlBreadcrumbs($html));

    foreach ($breadcrumbs['itemListElement'] as $index => $item) {
        expect($item['position'])->toBe($index + 1)
            ->and($item['name'])->not->toBeEmpty()
            ->and($item['item'] ?? '')->toStartWith('http');
    }

    // Gdy wszystkie oferty mają ilość 0, dostępność to OutOfStock
    Offer::query()->where('legacy_id', 'FN0013')->update(['free_qty' => 0]);
    $outHtml = $this->get('/katalog/fauna/FN0013')->assertOk()->getContent();
    $outProduct = seoTestFindNodeByType(seoTestExtractJsonLd($outHtml), 'Product');
    expect($outProduct['offers']['availability'] ?? null)->toBe('https://schema.org/OutOfStock');
});

it('outputs Store JSON-LD with location addresses and AggregateRating only above threshold', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::ShopReviews, ['window_days' => 30, 'min_to_show' => 2, 'max_length' => 500]);

    [$shop, $owner, $loc1] = openShop('5260250274', 'Sklep Akwarystyczny Odra');
    $shop->forceFill([
        'contact_email' => 'kontakt@odra.example',
        'contact_phone' => '61 111 22 33',
    ])->save();

    $loc1 = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Salon Centrum',
        address: 'Rynek 10',
        city: 'Poznań',
        phone: '61 111 22 33',
        openingHours: 'Pn-Pt 10:00-18:00',
    ), $loc1);

    // Druga placówka z ukrytym adresem ulicy (firma mobilna): streetAddress nie może wyciec do JSON-LD
    app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Oddział Wrocław',
        address: 'Tajna 99',
        city: 'Wrocław',
        hideStreetAddress: true,
    ));

    seoTestPublishOffer($owner, $shop, $loc1, Area::Fauna, 'FN0001', 1900);

    // 1 opinia (poniżej progu 2): brak AggregateRating
    seoTestAddReview($shop, $loc1, 5, 'Pierwsza opinia');

    $shopUrl = route('shops.show', $shop->slug);
    $htmlBelow = $this->get($shopUrl)->assertOk()->getContent();
    $blocksBelow = seoTestExtractJsonLd($htmlBelow);
    $storeBelow = seoTestFindNodeByType($blocksBelow, 'Store');

    expect($storeBelow)->not->toBeNull()
        ->and($storeBelow['name'])->toBe('Sklep Akwarystyczny Odra')
        ->and($storeBelow['email'])->toBe('kontakt@odra.example')
        ->and($storeBelow['address'])->toBeArray()->toHaveCount(2)
        ->and($storeBelow['address'][0]['streetAddress'] ?? null)->toBe('Rynek 10')
        ->and($storeBelow['address'][0]['addressLocality'] ?? null)->toBe('Poznań')
        ->and($storeBelow['address'][1]['addressLocality'] ?? null)->toBe('Wrocław')
        ->and($storeBelow['address'][1])->not->toHaveKey('streetAddress')
        ->and($storeBelow)->not->toHaveKey('aggregateRating');

    // 2 opinie (osiągnięty próg 2): pojawia się AggregateRating
    seoTestAddReview($shop, $loc1, 4, 'Druga opinia');

    $htmlAbove = $this->get($shopUrl)->assertOk()->getContent();
    $storeAbove = seoTestFindNodeByType(seoTestExtractJsonLd($htmlAbove), 'Store');

    expect($storeAbove)->not->toBeNull()
        ->and($storeAbove['aggregateRating']['@type'] ?? null)->toBe('AggregateRating')
        ->and((float) ($storeAbove['aggregateRating']['ratingValue'] ?? 0))->toBe(4.5)
        ->and((int) ($storeAbove['aggregateRating']['reviewCount'] ?? 0))->toBe(2);
});

it('outputs ItemList on /sklep catalog pages and keeps JSON-LD and HTML breadcrumbs aligned across all public listings', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $loc] = openShop('5260250274', 'Sklep Wisła');
    seoTestPublishOffer($owner, $shop, $loc, Area::Fauna, 'FN0001', 1500);
    seoTestPublishOffer($owner, $shop, $loc, Area::Fauna, 'FN0011', 2200);

    $campaign = Campaign::create([
        'slug' => 'letnia-promocja',
        'name' => 'Letnia promocja',
        'description' => 'Obniżki letnie w sklepach.',
        'badge_text' => 'Lato',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(5),
        'state' => CampaignState::Published,
    ]);

    // ItemList na /sklep oraz /sklep/ryby
    $shopIndexHtml = $this->get('/sklep')->assertOk()->getContent();
    $shopIndexBlocks = seoTestExtractJsonLd($shopIndexHtml);
    $itemList = seoTestFindNodeByType($shopIndexBlocks, 'ItemList');

    expect($itemList)->not->toBeNull()
        ->and($itemList['numberOfItems'])->toBe(2)
        ->and($itemList['itemListElement'][0]['@type'])->toBe('ListItem')
        ->and($itemList['itemListElement'][0]['item']['@type'])->toBe('Product')
        ->and($itemList['itemListElement'][0]['item']['offers']['priceCurrency'])->toBe('PLN');

    // Spójność liczby poziomów okruszków HTML i JSON-LD oraz poprawność JSON na każdej stronie
    $urlsWithBreadcrumbs = [
        '/katalog/fauna/FN0001',
        '/sklep',
        '/sklep/ryby',
        '/sklep/ryby/ryby-akwariowe',
        route('shops.show', $shop->slug),
        route('shops.reviews.index', $shop->slug),
        '/szukaj',
        '/promocje',
        route('promotions.show', $campaign->slug),
    ];

    foreach ($urlsWithBreadcrumbs as $url) {
        $html = $this->get($url)->assertOk()->getContent();
        $blocks = seoTestExtractJsonLd($html);
        $breadcrumbNode = seoTestFindNodeByType($blocks, 'BreadcrumbList');

        expect($breadcrumbNode)->not->toBeNull();
        expect(count($breadcrumbNode['itemListElement']))->toBe(seoTestCountHtmlBreadcrumbs($html));

        foreach ($breadcrumbNode['itemListElement'] as $index => $item) {
            expect($item['position'])->toBe($index + 1)
                ->and($item['name'])->not->toBeEmpty()
                ->and($item['item'] ?? '')->toStartWith('http');
        }
    }
});

it('serves sitemap index with non-empty submaps, lastmod, cache and respects SeoSitemapSections', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Bez aktywnych sklepów i bez dekoracji: brak pustych podmap sitemap-shops.xml, sitemap-pages.xml, sitemap-catalog-decorations.xml
    $initialIndex = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect(simplexml_load_string($initialIndex))->not->toBeFalse()
        ->and($initialIndex)->toContain(route('sitemap.static'), route('sitemap.categories'), route('sitemap.promotions'), route('sitemap.catalog', 'fauna'))
        ->not->toContain(route('sitemap.shops'), route('sitemap.pages'), route('sitemap.catalog', 'decorations'));

    $this->get('/sitemap-shops.xml')->assertNotFound();
    $this->get('/sitemap-pages.xml')->assertNotFound();
    $this->get('/sitemap-catalog-decorations.xml')->assertNotFound();

    // Dodajemy aktywny sklep, aktywną kampanię, szkic kampanii i rekord dekoracji
    [$shop, $owner, $loc] = openShop('5260250274', 'Sklep Koral');
    seoTestPublishOffer($owner, $shop, $loc, Area::Fauna, 'FN0001', 1500);

    $activeCampaign = Campaign::create([
        'slug' => 'jesien-2026',
        'name' => 'Jesień 2026',
        'badge_text' => 'Jesień',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(7),
        'state' => CampaignState::Published,
    ]);
    $draftCampaign = Campaign::create([
        'slug' => 'szkic-kampanii',
        'name' => 'Szkic kampanii',
        'badge_text' => 'Szkic',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(7),
        'state' => CampaignState::Draft,
    ]);

    $batchId = app(Catalog::class)->activeBatchId();
    $decRecord = catalogRecord(Area::Decorations, 'DK0001');
    Entry::create([
        'batch_id' => $batchId,
        'record_id' => $decRecord->id,
        'position' => 1,
        'product_name' => 'Korzeń Red Moor',
        'fields' => ['rodzaj' => 'Korzenie', 'produkt' => 'Korzeń Red Moor'],
        'tokens' => ['rodzaj' => ['Korzenie']],
        'search_text' => 'korzen red moor dk0001',
    ]);

    // Dezaktywujemy jedną podkategorię: nie może trafić do sitemap-categories.xml
    ShopCategory::query()->where('slug', 'slimaki')->update(['active' => false]);

    $indexXml = $this->get('/sitemap.xml')->assertOk()->getContent();
    $indexDoc = simplexml_load_string($indexXml);
    expect($indexDoc)->not->toBeFalse()
        ->and($indexDoc->getName())->toBe('sitemapindex')
        ->and($indexXml)->toContain(
            '<loc>'.route('sitemap.static').'</loc>',
            '<loc>'.route('sitemap.categories').'</loc>',
            '<loc>'.route('sitemap.promotions').'</loc>',
            '<loc>'.route('sitemap.shops').'</loc>',
            '<loc>'.route('sitemap.catalog', 'fauna').'</loc>',
            '<loc>'.route('sitemap.catalog', 'decorations').'</loc>',
        )
        ->not->toContain(route('sitemap.pages'));

    // Podmapa kategorii: /sklep, działy i aktywne podkategorie z lastmod; bez nieaktywnych
    $categoriesXml = $this->get('/sitemap-categories.xml')->assertOk()->getContent();
    expect(simplexml_load_string($categoriesXml))->not->toBeFalse()
        ->and($categoriesXml)->toContain(
            '<loc>'.route('shop.index').'</loc>',
            '<loc>'.route('shop.department', 'ryby').'</loc>',
            '<loc>'.route('shop.subcategory', ['ryby', 'ryby-akwariowe']).'</loc>',
            '<lastmod>',
        )
        ->not->toContain('/sklep/ryby/slimaki');

    // Podmapa sklepów: strona sklepu i opinie z lastmod
    $shopsXml = $this->get('/sitemap-shops.xml')->assertOk()->getContent();
    expect(simplexml_load_string($shopsXml))->not->toBeFalse()
        ->and($shopsXml)->toContain(
            '<loc>'.route('shops.show', $shop->slug).'</loc>',
            '<loc>'.route('shops.reviews.index', $shop->slug).'</loc>',
            '<lastmod>',
        );

    // Podmapa promocji: /promocje oraz aktywna kampania, bez szkicu
    $promoXml = $this->get('/sitemap-promotions.xml')->assertOk()->getContent();
    expect(simplexml_load_string($promoXml))->not->toBeFalse()
        ->and($promoXml)->toContain(
            '<loc>'.route('promotions.index').'</loc>',
            '<loc>'.route('promotions.show', $activeCampaign->slug).'</loc>',
            '<lastmod>',
        )
        ->not->toContain($draftCampaign->slug);

    // Podmapa dekoracji
    $decXml = $this->get('/sitemap-catalog-decorations.xml')->assertOk()->getContent();
    expect(simplexml_load_string($decXml))->not->toBeFalse()
        ->and($decXml)->toContain('<loc>'.route('catalog.show', ['decorations', 'DK0001']).'</loc>', '<lastmod>');
    expect(cache()->has(SeoController::submapCacheKey('catalog-decorations', (string) $batchId)))->toBeTrue();

    // Wyłączenie wybranych sekcji w SettingKey::SeoSitemapSections ukrywa je z indeksu i daje 404 na podmapie
    shopSetting(SettingKey::SeoSitemapSections, [
        'static' => true,
        'pages' => true,
        'categories' => false,
        'promotions' => false,
        'shops' => true,
        'fauna' => true,
        'flora' => true,
        'equipment' => true,
        'care' => true,
        'decorations' => false,
    ]);

    $filteredIndex = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($filteredIndex)
        ->not->toContain(route('sitemap.categories'), route('sitemap.promotions'), route('sitemap.catalog', 'decorations'))
        ->toContain(route('sitemap.shops'), route('sitemap.catalog', 'fauna'));

    $this->get('/sitemap-categories.xml')->assertNotFound();
    $this->get('/sitemap-promotions.xml')->assertNotFound();
    $this->get('/sitemap-catalog-decorations.xml')->assertNotFound();
});

it('enforces self-canonical with ?page=N and noindex,follow without canonical on filtered or placeholder pages', function () {
    config(['seo.indexable' => true]);
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $loc] = openShop('5260250274', 'Sklep Paginacja');
    seoTestPublishOffer($owner, $shop, $loc, Area::Fauna, 'FN0001', 1500);

    // Self-canonical z ?page=2 na stronach paginowanych bez filtrów
    foreach ([
        '/sklep' => route('shop.index').'?page=2',
        '/sklep/ryby' => route('shop.department', 'ryby').'?page=2',
        '/promocje' => route('promotions.index').'?page=2',
        '/szukaj' => route('catalog.search').'?page=2',
        route('shops.show', $shop->slug) => route('shops.show', $shop->slug).'?page=2',
        route('shops.reviews.index', $shop->slug) => route('shops.reviews.index', $shop->slug).'?page=2',
    ] as $path => $expectedCanonical) {
        $this->get($path.'?page=2')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.$expectedCanonical.'">', false)
            ->assertDontSee('noindex', false);
    }

    // noindex,follow bez canonical na wyszukiwaniu, filtrach, sortowaniu i stronach prawnych w przygotowaniu
    foreach ([
        '/sklep?miasto=Poznań',
        '/sklep/ryby?sortuj=cena_rosnaco',
        '/promocje?dowoz=1',
        '/szukaj?q=Gupik',
        route('shops.show', $shop->slug).'?obszar=fauna',
        '/regulamin',
        '/prywatnosc',
        '/kontakt',
        '/dla-sklepow',
    ] as $url) {
        $this->get($url)
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertDontSee('<link rel="canonical"', false);
    }
});
