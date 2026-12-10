<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function createListingBatch(): Batch
{
    return Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'checksum' => bin2hex(random_bytes(8)),
        'files' => [],
        'counts' => [],
        'errors' => [],
        'activated_at' => now()->subDay(),
    ]);
}

function addCatalogItem(Batch $batch, Area $area, string $legacyId, string $name, int $position = 1): Entry
{
    $record = catalogRecord($area, $legacyId);
    $isLiving = in_array($area, [Area::Fauna, Area::Flora], true);

    return Entry::create([
        'batch_id' => $batch->id,
        'record_id' => $record->id,
        'position' => $position,
        'name_pl' => $isLiving ? $name : null,
        'name_latin' => null,
        'product_name' => $isLiving ? null : $name,
        'fields' => [],
        'tokens' => [],
        'search_text' => Catalog::fold($name.' '.$legacyId),
    ]);
}

function createPublishedShopOffer(
    User $owner,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze,
    ?string $ean = null,
    bool $inStock = false,
    ?int $promoPriceGrosze = null,
    ?int $campaignId = null,
    ?int $createdHoursAgo = null,
): Offer {
    $offer = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData(
            locationId: $location->id,
            area: $area,
            legacyId: $legacyId,
            variant: '',
            priceGrosze: $priceGrosze,
            validFrom: now()->subDays(5),
            validTo: now()->addDays(30),
            freeQty: 10,
            ean: $ean,
            updateEan: $ean !== null,
        ),
    );

    $offer = app(PublishOffer::class)->handle($owner, $offer);

    if ($inStock) {
        MerchantAccount::firstOrCreate(
            ['shop_id' => $shop->id, 'provider' => 'fake'],
            [
                'external_merchant_id' => 'merchant-'.$shop->id,
                'kyc_status' => MerchantAccount::STATUS_VERIFIED,
                'verified_at' => now()->subDay(),
            ],
        );

        $offer->forceFill([
            'stock_source' => StockSource::Integration,
            'stock_synced_at' => now(),
        ])->save();
    }

    if ($promoPriceGrosze !== null) {
        DB::table('shop_offer_price_history')->insert([
            'offer_id' => $offer->id,
            'kind' => 'regular',
            'price_grosze' => $priceGrosze,
            'valid_from' => now()->subDays(10),
            'valid_to' => null,
        ]);

        $offer->forceFill([
            'promo_price_grosze' => $promoPriceGrosze,
            'promo_from' => now()->subHour(),
            'promo_to' => now()->addDays(5),
            'campaign_id' => $campaignId,
        ])->save();
    }

    if ($createdHoursAgo !== null) {
        DB::table('shop_offers')
            ->where('id', $offer->id)
            ->update(['created_at' => now()->subHours($createdHoursAgo)]);
    }

    return $offer->refresh();
}

function seedListingFixture(): array
{
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    $batch = createListingBatch();
    addCatalogItem($batch, Area::Fauna, 'FN0001', 'Neon Alfa', 1);
    addCatalogItem($batch, Area::Flora, 'FL0001', 'Neon Beta', 2);
    addCatalogItem($batch, Area::Equipment, 'SP0001', 'Neon Gamma', 3);

    [$shopA, $ownerA, $locPoznan] = openShop('5260250274', 'Sklep Poznań');
    $locPoznan = app(SaveLocation::class)->handle($ownerA, $shopA, new LocationData(
        name: 'Główna',
        address: 'Rynek 1',
        city: 'Poznań',
        active: true,
        latitude: 52.4064,
        longitude: 16.9252,
        deliveryEnabled: true,
        deliveryRadiusKm: 25,
        deliveryFeeGrosze: 1500,
        deliveryFreeFromGrosze: 10000,
        postalCode: '61-772',
    ), $locPoznan);

    [$shopB, $ownerB, $locKrakow] = openShop('5260250280', 'Sklep Kraków');
    $locKrakow = app(SaveLocation::class)->handle($ownerB, $shopB, new LocationData(
        name: 'Centrum',
        address: 'Floriańska 5',
        city: 'Kraków',
        active: true,
        latitude: 50.0614,
        longitude: 19.9366,
        deliveryEnabled: false,
        postalCode: '31-019',
    ), $locKrakow);

    $campaign = Campaign::create([
        'slug' => 'wiosna-akwarysty',
        'name' => 'Wiosna akwarysty',
        'description' => 'Sezonowe obniżki na wybrane oferty.',
        'badge_text' => 'Wiosna',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(10),
        'min_discount_percent' => null,
        'state' => CampaignState::Published,
    ]);

    // FN0001: Poznań, dowóz, Na stanie, najtańsza (12 zł promo / 20 zł regular), średni wiek
    $offerAlfa = createPublishedShopOffer(
        owner: $ownerA,
        shop: $shopA,
        location: $locPoznan,
        area: Area::Fauna,
        legacyId: 'FN0001',
        priceGrosze: 2000,
        ean: '5901234567893',
        inStock: true,
        promoPriceGrosze: 1200,
        campaignId: $campaign->id,
        createdHoursAgo: 48,
    );

    // FL0001: Kraków, bez dowozu, bez Na stanie, średnia cena (35 zł promo / 50 zł regular), najnowsza
    $offerBeta = createPublishedShopOffer(
        owner: $ownerB,
        shop: $shopB,
        location: $locKrakow,
        area: Area::Flora,
        legacyId: 'FL0001',
        priceGrosze: 5000,
        inStock: false,
        promoPriceGrosze: 3500,
        campaignId: $campaign->id,
        createdHoursAgo: 2,
    );

    // SP0001: Poznań, dowóz, bez Na stanie, najdroższa (90 zł promo / 120 zł regular), najstarsza
    $offerGamma = createPublishedShopOffer(
        owner: $ownerA,
        shop: $shopA,
        location: $locPoznan,
        area: Area::Equipment,
        legacyId: 'SP0001',
        priceGrosze: 12000,
        inStock: false,
        promoPriceGrosze: 9000,
        campaignId: $campaign->id,
        createdHoursAgo: 96,
    );

    return compact('batch', 'campaign', 'offerAlfa', 'offerBeta', 'offerGamma');
}

