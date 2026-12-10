<?php

use App\Domain\Campaigns\Actions\SaveAdBanner;
use App\Domain\Campaigns\Data\AdBannerData;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveFeaturedOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Actions\WithdrawOffer;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\SaveFeaturedOfferData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Models\FeaturedOfferState;
use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\OnlinePayments;
use App\Domain\Shops\Services\Actions\PublishServiceOffer;
use App\Domain\Shops\Services\Actions\SaveServiceOffer;
use App\Domain\Shops\Services\Data\ServiceOfferData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use App\Filament\Shop\Resources\Offers\Pages\ListOffers;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

afterEach(function (): void {
    Carbon::setTestNow();
});

function spr8ImportCatalog(): void
{
    $result = app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    expect($result->status)->toBe('imported');
}

function spr8PublishOffer(
    User $actor,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze = 2500,
    int $qty = 5,
    string $variant = '',
    ?string $ean = null,
    ?bool $shippable = null,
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
        shippable: $shippable,
        updateShippable: $shippable !== null,
    ));

    return app(PublishOffer::class)->handle($actor, $draft);
}

/** @return list<array<string, mixed>> */
function spr8ExtractJsonLd(string $html): array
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
 * @param  list<array<string, mixed>>  $blocks
 * @return array<string, mixed>|null
 */
function spr8FindNodeByType(array $blocks, string $type): ?array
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

