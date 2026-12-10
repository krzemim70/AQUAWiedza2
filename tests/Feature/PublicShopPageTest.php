<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShopCompanyProfile;
use App\Domain\Shops\Actions\SubmitReview;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\ReviewData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Shop\Pages\CompanyProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function publicShopPublishOffer(
    User $actor,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze = 2500,
    int $qty = 5,
    string $variant = '',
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
        shippable: $shippable,
    ));

    return app(PublishOffer::class)->handle($actor, $draft);
}

function publicShopAddReview(Shop $shop, Location $location, int $rating, ?string $comment = null): void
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

it('generates unique slugs automatically from shop name when two shops share the same name', function () {
    $owner1 = User::factory()->shop()->create();
    $owner2 = User::factory()->shop()->create();
    $owner3 = User::factory()->shop()->create();

    $first = app(OpenShop::class)->handle($owner1, 'Akwarium Poznań', '5260250274');
    $second = app(OpenShop::class)->handle($owner2, 'Akwarium Poznań', '7740001454');
    $numeric = app(OpenShop::class)->handle($owner3, '12345', '5261040828');

    expect($first->slug)->toBe('akwarium-poznan')
        ->and($second->slug)->toBe('akwarium-poznan-2')
        ->and($numeric->slug)->toBe('sklep-12345');
});

it('allows the shop owner to edit the slug with validation and audit in the shop panel', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner] = openShop('5260250274', 'Sklep Warta');
    [$otherShop] = openShop('7740001454', 'Sklep Odra');
    $staff = staffOf($shop, $owner);

    $shop->forceFill([
        'address' => 'ul. Wodna 10, Poznań',
        'contact_email' => 'kontakt@warta.example',
        'contact_phone' => '61 123 45 67',
        'prohibited_species_declared_at' => now(),
    ])->save();

    // Pracownik nie może zmieniać danych firmy ani sluga
    expect(fn () => app(SaveShopCompanyProfile::class)->handle($staff, $shop, new ShopCompanyProfileData(
        address: 'ul. Wodna 10, Poznań',
        contactEmail: 'kontakt@warta.example',
        contactPhone: '61 123 45 67',
        declareProhibitedSpecies: true,
        slug: 'nowa-warta',
    )))->toThrow(AuthorizationException::class);

    // Odrzuca duplikat, same cyfry oraz niedozwolone znaki
    foreach ([$otherShop->slug, '12345', 'Zły Slug!', '-zly-slug'] as $invalidSlug) {
        expect(fn () => app(SaveShopCompanyProfile::class)->handle($owner, $shop, new ShopCompanyProfileData(
            address: 'ul. Wodna 10, Poznań',
            contactEmail: 'kontakt@warta.example',
            contactPhone: '61 123 45 67',
            declareProhibitedSpecies: true,
            slug: $invalidSlug,
        )))->toThrow(ValidationException::class);
    }

    // Poprawna edycja w panelu sklepu
    inShopPanel($shop, $owner);
    Livewire::test(CompanyProfile::class)
        ->fillForm([
            'slug' => 'warta-akwarystyka',
            'address' => 'ul. Wodna 10, Poznań',
            'contact_email' => 'kontakt@warta.example',
            'contact_phone' => '61 123 45 67',
            'declare_prohibited_species' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($shop->refresh()->slug)->toBe('warta-akwarystyka');
    $this->assertDatabaseHas('activity_log', [
        'subject_type' => Shop::class,
        'subject_id' => $shop->id,
        'causer_id' => $owner->id,
        'description' => 'shop company profile updated',
    ]);
});

