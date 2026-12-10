<?php

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Privacy\Data\ConsentChoice;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\LocationAddress;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Locations\LocationResource;
use App\Filament\Shop\Widgets\IncompletePickupLocationsAlert;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function lok1CreateBatch(): Batch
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

function lok1AddItem(Batch $batch, Area $area, string $legacyId, string $name, int $position = 1): Entry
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

function lok1PublishOffer(
    User $owner,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze = 2000,
    ?bool $shippable = null,
): Offer {
    $draft = app(SaveOffer::class)->handle($owner, $shop, new OfferData(
        locationId: $location->id,
        area: $area,
        legacyId: $legacyId,
        variant: '',
        priceGrosze: $priceGrosze,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: 5,
        shippable: $shippable,
        updateShippable: $shippable !== null,
    ));

    return app(PublishOffer::class)->handle($owner, $draft);
}

it('wymaga pełnego adresu i współrzędnych dla placówki z ofertami tylko do odbioru, ukrywa niepełne oferty i pokazuje alert w panelu', function (): void {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = lok1CreateBatch();
    lok1AddItem($batch, Area::Fauna, 'FN0001', 'Neon Innesa', 1);
    lok1AddItem($batch, Area::Equipment, 'SP0001', 'Filtr Kubełkowy', 2);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Odbiorowy');
    // Placówka niepełna (brak kodu pocztowego i współrzędnych)
    $location->forceFill([
        'address' => 'ul. Rynek',
        'postal_code' => null,
        'latitude' => null,
        'longitude' => null,
    ])->save();

    // Opublikowana oferta tylko do odbioru (Fauna) jest ukryta w publicznych listingach
    $pickupOffer = lok1PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);

    expect(app(PublicOffers::class)->search(new OfferFilter))->toBeEmpty();
    $this->get('/sklep')->assertOk()->assertDontSee('Neon Innesa');

    // Oferta z wysyłką z tej samej niepełnej placówki nadal jest widoczna
    app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 1500, null, true, 0),
    );
    lok1PublishOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 9900, shippable: true);

    $visibleIds = array_map(static fn ($o) => $o->id, app(PublicOffers::class)->search(new OfferFilter));
    expect($visibleIds)->not->toContain($pickupOffer->id)
        ->and($visibleIds)->toHaveCount(1);

    // Panel sklepu pokazuje alert z linkiem do uzupełnienia placówki
    inShopPanel($shop, $owner);
    expect(IncompletePickupLocationsAlert::canView())->toBeTrue();
    Livewire::test(IncompletePickupLocationsAlert::class)
        ->assertOk()
        ->assertSee('Ukryte oferty z odbiorem osobistym (1)')
        ->assertSee('Uzupełnij dane placówki')
        ->assertSee(LocationResource::getUrl('index', ['tenant' => $shop]), false);

    // SaveLocation odrzuca brak numeru budynku, kodu pocztowego lub współrzędnych przy ofercie tylko do odbioru
    expect(fn () => app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'ul. Rynek',
        city: 'Poznań',
        latitude: 52.4064,
        longitude: 16.9252,
        postalCode: '61-772',
    ), $location))->toThrow(ValidationException::class);

    expect(fn () => app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'ul. Rynek 1',
        city: 'Poznań',
        latitude: 52.4064,
        longitude: 16.9252,
        postalCode: null,
    ), $location))->toThrow(ValidationException::class);

    expect(fn () => app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'ul. Rynek 1',
        city: 'Poznań',
        latitude: null,
        longitude: null,
        postalCode: '61-772',
    ), $location))->toThrow(ValidationException::class);

    // Uzupełnienie pełnego adresu i współrzędnych (także przy hide_street_address=true) odblokowuje publikację
    app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'ul. Rynek 1',
        city: 'Poznań',
        latitude: 52.4064,
        longitude: 16.9252,
        hideStreetAddress: true,
        postalCode: '61-772',
    ), $location);

    expect(IncompletePickupLocationsAlert::canView())->toBeFalse();
    $this->get('/sklep')->assertOk()->assertSee('Neon Innesa');
    $this->get(route('shops.show', $shop->slug))->assertOk()->assertDontSee('ul. Rynek 1');
});

