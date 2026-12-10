<?php

use App\Domain\Advisor\Engine\DropEngine;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TankEngine;
use App\Domain\Advisor\Engine\TankProfile;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Advisor\FaunaPool;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\EndFeaturedOffer;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveFeaturedOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\SaveFeaturedOfferData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Domain\Shops\Models\FeaturedOfferState;
use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\Models\FeaturedSource;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Filament\Resources\FeaturedOffers\Pages\CreateFeaturedOffer;
use App\Filament\Resources\FeaturedOffers\Pages\EditFeaturedOffer;
use App\Filament\Resources\FeaturedOffers\Pages\ListFeaturedOffers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function spr6ImportCatalog(): void
{
    $result = app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    expect($result->status)->toBe('imported');
}

function spr6PublishOffer(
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

it('chooses nearby pickup radii and falls back to shipping', function () {
    spr6ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep okolica');
    $location->update(['city' => 'Kraków', 'latitude' => 50.0647, 'longitude' => 19.945]);
    spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001');
    app(SaveShippingMethod::class)->handle($owner, $shop, $location, new ShippingMethodData('Kurier', 1500, null, true, 0));
    spr6PublishOffer($owner, $shop, $location, Area::Care, 'CH0015', shippable: true);

    $this->withSession(['home_location' => ['lat' => 50.0647, 'lng' => 19.945, 'label' => 'Kraków']])
        ->get('/')->assertOk()->assertSee('Odbiór osobisty do 10 km')->assertSee('0 km');
    $this->withSession(['home_location' => ['lat' => 50.25, 'lng' => 19.945, 'label' => 'Okolica']])
        ->get('/')->assertOk()->assertSee('Odbiór osobisty do 30 km');
    $this->withSession(['home_location' => ['lat' => 52.23, 'lng' => 21.01, 'label' => 'Warszawa']])
        ->get('/')->assertOk()->assertSee('W Twojej okolicy brak ofert, oto oferty z wysyłką')->assertSee('Algae Wafers');
    $this->actingAs(User::factory()->create(['city' => 'Kraków']))->withSession(['home_location' => null])
        ->get('/')->assertOk()->assertSee('Twoja okolica: Kraków')->assertSee('Odbiór osobisty do 10 km');
});

it('shows no featured blocks when there are no active featured offers', function () {
    spr6ImportCatalog();

    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-featured-offers', false);

    $this->get('/sklep')
        ->assertOk()
        ->assertDontSee('data-featured-offers', false);

    $this->get('/katalog/fauna/FN0001')
        ->assertOk()
        ->assertDontSee('data-featured-offers', false);
});

it('splits featured offers into delivery and nearby groups on home page, respects expiration and links to /zasady-plasowania', function () {
    spr6ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Sklep 1 w Krakowie: oferta wysyłalna kurierem (grupa 1: Z dostawą do Ciebie)
    [$shopKrakow, $owner1, $locKrakow] = openShop(nip: '5260250274', name: 'Sklep Kurierski Kraków');
    $locKrakow = app(SaveLocation::class)->handle($owner1, $shopKrakow, new LocationData(
        name: 'Krakowska',
        address: 'Floriańska 5',
        city: 'Kraków',
        latitude: 50.06465,
        longitude: 19.94498,
        postalCode: '31-019',
    ), $locKrakow);
    app(SaveShippingMethod::class)->handle(
        $owner1,
        $shopKrakow,
        $locKrakow,
        new ShippingMethodData('Kurier DPD', 1500, 15000, true, 0),
    );
    $shippableOffer = spr6PublishOffer($owner1, $shopKrakow, $locKrakow, Area::Care, 'CH0015', 3200, shippable: true);

    // Sklep 2 w Poznaniu: oferta niewysyłalna (Fauna) bez dowozu (grupa 2: Ze sklepów w okolicy dla użytkownika z Poznania)
    [$shopPoznan, $owner2, $locPoznan] = openShop(nip: '5261040828', name: 'Sklep Lokalny Poznań');
    $localPoznanOffer = spr6PublishOffer($owner2, $shopPoznan, $locPoznan, Area::Fauna, 'FN0001', 1500);

    // Sklep 3 w Gdańsku: oferta niewysyłalna poza okolicą Poznania (widoczna dla gościa, ukryta dla użytkownika z Poznania)
    [$shopGdansk, $owner3, $locGdansk] = openShop(nip: '7740001454', name: 'Sklep Pomorski Gdańsk');
    $locGdansk = app(SaveLocation::class)->handle($owner3, $shopGdansk, new LocationData(
        name: 'Gdańska',
        address: 'Długa 10',
        city: 'Gdańsk',
        latitude: 54.352025,
        longitude: 18.646638,
        postalCode: '80-827',
    ), $locGdansk);
    $farOffer = spr6PublishOffer($owner3, $shopGdansk, $locGdansk, Area::Fauna, 'FN0011', 1800);

    // Sklep 4 pod Poznaniem (Swarzędz): oferta niewysyłalna z dowozem do Poznania (grupa 1 dla użytkownika z Poznania)
    DeliveryLocality::query()->create([
        'name' => 'Poznań',
        'commune' => 'Poznań',
        'voivodeship' => 'wielkopolskie',
        'latitude' => 52.406374,
        'longitude' => 16.925168,
    ]);
    [$shopSwarzedz, $owner4, $locSwarzedz] = openShop(nip: '5252344078', name: 'Sklep Dowozowy Swarzędz');
    $locSwarzedz = app(SaveLocation::class)->handle($owner4, $shopSwarzedz, new LocationData(
        name: 'Swarzędz',
        address: 'Poznańska 1',
        city: 'Swarzędz',
        latitude: 52.4119,
        longitude: 17.0772,
        deliveryEnabled: true,
        deliveryRadiusKm: 25,
        deliveryFeeGrosze: 1000,
        postalCode: '62-020',
    ), $locSwarzedz);
    $deliveryOffer = spr6PublishOffer($owner4, $shopSwarzedz, $locSwarzedz, Area::Fauna, 'FN0004', 2100);

    $admin = User::factory()->admin()->create();
    $saveFeatured = app(SaveFeaturedOffer::class);

    foreach ([$shippableOffer, $localPoznanOffer, $farOffer, $deliveryOffer] as $offer) {
        $saveFeatured->handle($admin, new SaveFeaturedOfferData(
            offerId: $offer->id,
            placement: FeaturedPlacement::All,
            startsAt: now()->subHour(),
            endsAt: now()->addDays(5),
            priority: 10,
            state: FeaturedOfferState::Active,
            reason: 'Wyróżnienie w pilocie strony głównej',
        ));
    }

    // Zalogowany użytkownik z Poznania widzi obie grupy i rozdział zgodny z dostawą/okolicą
    $buyerPoznan = User::factory()->create(['city' => 'Poznań']);
    $response = $this->actingAs($buyerPoznan)->get('/')
        ->assertOk()
        ->assertSee('data-featured-offers', false)
        ->assertSee('Promowane')
        ->assertSee('Dlaczego to widzę?')
        ->assertSee(route('page', 'zasady-plasowania'), false)
        ->assertSee('Z dostawą do Ciebie')
        ->assertSee('Ze sklepów w okolicy');

    $html = (string) $response->getContent();
    $deliverySectionPos = strpos($html, 'data-featured-group="delivery"');
    $nearbySectionPos = strpos($html, 'data-featured-group="nearby"');
    expect($deliverySectionPos)->not->toBeFalse();
    expect($nearbySectionPos)->not->toBeFalse();

    $deliveryChunk = substr($html, (int) $deliverySectionPos, (int) $nearbySectionPos - (int) $deliverySectionPos);
    $nearbyChunk = substr($html, (int) $nearbySectionPos, strpos($html, '</section>', (int) $nearbySectionPos) - (int) $nearbySectionPos);

    // Grupa 1: oferta kurierska (Algae Wafers) + oferta z dowozem do Poznania (Platka)
    expect($deliveryChunk)->toContain('Algae Wafers')
        ->toContain('Zmienniak Plamisty / Platka')
        ->not->toContain('Gupik Pawie Oczko');

    // Grupa 2: oferta niewysyłalna z Poznania (Gupik), bez odległej z Gdańska (Neon Innesa)
    expect($nearbyChunk)->toContain('Gupik Pawie Oczko')
        ->not->toContain('Neon Innesa');

    // Gość (bez miasta) widzi wysyłalną w grupie 1 i wszystkie niewysyłalne (cała Polska) w grupie 2
    auth()->logout();
    $this->get('/')
        ->assertOk()
        ->assertSee('Algae Wafers')
        ->assertSee('Gupik Pawie Oczko')
        ->assertSee('Neon Innesa');

    // Strona /zasady-plasowania działa i wyjaśnia zasady
    $this->get('/zasady-plasowania')
        ->assertOk()
        ->assertSee('Zasady plasowania i ofert promowanych')
        ->assertSee('Promowane');

    // Po wygaśnięciu okresu promowania blok znika
    $this->travel(6)->days();
    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-featured-offers', false);
});

it('shows featured offers on first page of /sklep without filters and hides them on page 2 or with filters', function () {
    spr6ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::ListingConfig, ['per_page' => 24, 'shop_per_page' => 1, 'similar_limit' => 4, 'complementary_limit' => 4, 'recent_views_limit' => 10]);

    [$shop, $owner, $location] = openShop(name: 'Sklep Ryby');
    $featuredOffer = spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);
    spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0004', 1700);

    $admin = User::factory()->admin()->create();
    app(SaveFeaturedOffer::class)->handle($admin, new SaveFeaturedOfferData(
        offerId: $featuredOffer->id,
        placement: FeaturedPlacement::Category,
        startsAt: now()->subHour(),
        endsAt: now()->addDays(5),
        priority: 5,
        reason: 'Promowanie działu ryby',
    ));

    $this->get('/sklep/ryby')
        ->assertOk()
        ->assertSee('data-featured-offers', false)
        ->assertSee('Promowane w dziale')
        ->assertSee('Dlaczego to widzę?');

    $this->get('/sklep/ryby?page=2')
        ->assertOk()
        ->assertDontSee('data-featured-offers', false);

    $this->get('/sklep/ryby?miasto=Poznań')
        ->assertOk()
        ->assertDontSee('data-featured-offers', false);
});