it('renders /sklepy/{slug} with header, rating, locations, delivery, Omnibus card, shop-scoped listing and links from /sklep', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::ShopReviews, ['window_days' => 30, 'min_to_show' => 1, 'max_length' => 500]);

    [$shopA, $ownerA, $locA] = openShop('5260250274', 'Sklep Akwarystyczny Warta');
    $shopA->forceFill([
        'address' => 'ul. Rynek 1, 61-001 Poznań',
        'contact_email' => 'sklep@warta.example',
        'contact_phone' => '61 555 44 33',
    ])->save();

    $locA = app(SaveLocation::class)->handle($ownerA, $shopA, new LocationData(
        name: 'Salon Główny',
        address: 'Rynek 1',
        city: 'Poznań',
        phone: '61 555 44 33',
        openingHours: 'Pn-Pt 10:00-18:00',
        active: true,
        latitude: 52.4064,
        longitude: 16.9252,
        deliveryEnabled: true,
        deliveryRadiusKm: 25,
        deliveryFeeGrosze: 1500,
        deliveryFreeFromGrosze: 15000,
        shippingMethods: [
            new ShippingMethodData(name: 'Kurier DPD', feeGrosze: 1990, freeFromGrosze: 20000, active: true),
        ],
        postalCode: '61-001',
    ), $locA);

    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Inny Sklep Bałtyk');

    $faunaId = app(Catalog::class)->snapshot(Area::Fauna)[0]->id;
    $careId = app(Catalog::class)->snapshot(Area::Care)[0]->id;
    $faunaName = app(Catalog::class)->labels(Area::Fauna, [$faunaId])[$faunaId];
    $careName = app(Catalog::class)->labels(Area::Care, [$careId])[$careId];
    $otherFaunaId = app(Catalog::class)->snapshot(Area::Fauna)[1]->id;
    $otherFaunaName = app(Catalog::class)->labels(Area::Fauna, [$otherFaunaId])[$otherFaunaId];

    publicShopPublishOffer($ownerA, $shopA, $locA, Area::Fauna, $faunaId, 1800);
    publicShopPublishOffer($ownerA, $shopA, $locA, Area::Care, $careId, 4900, shippable: true);
    publicShopPublishOffer($ownerB, $shopB, $locB, Area::Fauna, $otherFaunaId, 2100);

    publicShopAddReview($shopA, $locA, 5, 'Świetna obsługa i zdrowe ryby.');

    // Link sklepu w kafelku na /sklep prowadzi na /sklepy/{slug}
    $shopUrl = route('shops.show', $shopA->slug);
    $this->get('/sklep')
        ->assertOk()
        ->assertSee('href="'.$shopUrl.'"', false);

    // Strona sklepu /sklepy/{slug} zawiera nagłówek, ocenę, placówki, dostawę, dane Omnibus oraz wyłącznie oferty tego sklepu
    $this->get($shopUrl)
        ->assertOk()
        ->assertSee('<h1 class="!mb-0 wrap-break-word">Sklep Akwarystyczny Warta</h1>', false)
        ->assertSee('Średnia ocena sklepu 5,0 z 5 (liczba opinii 1)')
        ->assertSee('href="'.route('shops.reviews.index', $shopA->slug).'"', false)
        ->assertSee('Salon Główny, Poznań')
        ->assertSee('Odbiór osobisty w placówce (Poznań)')
        ->assertSee("Dowóz lokalny do 25\u{00A0}km od Poznań")
        ->assertSee('Kurier DPD')
        ->assertSee("19,90\u{00A0}zł")
        ->assertSee('5260250274')
        ->assertSee('ul. Rynek 1, 61-001 Poznań')
        ->assertSee('sklep@warta.example')
        ->assertSee('Sprzedawca jest przedsiębiorcą.')
        ->assertSee($faunaName)
        ->assertSee($careName)
        ->assertDontSee($otherFaunaName)
        ->assertDontSee('Inny Sklep Bałtyk');

    // Filtry na stronie sklepu działają i ograniczają wyniki
    $this->get($shopUrl.'?obszar=care&wysylka=1&cena_od=40')
        ->assertOk()
        ->assertSee($careName)
        ->assertDontSee($faunaName)
        ->assertSee('Liczba ofert: 1');
});

it('serves /sklepy/{slug}/opinie and redirects 301 from /sklepy/{id} and /sklepy/{id}/opinie', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::ShopReviews, ['window_days' => 30, 'min_to_show' => 1, 'max_length' => 500]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Koral');
    $faunaId = app(Catalog::class)->snapshot(Area::Fauna)[0]->id;
    publicShopPublishOffer($owner, $shop, $location, Area::Fauna, $faunaId, 1500);
    publicShopAddReview($shop, $location, 4, 'Szybki odbiór na miejscu.');

    $shopUrl = route('shops.show', $shop->slug);
    $reviewsUrl = route('shops.reviews.index', $shop->slug);

    $this->get('/sklepy/'.$shop->id)
        ->assertStatus(301)
        ->assertRedirect($shopUrl);

    $this->get('/sklepy/'.$shop->id.'?obszar=fauna')
        ->assertStatus(301)
        ->assertRedirect($shopUrl.'?obszar=fauna');

    $this->get('/sklepy/'.$shop->id.'/opinie')
        ->assertStatus(301)
        ->assertRedirect($reviewsUrl);

    $this->get('/sklepy/'.$shop->id.'/opinie?page=2')
        ->assertStatus(301)
        ->assertRedirect($reviewsUrl.'?page=2');

    $this->get($reviewsUrl)
        ->assertOk()
        ->assertSee('Opinie o sklepie Sklep Koral')
        ->assertSee('Szybki odbiór na miejscu.')
        ->assertSee('href="'.$shopUrl.'"', false);
});