it('serves /oferta/{id}-{slug} with 200, redirects 301 on wrong slug, returns 410 for ended offers with catalog link and similar, and 404 for missing or draft', function (): void {
    spr8ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop(nip: '5260250274', name: 'Sklep Akwarystyczny Warta');
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Salon Centrum',
        address: 'Rynek 10',
        city: 'Poznań',
        phone: '61 555 44 33',
        openingHours: 'Pn-Pt 10:00-18:00',
        latitude: 52.4064,
        longitude: 16.9252,
        deliveryEnabled: true,
        deliveryRadiusKm: 25,
        deliveryFeeGrosze: 1500,
        deliveryFreeFromGrosze: 15000,
        postalCode: '61-772',
    ), $location);

    app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier DPD', 1990, 20000, true, 0),
    );

    MerchantAccount::query()->create([
        'shop_id' => $shop->id,
        'provider' => OnlinePayments::driver(),
        'external_merchant_id' => 'ext-'.$shop->id,
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $record = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0008')->firstOrFail();
    Photo::query()->create([
        'record_id' => $record->id,
        'url' => '/storage/kb/fn0008.jpg',
        'author' => 'Jan Fotograf',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    // Oferta "Na stanie" z obniżką ceny (Omnibus)
    $inStockOffer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0008', 2500, qty: 6, variant: '3-4 cm');
    $inStockOffer->forceFill([
        'created_at' => now()->subDays(3),
        'stock_source' => StockSource::Integration,
        'stock_synced_at' => now(),
    ])->save();
    app(SetOfferPromotion::class)->handle($owner, $inStockOffer, 1990, now()->addMinute(), now()->addDays(5));
    $this->travel(2)->minutes();

    // Druga oferta "Do potwierdzenia" oraz oferta podobnego gatunku FN0009
    $confirmOffer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0009', 1800, qty: 4);

    // Szkic nieopublikowany -> 404
    $draftOffer = app(SaveOffer::class)->handle($owner, $shop, new OfferData(
        locationId: $location->id,
        area: Area::Fauna,
        legacyId: 'FN0001',
        variant: '',
        priceGrosze: 1400,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: 5,
    ));

    $name = app(Catalog::class)->labels(Area::Fauna, ['FN0008'])['FN0008'];
    $slug = PublicOffer::slugFor($name);
    $canonicalUrl = route('offers.show', [$inStockOffer->id, $slug]);
    $catalogUrl = route('catalog.show', [Area::Fauna->value, 'FN0008']);
    $shopUrl = route('shops.show', $shop->slug);

    // 200 OK dla zalogowanego kupującego
    $buyer = aquarist();
    $this->actingAs($buyer)->get($canonicalUrl)
        ->assertOk()
        ->assertSee($name)
        ->assertSee('/storage/kb/fn0008.jpg', false)
        ->assertSee('Autor zdjęcia: Jan Fotograf')
        ->assertSee('Licencja: CC BY 4.0')
        ->assertSee('Wariant: 3-4 cm')
        ->assertSee('Na stanie')
        ->assertSee('19,90', false)
        ->assertSee('Najniższa cena')
        ->assertSee('data-cart-add-form', false)
        ->assertSee('name="qty"', false)
        ->assertSee('Dodaj do koszyka')
        ->assertSee("Darmowy od 150,00\u{00A0}zł")
        ->assertSee('Sklep Akwarystyczny Warta')
        ->assertSee('href="'.$shopUrl.'"', false)
        ->assertSee('Porównaj wszystkie sklepy')
        ->assertSee('href="'.$catalogUrl.'"', false)
        ->assertSee('Skrót parametrów')
        ->assertSee('Ryby akwariowe');

    // Oferta bez potwierdzonego stanu magazynowego pokazuje "Do potwierdzenia"
    $confirmName = app(Catalog::class)->labels(Area::Fauna, ['FN0009'])['FN0009'];
    $this->actingAs($buyer)->get(route('offers.show', [$confirmOffer->id, PublicOffer::slugFor($confirmName)]))
        ->assertOk()
        ->assertSee('Do potwierdzenia');

    // Gość: link logowania z parametrem wroc zamiast formularza koszyka
    auth()->logout();
    $expectedLoginUrl = str_replace('%2F', '/', route('login', ['wroc' => '/oferta/'.$inStockOffer->id.'-'.$slug]));
    $this->get($canonicalUrl)
        ->assertOk()
        ->assertSee('Dodaj do koszyka')
        ->assertSee('href="'.$expectedLoginUrl.'"', false)
        ->assertDontSee('data-cart-add-form', false);

    // 301 przy błędnym slugu
    $this->get('/oferta/'.$inStockOffer->id.'-niepoprawny-slug')
        ->assertStatus(301)
        ->assertRedirect($canonicalUrl);

    // 410 dla wycofanej oferty z linkiem do /katalog/{area}/{id} i sekcją Podobne
    app(WithdrawOffer::class)->handle($owner, $inStockOffer);
    $this->get($canonicalUrl)
        ->assertStatus(410)
        ->assertSee('Ta oferta nie jest już dostępna')
        ->assertSee('href="'.$catalogUrl.'"', false)
        ->assertSee('Porównaj wszystkie sklepy')
        ->assertSee('data-recommendation-section="similar"', false)
        ->assertSee('Podobne');

    // 410 również przy błędnym slugu dla zakończonej oferty
    $this->get('/oferta/'.$inStockOffer->id.'-zly-slug')->assertStatus(410);

    // 410 dla wygasłej oferty (valid_to w przeszłości)
    $expiredOffer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0011', 2100);
    $expiredOffer->forceFill(['valid_to' => now()->subMinute()])->save();
    $this->get(route('offers.show', [$expiredOffer->id, 'neon-innesa']))
        ->assertStatus(410)
        ->assertSee('href="'.route('catalog.show', [Area::Fauna->value, 'FN0011']).'"', false);

    // 410 dla oferty wstrzymanego sklepu
    $admin = User::factory()->admin()->create();
    app(SuspendShop::class)->handle($admin, $shop, 'kontrola jakości');
    $this->get(route('offers.show', [$confirmOffer->id, PublicOffer::slugFor($confirmName)]))
        ->assertStatus(410);

    // 404 dla nieistniejącego ID oraz nieopublikowanego szkicu
    $this->get('/oferta/999999-nie-istnieje')->assertNotFound();
    $this->get(route('offers.show', [$draftOffer->id, 'gupik-pawie-oczko']))->assertNotFound();
});

it('renders carousels in order with Evidence, offer_bottom ad slot, Featured and More from shop, and hides empty sections', function (): void {
    spr8ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop(nip: '5260250274', name: 'Sklep Kompleksowy');

    // Główna oferta FN0008 oraz oferty wspierające: podobna (FN0009), uzupełniająca (CH0015), promowana (FN0011), kolejna w sklepie (FN0001)
    $mainOffer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0008', 2200);
    spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0009', 1900);
    spr8PublishOffer($owner, $shop, $location, Area::Care, 'CH0015', 3100);
    $featuredOffer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0011', 1500);
    spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1200);

    $admin = User::factory()->admin()->create();
    app(SaveFeaturedOffer::class)->handle($admin, new SaveFeaturedOfferData(
        offerId: $featuredOffer->id,
        placement: FeaturedPlacement::Product,
        startsAt: now()->subHour(),
        endsAt: now()->addDays(5),
        priority: 20,
        state: FeaturedOfferState::Active,
        reason: 'Promowanie w obszarze Fauna',
    ));

    $slot = AdSlot::query()->where('code', AdSlot::CODE_OFFER_BOTTOM)->firstOrFail();
    app(SaveAdBanner::class)->handle($admin, new AdBannerData(
        slotId: $slot->id,
        title: 'Baner pod kartą oferty',
        imagePath: 'ads/banners/offer-bottom.png',
        imageWidth: 728,
        imageHeight: 90,
        altText: 'Reklama pod kartą oferty fauny',
        targetUrl: 'https://partner.example.com/akwaria',
        startsAt: now()->subHour(),
        endsAt: now()->addDays(2),
        priority: 10,
        areaFilter: Area::Fauna->value,
        active: true,
    ));

    $mainName = app(Catalog::class)->labels(Area::Fauna, ['FN0008'])['FN0008'];
    $html = $this->get(route('offers.show', [$mainOffer->id, PublicOffer::slugFor($mainName)]))
        ->assertOk()
        ->assertSee('data-recommendation-section="similar"', false)
        ->assertSee('Podobne')
        ->assertSee('data-recommendation-section="complementary"', false)
        ->assertSee('Przyda się')
        ->assertSee('Dlaczego?')
        ->assertSee('data-ad-slot="offer_bottom"', false)
        ->assertSee('Reklama pod kartą oferty fauny')
        ->assertSee('data-featured-offers', false)
        ->assertSee(route('page', 'zasady-plasowania'), false)
        ->assertSee('data-more-from-shop', false)
        ->assertSee('Więcej z tego sklepu')
        ->getContent();

    // Weryfikacja dokładnej kolejności 5 sekcji pod kartą
    $posSimilar = strpos((string) $html, 'data-recommendation-section="similar"');
    $posComplementary = strpos((string) $html, 'data-recommendation-section="complementary"');
    $posAdSlot = strpos((string) $html, 'data-ad-slot="offer_bottom"');
    $posFeatured = strpos((string) $html, 'data-featured-offers');
    $posMoreFromShop = strpos((string) $html, 'data-more-from-shop');

    expect($posSimilar)->not->toBeFalse()
        ->and($posComplementary)->toBeGreaterThan($posSimilar)
        ->and($posAdSlot)->toBeGreaterThan($posComplementary)
        ->and($posFeatured)->toBeGreaterThan($posAdSlot)
        ->and($posMoreFromShop)->toBeGreaterThan($posFeatured);

    // W "Więcej z tego sklepu" nie ma bieżącej oferty
    $moreChunk = substr((string) $html, (int) $posMoreFromShop);
    expect($moreChunk)->not->toContain('data-offer-id="'.$mainOffer->id.'"');

    // Sekcje bez danych znikają: drugi sklep z pojedynczą ofertą sprzętu (brak Przyda się, brak banera dla sprzętu, brak Promowanych dla sprzętu, brak innych ofert sklepu)
    [$soloShop, $soloOwner, $soloLoc] = openShop(nip: '7740001454', name: 'Sklep Sprzętowy Solo');
    $equipOffer = spr8PublishOffer($soloOwner, $soloShop, $soloLoc, Area::Equipment, 'SP0014', 24900);
    $equipName = app(Catalog::class)->labels(Area::Equipment, ['SP0014'])['SP0014'];

    $this->get(route('offers.show', [$equipOffer->id, PublicOffer::slugFor($equipName)]))
        ->assertOk()
        ->assertSee('data-recommendation-section="similar"', false)
        ->assertDontSee('data-recommendation-section="complementary"', false)
        ->assertDontSee('data-ad-slot="offer_bottom"', false)
        ->assertDontSee('data-featured-offers', false)
        ->assertDontSee('data-more-from-shop', false);
});

it('outputs Product/Offer JSON-LD with gtin13, availability, priceValidUntil, BreadcrumbList, canonical and serves /sitemap-offers.xml', function (): void {
    config()->set('seo.indexable', true);
    spr8ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Bez aktywnych ofert: sitemap-offers.xml nie występuje w indeksie i zwraca 404
    $this->get('/sitemap.xml')->assertOk()->assertDontSee(route('sitemap.offers'), false);
    $this->get('/sitemap-offers.xml')->assertNotFound();

    [$shop, $owner, $location] = openShop(nip: '5260250274', name: 'Sklep SEO');
    $activeOffer = spr8PublishOffer(
        $owner,
        $shop,
        $location,
        Area::Care,
        'CH0015',
        2490,
        qty: 3,
        ean: '5901234567893',
    );
    $withdrawnOffer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);
    app(WithdrawOffer::class)->handle($owner, $withdrawnOffer);
    $draftOffer = app(SaveOffer::class)->handle($owner, $shop, new OfferData(
        locationId: $location->id,
        area: Area::Fauna,
        legacyId: 'FN0011',
        variant: '',
        priceGrosze: 1800,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: 5,
    ));

    $name = app(Catalog::class)->labels(Area::Care, ['CH0015'])['CH0015'];
    $slug = PublicOffer::slugFor($name);
    $canonicalUrl = route('offers.show', [$activeOffer->id, $slug]);

    $html = (string) $this->get($canonicalUrl.'?ref=test')
        ->assertOk()
        ->assertSee('<title>'.$name.' | Sklep SEO | Aikwarium</title>', false)
        ->assertSee('<meta name="description" content="', false)
        ->assertSee('<link rel="canonical" href="'.$canonicalUrl.'">', false)
        ->assertSee('<meta property="og:type" content="product">', false)
        ->getContent();

    $blocks = spr8ExtractJsonLd($html);
    $product = spr8FindNodeByType($blocks, 'Product');
    $breadcrumbs = spr8FindNodeByType($blocks, 'BreadcrumbList');

    expect($product)->not->toBeNull()
        ->and($product['name'])->toBe($name)
        ->and($product['sku'])->toBe('CH0015')
        ->and($product['gtin13'] ?? null)->toBe('5901234567893')
        ->and($product['offers']['@type'] ?? null)->toBe('Offer')
        ->and($product['offers']['priceCurrency'] ?? null)->toBe('PLN')
        ->and($product['offers']['price'] ?? null)->toBe('24.90')
        ->and($product['offers']['availability'] ?? null)->toBe('https://schema.org/InStock')
        ->and($product['offers']['priceValidUntil'] ?? null)->toBe($activeOffer->valid_to->timezone((string) config('app.display_timezone'))->format('Y-m-d'))
        ->and($product['offers']['seller']['@type'] ?? null)->toBe('Organization')
        ->and($product['offers']['seller']['name'] ?? null)->toBe('Sklep SEO')
        ->and($product['offers']['seller']['url'] ?? null)->toBe(route('shops.show', $shop->slug))
        ->and($breadcrumbs)->not->toBeNull();

    // Zgodność liczby okruszków HTML i JSON-LD
    preg_match('#<nav[^>]*aria-label="Ścieżka nawigacji"[^>]*>(.*?)</nav>#s', $html, $navMatch);
    preg_match_all('#<li\b[^>]*>#', $navMatch[1] ?? '', $liMatches);
    expect(count($breadcrumbs['itemListElement']))->toBe(count($liMatches[0]));

    // Dla free_qty = 0 dostępność zmienia się na OutOfStock
    $activeOffer->forceFill(['free_qty' => 0])->save();
    $outHtml = (string) $this->get($canonicalUrl)->assertOk()->getContent();
    $outProduct = spr8FindNodeByType(spr8ExtractJsonLd($outHtml), 'Product');
    expect($outProduct['offers']['availability'] ?? null)->toBe('https://schema.org/OutOfStock');

    // Indeks /sitemap.xml oraz podmapa /sitemap-offers.xml zawierają wyłącznie aktywną ofertę
    $indexXml = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($indexXml)->toContain('<loc>'.route('sitemap.offers').'</loc>');

    $offersXml = (string) $this->get('/sitemap-offers.xml')->assertOk()->getContent();
    expect(simplexml_load_string($offersXml))->not->toBeFalse()
        ->and($offersXml)->toContain('<loc>'.$canonicalUrl.'</loc>', '<lastmod>')
        ->not->toContain('/oferta/'.$withdrawnOffer->id.'-')
        ->not->toContain('/oferta/'.$draftOffer->id.'-');

    // Wyłączenie sekcji offers w SettingKey::SeoSitemapSections ukrywa podmapę i daje 404
    shopSetting(SettingKey::SeoSitemapSections, [
        'static' => true,
        'pages' => true,
        'categories' => true,
        'promotions' => true,
        'shops' => true,
        'offers' => false,
        'fauna' => true,
        'flora' => true,
        'equipment' => true,
        'care' => true,
        'decorations' => true,
        'services' => true,
    ]);

    $this->get('/sitemap.xml')->assertOk()->assertDontSee(route('sitemap.offers'), false);
    $this->get('/sitemap-offers.xml')->assertNotFound();
});