it('renders Similar, Complementary and Featured with Omnibus on /katalog/{area}/{id} without affecting Advisor rankings', function () {
    spr6ImportCatalog();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop(name: 'Sklep Kompleksowy');

    // Oferty dla: podobnej ryby (FN0009), uzupełniającego pokarmu (CH0015), filtra (SP0014), grzałki (SP0107), rośliny (FL0001)
    spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0009', 1900);
    spr6PublishOffer($owner, $shop, $location, Area::Care, 'CH0015', 3100);
    spr6PublishOffer($owner, $shop, $location, Area::Equipment, 'SP0014', 24900);
    spr6PublishOffer($owner, $shop, $location, Area::Equipment, 'SP0107', 18900);
    spr6PublishOffer($owner, $shop, $location, Area::Flora, 'FL0001', 1200);

    // Oferta promowana w obszarze Fauna z jednoczesną obniżką ceny (Omnibus)
    $promoFeatured = spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0011', 2500);
    $promoFeatured->forceFill(['created_at' => now()->subDays(3)])->save();
    app(SetOfferPromotion::class)->handle($owner, $promoFeatured, 1990, now()->addMinute(), now()->addDays(5));
    $this->travel(2)->minutes();

    // Wynik silników Doradcy PRZED dodaniem wyróżnienia Promowane
    $records = app(FaunaPool::class)->records();
    $profile = new TankProfile(TankBand::Small, null, TemperatureBand::Warm, PhBand::Neutral, 'Ogólne / Towarzyskie');
    $tankBefore = array_map(fn ($r) => $r->record->id, (new TankEngine)->rank($records, $profile)->matches);
    $dropBefore = array_map(fn ($r) => $r->record->id, (new DropEngine)->rank($records, $profile)->matches);

    $admin = User::factory()->admin()->create();
    app(SaveFeaturedOffer::class)->handle($admin, new SaveFeaturedOfferData(
        offerId: $promoFeatured->id,
        placement: FeaturedPlacement::Product,
        startsAt: now()->subHour(),
        endsAt: now()->addDays(5),
        priority: 99,
        reason: 'Promowanie w obszarze Fauna z obniżką ceny',
    ));

    // Ranking Doradcy po dodaniu wyróżnienia pozostaje niezmieniony
    $tankAfter = array_map(fn ($r) => $r->record->id, (new TankEngine)->rank(app(FaunaPool::class)->records(), $profile)->matches);
    $dropAfter = array_map(fn ($r) => $r->record->id, (new DropEngine)->rank(app(FaunaPool::class)->records(), $profile)->matches);
    expect($tankAfter)->toBe($tankBefore);
    expect($dropAfter)->toBe($dropBefore);

    $buyer = aquarist();
    $this->actingAs($buyer)->get('/katalog/fauna/FN0008')
        ->assertOk()
        ->assertSee('data-recommendation-section="similar"', false)
        ->assertSee('Podobne')
        ->assertSee('Żyworódka Czarnopręga')
        ->assertSee('data-recommendation-section="complementary"', false)
        ->assertSee('Przyda się')
        ->assertSee('Algae Wafers')
        ->assertSee('Dlaczego?')
        ->assertSee('data-featured-offers', false)
        ->assertSee('Promowane w obszarze Fauna')
        ->assertSee('Neon Innesa')
        ->assertSee('offer-card-badge-featured', false)
        ->assertSee('offer-card-badge-promo', false)
        ->assertSee('Najniższa cena', false)
        ->assertSee('19,90', false)
        ->assertSee('Dlaczego to widzę?');

    // Dla sprzętu bez reguł uzupełniających sekcja „Przyda się” jest pomijana
    $this->actingAs($buyer)->get('/katalog/equipment/SP0014')
        ->assertOk()
        ->assertSee('data-recommendation-section="similar"', false)
        ->assertDontSee('data-recommendation-section="complementary"', false);
});