it('parsuje pole Współrzędne z przecinkiem lub spacją i odrzuca błędny format', function (): void {
    expect(LocationAddress::parseCoordinates('50.0614, 19.9366'))
        ->toBe(['latitude' => 50.0614, 'longitude' => 19.9366])
        ->and(LocationAddress::parseCoordinates('50.0614 19.9366'))
        ->toBe(['latitude' => 50.0614, 'longitude' => 19.9366])
        ->and(LocationAddress::parseCoordinates(''))
        ->toBeNull();

    $dto = LocationResource::data([
        'name' => 'Kraków',
        'address' => 'Floriańska 5',
        'postal_code' => '31-019',
        'city' => 'Kraków',
        'coordinates' => '50.0614, 19.9366',
        'active' => true,
    ]);
    expect($dto->latitude)->toBe(50.0614)
        ->and($dto->longitude)->toBe(19.9366)
        ->and($dto->postalCode)->toBe('31-019');

    expect(fn () => LocationAddress::parseCoordinates('niepoprawne'))
        ->toThrow(ValidationException::class);
    expect(fn () => LocationAddress::parseCoordinates('95.0, 19.9'))
        ->toThrow(ValidationException::class);
});

it('filtruje po promieniu (w środku, na granicy, poza), dopasowuje placówkę bez współrzędnych po mieście oraz sortuje Najbliżej z odległością na kafelku', function (): void {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = lok1CreateBatch();
    lok1AddItem($batch, Area::Fauna, 'FN0001', 'Skalar Centrum', 1);
    lok1AddItem($batch, Area::Fauna, 'FN0002', 'Skalar Granica', 2);
    lok1AddItem($batch, Area::Fauna, 'FN0003', 'Skalar Daleki', 3);
    lok1AddItem($batch, Area::Equipment, 'SP0001', 'Filtr Bez Współrzędnych', 4);

    // Punkt odniesienia: Kraków (50.0614, 19.9366)
    // 1. W środku: ~0 km (Kraków)
    [$shopCenter, $owner1, $locCenter] = openShop('5260250274', 'Sklep Centrum');
    $locCenter = app(SaveLocation::class)->handle($owner1, $shopCenter, new LocationData(
        name: 'Centrum',
        address: 'Floriańska 5',
        city: 'Kraków',
        latitude: 50.0614,
        longitude: 19.9366,
        postalCode: '31-019',
    ), $locCenter);
    lok1PublishOffer($owner1, $shopCenter, $locCenter, Area::Fauna, 'FN0001', 2000);

    // 2. Na granicy (~12 km od Krakowa, Wieliczka: 49.9873, 20.0648 -> ok. 12.3 km)
    [$shopBorder, $owner2, $locBorder] = openShop('5261040828', 'Sklep Wieliczka');
    $locBorder = app(SaveLocation::class)->handle($owner2, $shopBorder, new LocationData(
        name: 'Wieliczka',
        address: 'Dembowskiego 2',
        city: 'Wieliczka',
        latitude: 49.9873,
        longitude: 20.0648,
        postalCode: '32-020',
    ), $locBorder);
    lok1PublishOffer($owner2, $shopBorder, $locBorder, Area::Fauna, 'FN0002', 1800);

    // 3. Poza promieniem 25 km (Tarnów: 50.0121, 20.9858 -> ok. 75 km)
    [$shopFar, $owner3, $locFar] = openShop('7740001454', 'Sklep Tarnów');
    $locFar = app(SaveLocation::class)->handle($owner3, $shopFar, new LocationData(
        name: 'Tarnów',
        address: 'Wałowa 10',
        city: 'Tarnów',
        latitude: 50.0121,
        longitude: 20.9858,
        postalCode: '33-100',
    ), $locFar);
    lok1PublishOffer($owner3, $shopFar, $locFar, Area::Fauna, 'FN0003', 1500);

    // 4. Placówka bez współrzędnych w Krakowie (oferta wysyłalna)
    [$shopNoCoords, $owner4, $locNoCoords] = openShop('5252344078', 'Sklep Bez Koordynatów');
    $locNoCoords = app(SaveLocation::class)->handle($owner4, $shopNoCoords, new LocationData(
        name: 'Kraków Wysyłka',
        address: 'Długa 1',
        city: 'Kraków',
        latitude: null,
        longitude: null,
    ), $locNoCoords);
    app(SaveShippingMethod::class)->handle($owner4, $shopNoCoords, $locNoCoords, new ShippingMethodData('Kurier', 1500, null, true, 0));
    lok1PublishOffer($owner4, $shopNoCoords, $locNoCoords, Area::Equipment, 'SP0001', 9000, shippable: true);

    // Promień 10 km: tylko Kraków Centrum + placówka bez współrzędnych w Krakowie; Wieliczka (12 km) i Tarnów (75 km) poza promieniem
    $this->get('/sklep?miasto=Krak%C3%B3w&promien=10')
        ->assertOk()
        ->assertSee('Skalar Centrum')
        ->assertSee('Filtr Bez Współrzędnych')
        ->assertDontSee('Skalar Granica')
        ->assertDontSee('Skalar Daleki');

    // Promień 13 km: wchodzi Wieliczka (12 km) i widać odległość na kafelku oraz sortowanie „Najbliżej”
    $response = $this->get('/sklep?miasto=Krak%C3%B3w&promien=13&sortuj=najblizej')
        ->assertOk()
        ->assertSee('Skalar Centrum')
        ->assertSee('Skalar Granica')
        ->assertSee('Filtr Bez Współrzędnych')
        ->assertDontSee('Skalar Daleki')
        ->assertSee("12\u{00A0}km")
        ->assertSee('Najbliżej');

    $html = (string) $response->getContent();
    expect(strpos($html, 'Skalar Centrum'))->toBeLessThan(strpos($html, 'Skalar Granica'))
        ->and(strpos($html, 'Skalar Granica'))->toBeLessThan(strpos($html, 'Filtr Bez Współrzędnych'));

    // Dokładna weryfikacja granicy promienia w kontrakcie PublicOffers
    $inside = app(PublicOffers::class)->search(new OfferFilter(
        latitude: 50.0614,
        longitude: 19.9366,
        radiusKm: 13,
        sort: OfferSort::Nearest,
    ));
    expect(array_map(static fn ($o) => $o->legacyId, $inside))->toBe(['FN0001', 'FN0002']);

    $outside = app(PublicOffers::class)->search(new OfferFilter(
        latitude: 50.0614,
        longitude: 19.9366,
        radiusKm: 12,
        sort: OfferSort::Nearest,
    ));
    expect(array_map(static fn ($o) => $o->legacyId, $outside))->toBe(['FN0001']);
});