it('counts anonymous offer views once per session, skips bots and shop members, and displays 30-day sum in shop panel', function (): void {
    Carbon::setTestNow('2026-12-10 12:00:00');
    spr8ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop(nip: '5260250274', name: 'Sklep Statystyki');
    $staff = staffOf($shop, $owner);
    $offer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);
    $name = app(Catalog::class)->labels(Area::Fauna, ['FN0001'])['FN0001'];
    $url = route('offers.show', [$offer->id, PublicOffer::slugFor($name)]);

    $today = now()->timezone((string) config('app.display_timezone'))->toDateString();

    // Gość z normalnym User-Agent: zliczenie = 1; ponowne wejście w tej samej sesji nie zwiększa
    $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'])
        ->get($url)
        ->assertOk();
    $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'])
        ->get($url)
        ->assertOk();

    expect((int) DB::table('shop_offer_views')->where('offer_id', $offer->id)->where('view_date', $today)->value('views'))->toBe(1);

    // Boty oraz pusty User-Agent w nowej sesji: zero zliczeń
    foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'Mozilla/5.0 crawler', 'BingSpider/1.0', 'Yahoo! Slurp', 'Slackbot-LinkExpanding preview', ''] as $botUa) {
        $this->flushSession();
        $this->withHeaders(['User-Agent' => $botUa])->get($url)->assertOk();
    }
    expect((int) DB::table('shop_offer_views')->where('offer_id', $offer->id)->where('view_date', $today)->value('views'))->toBe(1);

    // Właściciel i pracownik sklepu w nowej sesji: zero zliczeń
    $this->flushSession();
    $this->actingAs($owner)
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'])
        ->get($url)
        ->assertOk();

    $this->flushSession();
    $this->actingAs($staff)
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'])
        ->get($url)
        ->assertOk();

    expect((int) DB::table('shop_offer_views')->where('offer_id', $offer->id)->where('view_date', $today)->value('views'))->toBe(1);

    // Inny kupujący w nowej sesji zwiększa licznik do 2
    $buyer = aquarist();
    $this->flushSession();
    $this->actingAs($buyer)
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64)'])
        ->get($url)
        ->assertOk();

    expect((int) DB::table('shop_offer_views')->where('offer_id', $offer->id)->where('view_date', $today)->value('views'))->toBe(2);

    // Wpis starszy niż 30 dni nie wchodzi do kolumny "Wyświetlenia (30 dni)" w panelu sklepu
    DB::table('shop_offer_views')->insert([
        'offer_id' => $offer->id,
        'view_date' => now()->timezone((string) config('app.display_timezone'))->subDays(45)->toDateString(),
        'views' => 50,
    ]);

    inShopPanel($shop, $owner);
    $offersList = Livewire::test(ListOffers::class)
        ->assertOk()
        ->assertTableColumnExists('recent_views_sum_views');

    showAllTableColumns($offersList);

    $offersList
        ->assertSee('Wyświetlenia (30 dni)')
        ->assertTableColumnStateSet('recent_views_sum_views', 2, record: $offer);
});