it('enforces Policy, settings limits, Filament FeaturedOfferResource CRUD and audit log', function () {
    spr6ImportCatalog();
    shopSetting(SettingKey::AdminTwoFactorRequired, false);
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::ShopFeatured, [
        'home_limit' => 8,
        'category_limit' => 3,
        'product_limit' => 4,
        'nearby_radius_km' => 30,
        'max_days' => 10,
        'max_per_shop' => 1,
        'paid_enabled' => false,
        'daily_price_grosze' => 0,
    ]);

    [$shop, $owner, $location] = openShop(name: 'Sklep Audyt');
    $offer1 = spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);
    $offer2 = spr6PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0004', 1800);

    $regularUser = aquarist();
    $admin = User::factory()->admin()->create();
    $saveAction = app(SaveFeaturedOffer::class);

    // Policy: zwykły użytkownik nie może nadać promowania
    expect(fn () => $saveAction->handle($regularUser, new SaveFeaturedOfferData(
        offerId: $offer1->id,
        placement: FeaturedPlacement::All,
        startsAt: now(),
        endsAt: now()->addDays(3),
        reason: 'Próba bez uprawnień',
    )))->toThrow(AuthorizationException::class);

    // Walidacja: przekroczenie max_days z ustawienia
    expect(fn () => $saveAction->handle($admin, new SaveFeaturedOfferData(
        offerId: $offer1->id,
        placement: FeaturedPlacement::All,
        startsAt: now(),
        endsAt: now()->addDays(11),
        reason: 'Za długi okres',
    )))->toThrow(ValidationException::class);

    // Walidacja: źródło Paid zablokowane przy paid_enabled = false
    expect(fn () => $saveAction->handle($admin, new SaveFeaturedOfferData(
        offerId: $offer1->id,
        placement: FeaturedPlacement::All,
        startsAt: now(),
        endsAt: now()->addDays(3),
        reason: 'Płatny pakiet',
        source: FeaturedSource::Paid,
    )))->toThrow(ValidationException::class);

    // Panel Filament: lista, tworzenie i edycja
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');
    Filament::bootCurrentPanel();

    Livewire::test(ListFeaturedOffers::class)->assertOk();

    Livewire::test(CreateFeaturedOffer::class)
        ->fillForm([
            'offer_id' => $offer1->id,
            'placement' => FeaturedPlacement::Home->value,
            'state' => FeaturedOfferState::Active->value,
            'starts_at' => now()->subHour()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addDays(5)->format('Y-m-d H:i:s'),
            'priority' => 25,
            'reason' => 'Wyróżnienie testowe z panelu admina',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = FeaturedOffer::query()->where('offer_id', $offer1->id)->first();
    expect($created)->not->toBeNull();
    expect($created?->created_by)->toBe($admin->id);
    expect($created?->priority)->toBe(25);

    // Limit max_per_shop = 1 blokuje drugą aktywną ofertę promowaną tego sklepu
    expect(fn () => $saveAction->handle($admin, new SaveFeaturedOfferData(
        offerId: $offer2->id,
        placement: FeaturedPlacement::Home,
        startsAt: now(),
        endsAt: now()->addDays(3),
        reason: 'Przekroczenie limitu sklepu',
    )))->toThrow(ValidationException::class);

    // Edycja w panelu Filament
    Livewire::test(EditFeaturedOffer::class, ['record' => $created->getRouteKey()])
        ->fillForm([
            'priority' => 40,
            'reason' => 'Podniesienie priorytetu w audycie',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($created->refresh()->priority)->toBe(40);

    // Zakończenie promowania z powodem
    app(EndFeaturedOffer::class)->handle($admin, $created, 'Koniec kampanii pilotażowej');
    expect($created->refresh()->state)->toBe(FeaturedOfferState::Ended);

    $events = DB::table('activity_log')
        ->where('log_name', 'shop_featured_offers')
        ->where('causer_id', $admin->id)
        ->pluck('event')
        ->all();

    expect($events)->toContain('created', 'updated', 'ended');
});