it('obsługuje sesję bez zgody, aikwarium_city po zgodzie, zaokrąglone współrzędne, Cała Polska, miasto spoza listy, pierwszeństwo URL i Zapisz jako moje miasto', function (): void {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::LocationRadii, ['options' => [10, 25, 50], 'default' => 25]);
    $batch = lok1CreateBatch();
    lok1AddItem($batch, Area::Fauna, 'FN0001', 'Neon Krakowski', 1);
    lok1AddItem($batch, Area::Fauna, 'FN0002', 'Neon Gdański', 2);

    [$shopKrk, $owner1, $locKrk] = openShop('5260250274', 'Sklep Kraków');
    $locKrk = app(SaveLocation::class)->handle($owner1, $shopKrk, new LocationData(
        name: 'Kraków',
        address: 'Floriańska 5',
        city: 'Kraków',
        latitude: 50.0614,
        longitude: 19.9366,
        postalCode: '31-019',
    ), $locKrk);
    lok1PublishOffer($owner1, $shopKrk, $locKrk, Area::Fauna, 'FN0001', 1500);

    [$shopGda, $owner2, $locGda] = openShop('5261040828', 'Sklep Gdańsk');
    $locGda = app(SaveLocation::class)->handle($owner2, $shopGda, new LocationData(
        name: 'Gdańsk',
        address: 'Długa 10',
        city: 'Gdańsk',
        latitude: 54.3520,
        longitude: 18.6466,
        postalCode: '80-827',
    ), $locGda);
    lok1PublishOffer($owner2, $shopGda, $locGda, Area::Fauna, 'FN0002', 1800);

    // 1. Zapis miasta w sesji BEZ zgody na ciasteczka nie tworzy aikwarium_city
    $resNoConsent = $this->postJson('/okolica', ['city' => 'Kraków', 'radius' => 25])
        ->assertOk()
        ->assertJsonPath('ok', true);
    $resNoConsent->assertCookieMissing(ConsentState::CITY_COOKIE);

    // Wybór z sesji działa w /sklep
    $this->get('/sklep')
        ->assertOk()
        ->assertSee('Twoja okolica: Kraków, 25 km')
        ->assertSee('Neon Krakowski')
        ->assertDontSee('Neon Gdański');

    // Pierwszeństwo parametrów zapytania nad sesją
    $this->get('/sklep?miasto=Gda%C5%84sk&promien=10')
        ->assertOk()
        ->assertSee('Twoja okolica: Gdańsk, 10 km')
        ->assertSee('Neon Gdański')
        ->assertDontSee('Neon Krakowski');

    // 2. Współrzędne z przeglądarki są zaokrąglane do 2 miejsc i nie tworzą ciasteczka ani wpisu w bazie
    $consentCookie = (new ConsentChoice(app(ConsentState::class)->currentVersion(), true, false))->toCookieValue();
    $resCoords = $this->withCredentials()
        ->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->postJson('/okolica', ['lat' => 50.06149, 'lng' => 19.93661, 'radius' => 25])
        ->assertOk()
        ->assertJsonPath('location.lat', 50.06)
        ->assertJsonPath('location.lng', 19.94)
        ->assertJsonPath('location.label', 'Twoja lokalizacja');
    $resCoords->assertCookieMissing(ConsentState::CITY_COOKIE);

    // 3. Zapis miasta po zgodzie na personalizację tworzy aikwarium_city
    $resConsent = $this->withCredentials()
        ->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->postJson('/okolica', ['city' => 'Gdańsk', 'radius' => 25])
        ->assertOk();
    $resConsent->assertCookie(ConsentState::CITY_COOKIE, 'Gdańsk');

    // 4. „Cała Polska” czyści wybór w sesji i ciasteczku
    $this->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::CITY_COOKIE, 'Gdańsk')
        ->post('/okolica', ['clear' => '1', 'return_to' => '/sklep'])
        ->assertRedirect('/sklep');

    $this->get('/sklep')
        ->assertOk()
        ->assertSee('Wybierz okolicę')
        ->assertSee('Neon Krakowski')
        ->assertSee('Neon Gdański');

    // 5. Miasto spoza listy: komunikat w JSON i w GET
    $this->postJson('/okolica', ['city' => 'Nieznanowo'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Nie znamy tej miejscowości. Użyj lokalizacji albo wybierz najbliższe miasto z listy.');

    $this->get('/sklep?miasto=Nieznanowo')
        ->assertOk()
        ->assertSee('Nie znamy tej miejscowości. Użyj lokalizacji albo wybierz najbliższe miasto z listy.');

    // 6. Zalogowany użytkownik dostaje domyślną okolicę z user->city, gdy jest na liście; przy innym wyborze widzi „Zapisz jako moje miasto”
    $user = User::factory()->create(['city' => 'Kraków']);
    $this->flushSession();
    $this->defaultCookies = []; // ciasteczka z kroków 2-4 nie mogą wyprzedzać user->city
    $this->actingAs($user)
        ->get('/sklep')
        ->assertOk()
        ->assertSee('Twoja okolica: Kraków, 25 km')
        ->assertSee('Neon Krakowski')
        ->assertDontSee('Zapisz jako moje miasto');

    $this->actingAs($user)
        ->get('/sklep?miasto=Gda%C5%84sk')
        ->assertOk()
        ->assertSee('Zapisz jako moje miasto');

    $this->actingAs($user)
        ->post(route('account.city'), ['city' => 'Gdańsk'])
        ->assertRedirect();

    expect($user->refresh()->city)->toBe('Gdańsk');
});
