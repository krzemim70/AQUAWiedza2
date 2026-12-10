<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\OnlinePayments;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

function offerCardFixturePublish(
    User $owner,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze,
    int $qty = 5,
    string $variant = '',
    bool $inStock = false,
    ?int $promoPriceGrosze = null,
    ?int $campaignId = null,
): Offer {
    $draft = app(SaveOffer::class)->handle($owner, $shop, new OfferData(
        locationId: $location->id,
        area: $area,
        legacyId: $legacyId,
        variant: $variant,
        priceGrosze: $priceGrosze,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: $qty,
    ));

    $offer = app(PublishOffer::class)->handle($owner, $draft);

    if ($inStock) {
        MerchantAccount::firstOrCreate(
            ['shop_id' => $shop->id, 'provider' => OnlinePayments::driver()],
            [
                'external_merchant_id' => 'ext-card-'.$shop->id,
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

    return $offer->refresh();
}

it('renders shared offer-card with cart button, shop link, Omnibus price and without stock counts across all offer lists', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Kafelek');

    $record = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0001')->firstOrFail();
    Photo::query()->create([
        'record_id' => $record->id,
        'url' => '/storage/kb/gupik-kafelek.jpg',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    $campaign = Campaign::create([
        'slug' => 'promocja-kafelka',
        'name' => 'Promocja kafelka',
        'description' => 'Kampania testowa.',
        'badge_text' => 'Okazja',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(5),
        'min_discount_percent' => null,
        'state' => CampaignState::Published,
    ]);

    $promoOffer = offerCardFixturePublish(
        owner: $owner,
        shop: $shop,
        location: $location,
        area: Area::Fauna,
        legacyId: 'FN0001',
        priceGrosze: 2500,
        qty: 7,
        variant: 'Samiec',
        inStock: true,
        promoPriceGrosze: 1990,
        campaignId: $campaign->id,
    );

    $upsellOffer = offerCardFixturePublish(
        owner: $owner,
        shop: $shop,
        location: $location,
        area: Area::Care,
        legacyId: 'CH0015',
        priceGrosze: 3200,
        qty: 4,
        variant: '100 g',
    );

    $buyer = aquarist();
    $shopUrl = route('shops.show', $shop->slug);
    $productUrl = route('catalog.show', ['fauna', 'FN0001']);
    $offerUrl = route('offers.show', [$promoOffer->id, PublicOffer::slugFor('Gupik Pawie Oczko')]);

    // Wszystkie publiczne listy ofert: /sklep, /szukaj, /promocje, /promocje/{campaign}, /katalog/{area}/{id}
    foreach ([
        route('shop.index'),
        route('catalog.search', ['q' => 'Gupik']),
        route('promotions.index'),
        route('promotions.show', $campaign->slug),
        $productUrl,
    ] as $url) {
        $response = $this->actingAs($buyer)->get($url)->assertOk();
        $html = (string) $response->getContent();

        $response
            ->assertSee('data-offer-card', false)
            ->assertSee('class="offer-card-link"', false)
            ->assertSee('href="'.$offerUrl.'"', false)
            ->assertSee('class="offer-card-shop-link"', false)
            ->assertSee('href="'.$shopUrl.'"', false)
            ->assertSee('Sklep Kafelek')
            ->assertSee('Poznań')
            ->assertSee('Promocja')
            ->assertSee('Najniższa cena')
            ->assertSee('data-cart-add-form', false)
            ->assertSee('Dodaj do koszyka')
            ->assertSee('offer-card-cta', false)
            ->assertSee('loading="lazy"', false)
            ->assertSee('width="400"', false)
            ->assertSee('height="300"', false)
            ->assertDontSee('offer-card-badge-instock', false)
            ->assertDontSee('offer-card-badge-area', false)
            ->assertDontSee('Zobacz produkt')
            ->assertDontSee('Dostępna ilość:')
            ->assertDontSee('dostępna ilość:');

        // Przycisk koszyka na kafelku ma zawsze wariant główny (primary, bez button-secondary)
        expect($html)->not->toMatch('/class="[^"]*button-secondary[^"]*offer-card-cta|class="[^"]*offer-card-cta[^"]*button-secondary/');

        if ($url === $productUrl) {
            $response->assertDontSee('Na stanie');
        }

        // Brak zagnieżdżonych linków (wzorzec stretched link)
        expect($html)->not->toMatch('/<a\b[^>]*>(?:(?!<\/a>).)*<a\b/s');
    }

    // Sekcja ofert doradcy (advisor._offers) również używa wspólnego kafelka
    Route::middleware('web')->get('/doradca/test-kafelek-ofert', fn () => Blade::render(
        "@include('advisor._card-actions', ['area' => \$area, 'id' => 'FN0001', 'name' => 'Gupik pawie oczko', 'variant' => 'offers'])",
        ['area' => Area::Fauna],
    ));

    $this->actingAs($buyer)->get('/doradca/test-kafelek-ofert')
        ->assertOk()
        ->assertSee('data-offer-card', false)
        ->assertSee('class="offer-card-shop-link"', false)
        ->assertSee('href="'.$shopUrl.'"', false)
        ->assertSee('data-cart-add-form', false)
        ->assertSee('Dodaj do koszyka')
        ->assertDontSee('offer-card-badge-instock', false)
        ->assertDontSee('Na stanie')
        ->assertDontSee('Zobacz produkt')
        ->assertDontSee('Dostępna ilość:')
        ->assertDontSee('dostępna ilość:');

    // Propozycje w /koszyk i w JSON dla okna koszyka
    app(ChangeCart::class)->handle($buyer, $promoOffer->id, 1);

    $this->actingAs($buyer)->get(route('cart.show'))
        ->assertOk()
        ->assertSee('data-offer-card', false)
        ->assertSee('data-offer-id="'.$upsellOffer->id.'"', false)
        ->assertSee('class="offer-card-shop-link"', false)
        ->assertSee('Dodaj do koszyka');

    $this->actingAs($buyer)
        ->postJson(route('cart.add'), ['offer_id' => $promoOffer->id, 'qty' => 1])
        ->assertOk()
        ->assertJsonPath('suggestions.0.offer_id', $upsellOffer->id)
        ->assertJsonPath('suggestions.0.shop_name', 'Sklep Kafelek')
        ->assertJsonPath('suggestions.0.shop_url', $shopUrl)
        ->assertJsonPath('suggestions.0.location_city', 'Poznań');
});

it('grays out zero-stock offers without cart or login button while keeping product and shop links clickable', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Zero');

    $zeroOffer = offerCardFixturePublish(
        owner: $owner,
        shop: $shop,
        location: $location,
        area: Area::Fauna,
        legacyId: 'FN0001',
        priceGrosze: 1800,
        qty: 0,
        variant: 'Wyprzedane',
    );

    $buyer = aquarist();
    $productUrl = route('catalog.show', ['fauna', 'FN0001']);
    $offerUrl = route('offers.show', [$zeroOffer->id, PublicOffer::slugFor('Gupik Pawie Oczko')]);
    $shopUrl = route('shops.show', $shop->slug);

    foreach ([route('shop.index'), $productUrl] as $url) {
        $this->actingAs($buyer)->get($url)
            ->assertOk()
            ->assertSee('offer-card-unavailable', false)
            ->assertSee('data-offer-unavailable', false)
            ->assertSee('Niedostępna')
            ->assertSee('href="'.$offerUrl.'"', false)
            ->assertSee('href="'.$shopUrl.'"', false)
            ->assertDontSee('name="offer_id" value="'.$zeroOffer->id.'"', false)
            ->assertDontSee('Dodaj do koszyka')
            ->assertDontSee('Dostępna ilość:');

        auth()->logout();

        $this->get($url)
            ->assertOk()
            ->assertSee('offer-card-unavailable', false)
            ->assertSee('Niedostępna')
            ->assertSee('href="'.$offerUrl.'"', false)
            ->assertDontSee('Zaloguj się, aby kupić')
            ->assertDontSee('Dodaj do koszyka');
    }
});

it('directs guests on available offer cards to login with return URL using the primary cart button', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Gość');

    $campaign = Campaign::create([
        'slug' => 'kampania-gosc',
        'name' => 'Kampania gość',
        'description' => 'Opis.',
        'badge_text' => 'Promocja',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(5),
        'min_discount_percent' => null,
        'state' => CampaignState::Published,
    ]);

    offerCardFixturePublish(
        owner: $owner,
        shop: $shop,
        location: $location,
        area: Area::Fauna,
        legacyId: 'FN0001',
        priceGrosze: 2200,
        qty: 3,
        promoPriceGrosze: 1600,
        campaignId: $campaign->id,
    );

    $shopHtml = (string) $this->get('/sklep')
        ->assertOk()
        ->assertSee('Dodaj do koszyka')
        ->assertDontSee('Zaloguj się, aby kupić')
        ->assertDontSee('Zobacz produkt')
        ->assertDontSee('data-cart-add-form', false)
        ->assertSee(e(route('login', ['wroc' => '/sklep'])), false)
        ->getContent();

    expect($shopHtml)->toMatch('/<a\s+href="'.preg_quote(e(route('login', ['wroc' => '/sklep'])), '/').'"[^>]*class="[^"]*(?:\bbutton\b[^"]*offer-card-cta|offer-card-cta[^"]*\bbutton\b)[^"]*"/')
        ->not->toMatch('/class="[^"]*button-secondary[^"]*offer-card-cta|class="[^"]*offer-card-cta[^"]*button-secondary/');

    $promoHtml = (string) $this->get('/promocje')
        ->assertOk()
        ->assertSee('Dodaj do koszyka')
        ->assertDontSee('Zaloguj się, aby kupić')
        ->assertDontSee('data-cart-add-form', false)
        ->assertSee('href="'.route('login').'?wroc=/promocje"', false)
        ->getContent();

    expect($promoHtml)->toMatch('/<a\s+href="'.preg_quote(route('login').'?wroc=/promocje', '/').'"[^>]*class="[^"]*(?:\bbutton\b[^"]*offer-card-cta|offer-card-cta[^"]*\bbutton\b)[^"]*"/')
        ->not->toMatch('/class="[^"]*button-secondary[^"]*offer-card-cta|class="[^"]*offer-card-cta[^"]*button-secondary/');
});

it('uses relative /storage/ thumbnail URLs on offer cards instead of APP_URL and provides neutral image fallback', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Zdjęcia');

    $recordFile = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0001')->firstOrFail();
    $photoWithFile = Photo::query()->create([
        'record_id' => $recordFile->id,
        'file_path' => 'photos/species/gupik-lan.jpg',
        'url' => 'http://localhost:8000/storage/photos/species/gupik-lan.jpg',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    $recordUrlOnly = Record::query()->where('area', Area::Care->value)->where('legacy_id', 'CH0015')->firstOrFail();
    $photoWithAppUrl = Photo::query()->create([
        'record_id' => $recordUrlOnly->id,
        'url' => 'http://localhost:8000/storage/kb/pokarm-lan.jpg',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    expect($photoWithFile->publicUrl())->toBe('/storage/photos/species/gupik-lan.jpg')
        ->and($photoWithAppUrl->publicUrl())->toBe('/storage/kb/pokarm-lan.jpg');

    offerCardFixturePublish($owner, $shop, $location, Area::Fauna, 'FN0001', 1500, qty: 4);
    offerCardFixturePublish($owner, $shop, $location, Area::Care, 'CH0015', 2900, qty: 3);

    $this->get('/sklep')
        ->assertOk()
        ->assertSee('src="/storage/photos/species/gupik-lan.jpg"', false)
        ->assertSee('src="/storage/kb/pokarm-lan.jpg"', false)
        ->assertDontSee('src="http://localhost:8000/storage/', false)
        ->assertSee('alt=""', false)
        ->assertSee('data-offer-img', false)
        ->assertSee('data-offer-placeholder', false);
});

it('renders collapsible category details in /sklep with only the active department open and aria-current on the active item', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Kategorie');

    offerCardFixturePublish($owner, $shop, $location, Area::Fauna, 'FN0001', 1500, qty: 4);
    offerCardFixturePublish($owner, $shop, $location, Area::Care, 'CH0015', 2900, qty: 3);

    // Strona główna /sklep: wszystkie działy z podkategoriami zwinięte, rząd przycisków pokazuje działy
    $indexHtml = (string) $this->get('/sklep')->assertOk()->getContent();
    expect($indexHtml)
        ->toContain('data-category-department="ryby"')
        ->toContain('data-category-department="pielegnacja"')
        ->not->toMatch('/<details[^>]*data-category-department="ryby"[^>]*\bopen\b/')
        ->not->toMatch('/<details[^>]*data-category-department="pielegnacja"[^>]*\bopen\b/')
        ->toMatch('/href="'.preg_quote(route('shop.index'), '/').'"[^>]*aria-current="page"/')
        ->toContain('aria-label="Działy sklepu"');

    // Dział /sklep/ryby: otwarty tylko dział ryby, pielegnacja zwinięta, rząd przycisków pokazuje podkategorie działu ryby
    $deptHtml = (string) $this->get('/sklep/ryby')->assertOk()->getContent();
    expect($deptHtml)
        ->toMatch('/<details[^>]*data-category-department="ryby"[^>]*\bopen\b/')
        ->not->toMatch('/<details[^>]*data-category-department="pielegnacja"[^>]*\bopen\b/')
        ->toMatch('/href="'.preg_quote(route('shop.department', 'ryby'), '/').'"[^>]*aria-current="page"/')
        ->toContain('aria-label="Podkategorie działu');

    // Podkategoria /sklep/ryby/ryby-akwariowe: otwarty tylko dział ryby, aria-current na podkategorii
    $subHtml = (string) $this->get('/sklep/ryby/ryby-akwariowe')->assertOk()->getContent();
    expect($subHtml)
        ->toMatch('/<details[^>]*data-category-department="ryby"[^>]*\bopen\b/')
        ->not->toMatch('/<details[^>]*data-category-department="pielegnacja"[^>]*\bopen\b/')
        ->toMatch('/href="'.preg_quote(route('shop.subcategory', ['ryby', 'ryby-akwariowe']), '/').'"[^>]*aria-current="page"/')
        ->not->toMatch('/href="'.preg_quote(route('shop.department', 'ryby'), '/').'"[^>]*aria-current="page"/');
});

it('shows Sklep as the first public navigation link in the header for guests and authenticated users', function () {
    $assertFirstNavLinkIsShop = static function (string $html): void {
        expect(preg_match('/<nav[^>]*id="site-nav"[^>]*>(.*?)<\/nav>/s', $html, $navMatch))->toBe(1);
        expect(preg_match('/<a\b[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/s', $navMatch[1], $firstLink))->toBe(1);
        expect($firstLink[1])->toBe(route('shop.index'));
        expect(trim(strip_tags($firstLink[2])))->toBe('Sklep');
    };

    $guestHtml = (string) $this->get(route('home'))->assertOk()->getContent();
    $assertFirstNavLinkIsShop($guestHtml);

    $userHtml = (string) $this->actingAs(aquarist())->get(route('home'))->assertOk()->getContent();
    $assertFirstNavLinkIsShop($userHtml);
});

it('shows Przejdź do sklepu button and ShopCatalog department tiles with offer counts on the home page', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Główna');

    offerCardFixturePublish($owner, $shop, $location, Area::Fauna, 'FN0001', 1500, qty: 4);
    offerCardFixturePublish($owner, $shop, $location, Area::Fauna, 'FN0011', 1900, qty: 2);
    offerCardFixturePublish($owner, $shop, $location, Area::Care, 'CH0015', 2800, qty: 6);

    $response = $this->get(route('home'))
        ->assertOk()
        ->assertSee('Przejdź do sklepu')
        ->assertSee('href="'.route('shop.index').'"', false)
        ->assertSee('Działy sklepu')
        ->assertSee('href="'.route('shop.department', 'ryby').'"', false)
        ->assertDontSee('href="'.route('shop.department', 'rosliny').'"', false)
        ->assertDontSee('href="'.route('shop.department', 'sprzet').'"', false)
        ->assertSee('href="'.route('shop.department', 'pielegnacja').'"', false)
        ->assertDontSee('href="'.route('shop.department', 'dekoracje').'"', false)
        ->assertSee("2\u{00A0}oferty", false)
        ->assertSee("1\u{00A0}oferta", false)
        ->assertDontSee("0\u{00A0}ofert", false);

    expect(substr_count((string) $response->getContent(), '<h1'))->toBe(1);
});

it('renders the offer count summary only once on /promocje and /promocje/{campaign}', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Licznik');

    $campaign = Campaign::create([
        'slug' => 'kampania-licznik',
        'name' => 'Kampania licznik',
        'description' => 'Opis kampanii.',
        'badge_text' => 'Promocja',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(5),
        'min_discount_percent' => null,
        'state' => CampaignState::Published,
    ]);

    offerCardFixturePublish(
        owner: $owner,
        shop: $shop,
        location: $location,
        area: Area::Fauna,
        legacyId: 'FN0001',
        priceGrosze: 2500,
        qty: 5,
        promoPriceGrosze: 1800,
        campaignId: $campaign->id,
    );

    $indexHtml = (string) $this->get(route('promotions.index'))->assertOk()->getContent();
    expect(substr_count($indexHtml, 'Cała Polska · Liczba ofert: 1'))->toBe(1);

    $showHtml = (string) $this->get(route('promotions.show', $campaign->slug))->assertOk()->getContent();
    expect(substr_count($showHtml, 'Cała Polska · Liczba ofert: 1'))->toBe(1);
});