it('filters /szukaj by city, area, in_stock, delivery, and price range and renders ad slot and mobile dialog', function () {
    seedListingFixture();

    $base = $this->get('/szukaj?q=Neon');
    $base->assertOk()
        ->assertSee('Neon Alfa')
        ->assertSee('Neon Beta')
        ->assertSee('Neon Gamma')
        ->assertSee('data-ad-slot="search_sidebar"', false)
        ->assertSee('<dialog id="search-filters-dialog"', false)
        ->assertSee('Filtry (0)');

    $this->get('/szukaj?q=Neon&miasto=Krak%C3%B3w')
        ->assertOk()
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Alfa')
        ->assertDontSee('Neon Gamma')
        ->assertSee('Filtry (1)')
        ->assertSee('Miasto: Kraków');

    $this->get('/szukaj?q=Neon&obszar=equipment')
        ->assertOk()
        ->assertSee('Neon Gamma')
        ->assertDontSee('Neon Alfa')
        ->assertDontSee('Neon Beta')
        ->assertSee('Obszar: Sprzęt');

    $this->get('/szukaj?q=Neon&na_stanie=1')
        ->assertOk()
        ->assertSee('Neon Alfa')
        ->assertDontSee('Neon Beta')
        ->assertDontSee('Neon Gamma')
        ->assertSee('Filtry (1)');

    $this->get('/szukaj?q=Neon&dowoz=1')
        ->assertOk()
        ->assertSee('Neon Alfa')
        ->assertSee('Neon Gamma')
        ->assertDontSee('Neon Beta');

    $this->get('/szukaj?q=Neon&cena_od=20&cena_do=50')
        ->assertOk()
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Alfa')
        ->assertDontSee('Neon Gamma')
        ->assertSee('Filtry (2)');

    $this->get('/szukaj?miasto=Krak%C3%B3w')
        ->assertOk()
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Alfa')
        ->assertSee('Filtry (1)');
});

it('sorts /szukaj by relevance, price asc, price desc, and newest', function () {
    seedListingFixture();

    $this->get('/szukaj?q=Neon&sortuj=cena_rosnaco')
        ->assertOk()
        ->assertSeeInOrder(['Neon Alfa', 'Neon Beta', 'Neon Gamma']);

    $this->get('/szukaj?q=Neon&sortuj=cena_malejaco')
        ->assertOk()
        ->assertSeeInOrder(['Neon Gamma', 'Neon Beta', 'Neon Alfa']);

    $this->get('/szukaj?q=Neon&sortuj=najnowsze')
        ->assertOk()
        ->assertSeeInOrder(['Neon Beta', 'Neon Alfa', 'Neon Gamma']);
});

it('supports EAN barcode search combined with filters and shows clear filters link on empty results', function () {
    seedListingFixture();

    $this->get('/szukaj?q=5901234567893&miasto=Pozna%C5%84&na_stanie=1&cena_do=20')
        ->assertOk()
        ->assertSee('Neon Alfa')
        ->assertSee('5901234567893');

    $this->get('/szukaj?q=5901234567893&miasto=Krak%C3%B3w')
        ->assertOk()
        ->assertDontSee('Neon Alfa')
        ->assertSee('Nie znaleziono produktu o tym kodzie dla wybranych filtrów.')
        ->assertSee('Wyczyść filtry');
});