it('returns 404 for missing or preparation shops and 410 for suspended or ended shops', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Nieistniejące
    $this->get('/sklepy/nieistniejacy-sklep')->assertNotFound();
    $this->get('/sklepy/999999')->assertNotFound();
    $this->get('/sklepy/nieistniejacy-sklep/opinie')->assertNotFound();
    $this->get('/sklepy/999999/opinie')->assertNotFound();

    // W przygotowaniu -> 404
    [$prepShop] = openShop('5260250274', 'Sklep W Przygotowaniu');
    $this->get('/sklepy/'.$prepShop->slug)->assertNotFound();
    $this->get('/sklepy/'.$prepShop->id)->assertNotFound();
    $this->get('/sklepy/'.$prepShop->slug.'/opinie')->assertNotFound();
    $this->get('/sklepy/'.$prepShop->id.'/opinie')->assertNotFound();

    // Wstrzymany -> 410
    [$suspendedShop, $suspendedOwner, $suspendedLoc] = openShop('7740001454', 'Sklep Wstrzymany');
    $faunaId = app(Catalog::class)->snapshot(Area::Fauna)[0]->id;
    publicShopPublishOffer($suspendedOwner, $suspendedShop, $suspendedLoc, Area::Fauna, $faunaId, 1500);
    app(SuspendShop::class)->handle(User::factory()->admin()->create(), $suspendedShop, 'kontrola');

    $this->get('/sklepy/'.$suspendedShop->slug)->assertStatus(410)->assertSee('Ten sklep nie jest już dostępny');
    $this->get('/sklepy/'.$suspendedShop->id)->assertStatus(410);
    $this->get('/sklepy/'.$suspendedShop->slug.'/opinie')->assertStatus(410);
    $this->get('/sklepy/'.$suspendedShop->id.'/opinie')->assertStatus(410);

    // Zamknięty (Ended) -> 410
    [$endedShop, $endedOwner, $endedLoc] = openShop('5261040828', 'Sklep Zamknięty');
    publicShopPublishOffer($endedOwner, $endedShop, $endedLoc, Area::Fauna, $faunaId, 1500);
    $endedShop->forceFill(['state' => ShopState::Ended])->save();

    $this->get('/sklepy/'.$endedShop->slug)->assertStatus(410)->assertSee('Ten sklep nie jest już dostępny');
    $this->get('/sklepy/'.$endedShop->id)->assertStatus(410);
    $this->get('/sklepy/'.$endedShop->slug.'/opinie')->assertStatus(410);
    $this->get('/sklepy/'.$endedShop->id.'/opinie')->assertStatus(410);
});

it('outputs SEO metadata, canonical, noindex on filters and includes only active shops in sitemap.xml', function () {
    config()->set('seo.indexable', true);
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$activeShop, $activeOwner, $activeLoc] = openShop('5260250274', 'Sklep Aktywny SEO');
    [$prepShop] = openShop('7740001454', 'Sklep Przygotowanie SEO');
    [$suspendedShop, $suspendedOwner, $suspendedLoc] = openShop('5261040828', 'Sklep Zawieszony SEO');

    $faunaId = app(Catalog::class)->snapshot(Area::Fauna)[0]->id;
    publicShopPublishOffer($activeOwner, $activeShop, $activeLoc, Area::Fauna, $faunaId, 1500);
    publicShopPublishOffer($suspendedOwner, $suspendedShop, $suspendedLoc, Area::Fauna, $faunaId, 1500);
    app(SuspendShop::class)->handle(User::factory()->admin()->create(), $suspendedShop, 'kontrola');

    $shopUrl = route('shops.show', $activeShop->slug);

    // Strona bez filtrów: title, description, canonical, BreadcrumbList, bez noindex
    $this->get($shopUrl)
        ->assertOk()
        ->assertSee('<title>Sklep Aktywny SEO | Sklep akwarystyczny | Aikwarium</title>', false)
        ->assertSee('<meta name="description" content="', false)
        ->assertSee('<link rel="canonical" href="'.$shopUrl.'">', false)
        ->assertDontSee('noindex', false)
        ->assertSee('"@type":"BreadcrumbList"', false);

    // Paginacja bez filtrów: self-canonical z ?page=2
    $this->get($shopUrl.'?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.$shopUrl.'?page=2">', false)
        ->assertDontSee('noindex', false);

    // Filtry i sortowanie: noindex,follow bez canonical
    $this->get($shopUrl.'?obszar=fauna')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertDontSee('<link rel="canonical"', false);

    $this->get($shopUrl.'?sortuj=cena_rosnaco')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertDontSee('<link rel="canonical"', false);

    // Indeks mapy witryny wskazuje podmapę sklepów, a podmapa zawiera wyłącznie aktywny sklep i jego opinie
    $indexXml = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($indexXml)->toContain('<loc>'.route('sitemap.shops').'</loc>');

    $shopsXml = $this->get('/sitemap-shops.xml')->assertOk()->getContent();
    expect($shopsXml)->toContain('<loc>'.$shopUrl.'</loc>', '<loc>'.route('shops.reviews.index', $activeShop->slug).'</loc>')
        ->not->toContain('/sklepy/'.$prepShop->slug)
        ->not->toContain('/sklepy/'.$suspendedShop->slug);

    // Wyłączenie sekcji shops w ustawieniach ukrywa podmapę sklepów z indeksu mapy witryny
    shopSetting(SettingKey::SeoSitemapSections, [
        'static' => true,
        'pages' => true,
        'categories' => true,
        'promotions' => true,
        'shops' => false,
        'fauna' => true,
        'flora' => true,
        'equipment' => true,
        'care' => true,
        'decorations' => true,
    ]);

    $indexWithoutShops = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($indexWithoutShops)->not->toContain(route('sitemap.shops'));
    $this->get('/sitemap-shops.xml')->assertNotFound();
});