it('links product offer tiles to /oferta/{id}-{slug} across /sklep, /sklepy/{slug}, /szukaj and /katalog while keeping services on /usluga', function (): void {
    spr8ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle($owner, 'Sklep Linki', '5260250274', profileType: ShopProfile::Both);
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'Rynek 1',
        city: 'Poznań',
        latitude: 52.4064,
        longitude: 16.9252,
        postalCode: '61-772',
    ));

    $offer = spr8PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);
    $name = app(Catalog::class)->labels(Area::Fauna, ['FN0001'])['FN0001'];
    $offerUrl = route('offers.show', [$offer->id, PublicOffer::slugFor($name)]);

    $serviceCategory = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();
    $serviceDraft = app(SaveServiceOffer::class)->handle($owner, $shop, new ServiceOfferData(
        locationId: $location->id,
        categoryId: $serviceCategory->id,
        title: 'Serwis zbiornika testowego',
        description: 'Czyszczenie akwarium i filtra z wymianą wody.',
        priceFromGrosze: 20000,
        priceToGrosze: null,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Stationary,
    ));
    $service = app(PublishServiceOffer::class)->handle($owner, $serviceDraft);
    $serviceUrl = route('services.show', [$service->id, $service->slug]);

    // Kafelek oferty prowadzi na /oferta/{id}-{slug} w /sklep, /sklepy/{slug}, /szukaj i /katalog/{area}/{id}
    $this->get('/sklep')->assertOk()->assertSee('href="'.$offerUrl.'"', false);
    $this->get(route('shops.show', $shop->slug))->assertOk()->assertSee('href="'.$offerUrl.'"', false);
    $this->get('/szukaj?q=Gupik')->assertOk()->assertSee('href="'.$offerUrl.'"', false);
    $this->get(route('catalog.show', [Area::Fauna->value, 'FN0001']))->assertOk()->assertSee('href="'.$offerUrl.'"', false);

    // Usługi bez zmian: link nadal prowadzi do /usluga/{id}-{slug}
    $this->get('/sklep/uslugi')->assertOk()->assertSee('href="'.$serviceUrl.'"', false);
});