it('paginates /szukaj using ListingConfig.per_page and preserves query parameters in page links', function () {
    seedListingFixture();
    shopSetting(SettingKey::ListingConfig, ['per_page' => 2, 'similar_limit' => 4, 'recent_views_limit' => 10]);

    $page1 = $this->get('/szukaj?q=Neon&sortuj=cena_rosnaco');
    $page1->assertOk()
        ->assertSee('Neon Alfa')
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Gamma')
        ->assertSee('q=Neon&amp;sortuj=cena_rosnaco&amp;page=2', false);

    $this->get('/szukaj?q=Neon&sortuj=cena_rosnaco&page=2')
        ->assertOk()
        ->assertSee('Neon Gamma')
        ->assertDontSee('Neon Alfa');
});

it('filters, sorts, and paginates /promocje and /promocje/{campaign} and renders promotions_sidebar ad slot', function () {
    seedListingFixture();
    shopSetting(SettingKey::ListingConfig, ['per_page' => 2, 'similar_limit' => 4, 'recent_views_limit' => 10]);

    $this->get('/promocje')
        ->assertOk()
        ->assertSee('data-ad-slot="promotions_sidebar"', false)
        ->assertSee('<dialog id="promotions-filters-dialog"', false)
        ->assertSee('Neon Alfa')
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Gamma')
        ->assertSee('page=2', false);

    $this->get('/promocje?miasto=Pozna%C5%84&dowoz=1&cena_od=50')
        ->assertOk()
        ->assertSee('Neon Gamma')
        ->assertDontSee('Neon Alfa')
        ->assertDontSee('Neon Beta')
        ->assertSee('Filtry (3)');

    $this->get('/promocje?na_stanie=1')
        ->assertOk()
        ->assertSee('Neon Alfa')
        ->assertDontSee('Neon Beta')
        ->assertDontSee('Neon Gamma');

    $this->get('/promocje?obszar=flora')
        ->assertOk()
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Alfa');

    $this->get('/promocje?sortuj=cena_malejaco')
        ->assertOk()
        ->assertSeeInOrder(['Neon Gamma', 'Neon Beta'])
        ->assertDontSee('Neon Alfa')
        ->assertSee('sortuj=cena_malejaco&amp;page=2', false);

    $this->get('/promocje?sortuj=najnowsze')
        ->assertOk()
        ->assertSeeInOrder(['Neon Beta', 'Neon Alfa']);

    $this->get('/promocje/wiosna-akwarysty?miasto=Krak%C3%B3w')
        ->assertOk()
        ->assertSee('data-ad-slot="promotions_sidebar"', false)
        ->assertSee('Neon Beta')
        ->assertDontSee('Neon Alfa');

    $this->get('/promocje?cena_od=500')
        ->assertOk()
        ->assertSee('Brak aktywnych promocji dla wybranych filtrów.')
        ->assertSee('Wyczyść filtry');
});

it('sets noindex,follow on filtered or sorted pages and self-canonical with ?page=N on unfiltered pagination', function () {
    seedListingFixture();
    shopSetting(SettingKey::ListingConfig, ['per_page' => 2, 'similar_limit' => 4, 'recent_views_limit' => 10]);
    config(['seo.indexable' => true]);

    // Bez filtrów, strona 1 i strona 2: indeksowalne z kanonicznym adresem (z ?page=2 dla strony 2)
    $this->get('/promocje')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.route('promotions.index').'">', false)
        ->assertDontSee('noindex');

    $this->get('/promocje?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.route('promotions.index').'?page=2">', false)
        ->assertDontSee('noindex');

    $this->get('/promocje/wiosna-akwarysty?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.route('promotions.show', 'wiosna-akwarysty').'?page=2">', false)
        ->assertDontSee('noindex');

    $this->get('/szukaj?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.route('catalog.search').'?page=2">', false)
        ->assertDontSee('noindex');

    // Z filtrami lub sortowaniem: noindex,follow i bez kanonicznego
    foreach ([
        '/promocje?miasto=Pozna%C5%84',
        '/promocje?sortuj=cena_rosnaco',
        '/promocje?na_stanie=1&page=2',
        '/promocje/wiosna-akwarysty?dowoz=1',
        '/szukaj?q=Neon',
        '/szukaj?obszar=fauna',
        '/szukaj?sortuj=najnowsze',
    ] as $url) {
        $this->get($url)
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex,follow">', false)
            ->assertDontSee('<link rel="canonical"', false);
    }
});
