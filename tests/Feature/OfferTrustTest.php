<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Actions\SaveShopCompanyProfile;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Pages\CompanyProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

function start2PublishOffer(
    User $actor,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze = 2500,
    int $qty = 5,
    ?bool $shippable = null,
): Offer {
    $draft = app(SaveOffer::class)->handle($actor, $shop, new OfferData(
        locationId: $location->id,
        area: $area,
        legacyId: $legacyId,
        variant: '',
        priceGrosze: $priceGrosze,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: $qty,
        shippable: $shippable,
        updateShippable: $shippable !== null,
    ));

    return app(PublishOffer::class)->handle($actor, $draft);
}

it('uses shop own photo first, falls back to publicly visible KB photo with caption, and renders placeholder when neither is available', function (): void {
    $import = app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    expect($import->status)->toBe('imported');

    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shopWithPhoto, $ownerA, $locA] = openShop(nip: '5260250274', name: 'Sklep Z Własnym Zdjęciem');
    [$shopFallback, $ownerB, $locB] = openShop(nip: '7740001454', name: 'Sklep Bez Własnego Zdjęcia');

    $faunaRecord = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0001')->firstOrFail();
    // Zweryfikowane zdjęcie z bazy wiedzy (gatunek)
    Photo::query()->create([
        'record_id' => $faunaRecord->id,
        'url' => '/storage/kb/fn0001-kb.jpg',
        'author' => 'Redakcja KB',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);
    // Zatwierdzone własne zdjęcie sklepu A dla tego samego gatunku
    Photo::query()->create([
        'record_id' => $faunaRecord->id,
        'url' => '/storage/kb/fn0001-shop-a.jpg',
        'author' => $shopWithPhoto->name,
        'licence' => 'Zgoda sklepu',
        'verified' => false,
        'is_test' => false,
        'shop_id' => $shopWithPhoto->id,
        'shop_name' => $shopWithPhoto->name,
        'shop_status' => ShopPhotoStatus::Approved,
    ]);

    $careRecord = Record::query()->where('area', Area::Care->value)->where('legacy_id', 'CH0015')->firstOrFail();
    // Zweryfikowane zdjęcie produktu z bazy wiedzy
    Photo::query()->create([
        'record_id' => $careRecord->id,
        'url' => '/storage/kb/ch0015-kb.jpg',
        'author' => 'Redakcja KB',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    $equipRecord = Record::query()->where('area', Area::Equipment->value)->where('legacy_id', 'SP0014')->firstOrFail();
    // Niezweryfikowane zdjęcie (niedopuszczone do publikacji) nie może trafić jako fallback
    Photo::query()->create([
        'record_id' => $equipRecord->id,
        'url' => '/storage/kb/sp0014-unverified.jpg',
        'author' => 'Nieznany',
        'verified' => false,
        'is_test' => false,
    ]);

    $offerOwnPhoto = start2PublishOffer($ownerA, $shopWithPhoto, $locA, Area::Fauna, 'FN0001', 1500);
    $offerKbSpecies = start2PublishOffer($ownerB, $shopFallback, $locB, Area::Fauna, 'FN0001', 1600);
    $offerKbProduct = start2PublishOffer($ownerB, $shopFallback, $locB, Area::Care, 'CH0015', 3200);
    $offerUnverified = start2PublishOffer($ownerB, $shopFallback, $locB, Area::Equipment, 'SP0014', 19900);
    $offerNoPhoto = start2PublishOffer($ownerB, $shopFallback, $locB, Area::Fauna, 'FN0011', 1800);

    $catalog = app(Catalog::class);
    $fn0001Name = $catalog->labels(Area::Fauna, ['FN0001'])['FN0001'];
    $ch0015Name = $catalog->labels(Area::Care, ['CH0015'])['CH0015'];
    $sp0014Name = $catalog->labels(Area::Equipment, ['SP0014'])['SP0014'];
    $fn0011Name = $catalog->labels(Area::Fauna, ['FN0011'])['FN0011'];

    // Strona oferty: własne zdjęcie sklepu bez podpisu poglądowego
    $this->get(route('offers.show', [$offerOwnPhoto->id, PublicOffer::slugFor($fn0001Name)]))
        ->assertOk()
        ->assertSee('/storage/kb/fn0001-shop-a.jpg', false)
        ->assertDontSee('Zdjęcie poglądowe gatunku');

    // Strona oferty: fallback do zdjęcia gatunku z bazy wiedzy z podpisem
    $this->get(route('offers.show', [$offerKbSpecies->id, PublicOffer::slugFor($fn0001Name)]))
        ->assertOk()
        ->assertSee('/storage/kb/fn0001-kb.jpg', false)
        ->assertSee('Zdjęcie poglądowe gatunku')
        ->assertSee('Autor zdjęcia: Redakcja KB');

    // Strona oferty: fallback do zdjęcia produktu z bazy wiedzy z podpisem
    $this->get(route('offers.show', [$offerKbProduct->id, PublicOffer::slugFor($ch0015Name)]))
        ->assertOk()
        ->assertSee('/storage/kb/ch0015-kb.jpg', false)
        ->assertSee('Zdjęcie poglądowe produktu');

    // Strona oferty: niezweryfikowane zdjęcie z bazy jest pomijane (placeholder w głównym <figure>)
    $unverifiedHtml = (string) $this->get(route('offers.show', [$offerUnverified->id, PublicOffer::slugFor($sp0014Name)]))
        ->assertOk()
        ->assertDontSee('/storage/kb/sp0014-unverified.jpg', false)
        ->getContent();
    preg_match('/<figure[^>]*>.*?<\/figure>/s', $unverifiedHtml, $unverifiedFigure);
    expect($unverifiedFigure[0] ?? '')->toContain('Zdjęcie w przygotowaniu')
        ->not->toContain('Zdjęcie poglądowe produktu')
        ->not->toContain('data-offer-photo-caption');

    // Strona oferty: brak obu zdjęć daje placeholder w głównym <figure>
    $noPhotoHtml = (string) $this->get(route('offers.show', [$offerNoPhoto->id, PublicOffer::slugFor($fn0011Name)]))
        ->assertOk()
        ->getContent();
    preg_match('/<figure[^>]*>.*?<\/figure>/s', $noPhotoHtml, $noPhotoFigure);
    expect($noPhotoFigure[0] ?? '')->toContain('Zdjęcie w przygotowaniu')
        ->not->toContain('Zdjęcie poglądowe gatunku')
        ->not->toContain('data-offer-photo-caption');

    // Listing /sklep: własne zdjęcie na karcie A, fallback z podpisem na kartach B, placeholder dla niezweryfikowanego
    $shopHtml = (string) $this->get('/sklep')
        ->assertOk()
        ->assertSee('/storage/kb/fn0001-shop-a.jpg', false)
        ->assertSee('/storage/kb/fn0001-kb.jpg', false)
        ->assertSee('/storage/kb/ch0015-kb.jpg', false)
        ->assertSee('Zdjęcie poglądowe gatunku')
        ->assertSee('Zdjęcie poglądowe produktu')
        ->assertDontSee('/storage/kb/sp0014-unverified.jpg', false)
        ->getContent();

    preg_match('/<li[^>]*data-offer-id="'.$offerOwnPhoto->id.'"[^>]*>.*?<\/li>/s', $shopHtml, $ownCard);
    preg_match('/<li[^>]*data-offer-id="'.$offerKbSpecies->id.'"[^>]*>.*?<\/li>/s', $shopHtml, $fallbackCard);
    preg_match('/<li[^>]*data-offer-id="'.$offerNoPhoto->id.'"[^>]*>.*?<\/li>/s', $shopHtml, $emptyCard);

    expect($ownCard[0] ?? '')->toContain('/storage/kb/fn0001-shop-a.jpg')
        ->not->toContain('Zdjęcie poglądowe gatunku')
        ->and($fallbackCard[0] ?? '')->toContain('/storage/kb/fn0001-kb.jpg', 'Zdjęcie poglądowe gatunku')
        ->and($emptyCard[0] ?? '')->toContain('data-offer-placeholder')
        ->not->toContain('data-offer-photo-caption');

    // Pozostałe listingi: /sklepy/{slug}, /szukaj oraz /
    $this->get(route('shops.show', $shopFallback->slug))
        ->assertOk()
        ->assertSee('Zdjęcie poglądowe gatunku')
        ->assertSee('Zdjęcie poglądowe produktu');

    $this->get('/szukaj?q=Gupik')
        ->assertOk()
        ->assertSee('Zdjęcie poglądowe gatunku');

    $this->get('/')
        ->assertOk()
        ->assertSee('Zdjęcie poglądowe gatunku');
});

it('calculates and displays lowest available delivery cost on offer cards and offer page', function (): void {
    $import = app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    expect($import->status)->toBe('imported');

    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Sklep z wysyłką (InPost 11,99 zł od 100 zł gratis, DPD 19,90 zł) i dowozem lokalnym (15,00 zł)
    [$shopMulti, $owner1, $locMulti] = openShop(nip: '5260250274', name: 'Sklep Z Dostawami');
    $locMulti = app(SaveLocation::class)->handle($owner1, $shopMulti, new LocationData(
        name: 'Salon Główny',
        address: 'Rynek 10',
        city: 'Poznań',
        postalCode: '61-772',
        latitude: 52.4064,
        longitude: 16.9252,
        deliveryEnabled: true,
        deliveryRadiusKm: 20,
        deliveryFeeGrosze: 1500,
        deliveryFreeFromGrosze: 20000,
    ), $locMulti);
    app(SaveShippingMethod::class)->handle($owner1, $shopMulti, $locMulti, new ShippingMethodData('InPost', 1199, 10000, true, 0));
    app(SaveShippingMethod::class)->handle($owner1, $shopMulti, $locMulti, new ShippingMethodData('Kurier DPD', 1990, 15000, true, 1));

    // Oferta wysyłalna poniżej progu darmowej wysyłki -> najtańsza metoda: InPost 11,99 zł
    $cheapShippable = start2PublishOffer($owner1, $shopMulti, $locMulti, Area::Care, 'CH0015', 3000, shippable: true);
    // Oferta wysyłalna powyżej progu 100 zł -> InPost gratis: 0,00 zł
    $freeThresholdShippable = start2PublishOffer($owner1, $shopMulti, $locMulti, Area::Care, 'CH0007', 12000, shippable: true);
    // Oferta fauny (niewysyłalna) -> tylko dowóz lokalny: 15,00 zł
    $localOnlyFauna = start2PublishOffer($owner1, $shopMulti, $locMulti, Area::Fauna, 'FN0001', 2500);

    // Sklep wyłącznie z odbiorem osobistym -> Odbiór osobisty bezpłatnie
    [$shopPickup, $owner2, $locPickup] = openShop(nip: '7740001454', name: 'Sklep Odbiór Osobisty');
    $pickupOffer = start2PublishOffer($owner2, $shopPickup, $locPickup, Area::Fauna, 'FN0011', 1800);

    $catalog = app(Catalog::class);
    $ch0015Name = $catalog->labels(Area::Care, ['CH0015'])['CH0015'];
    $ch0007Name = $catalog->labels(Area::Care, ['CH0007'])['CH0007'];
    $fn0001Name = $catalog->labels(Area::Fauna, ['FN0001'])['FN0001'];
    $fn0011Name = $catalog->labels(Area::Fauna, ['FN0011'])['FN0011'];

    // Listing /sklep: etykiety z nbsp i tabular-nums
    $this->get('/sklep')
        ->assertOk()
        ->assertSee("Dostawa od 11,99\u{00A0}zł")
        ->assertSee("Dostawa od 0,00\u{00A0}zł")
        ->assertSee("Dostawa od 15,00\u{00A0}zł")
        ->assertSee('Odbiór osobisty bezpłatnie')
        ->assertSee('offer-card-delivery-cost tabular-nums', false);

    // Strona każdej z ofert
    $this->get(route('offers.show', [$cheapShippable->id, PublicOffer::slugFor($ch0015Name)]))
        ->assertOk()
        ->assertSee("Dostawa od 11,99\u{00A0}zł")
        ->assertSee('data-offer-delivery-summary', false);

    $this->get(route('offers.show', [$freeThresholdShippable->id, PublicOffer::slugFor($ch0007Name)]))
        ->assertOk()
        ->assertSee("Dostawa od 0,00\u{00A0}zł");

    $this->get(route('offers.show', [$localOnlyFauna->id, PublicOffer::slugFor($fn0001Name)]))
        ->assertOk()
        ->assertSee("Dostawa od 15,00\u{00A0}zł");

    $this->get(route('offers.show', [$pickupOffer->id, PublicOffer::slugFor($fn0011Name)]))
        ->assertOk()
        ->assertSee('Odbiór osobisty bezpłatnie');

    // Brak danych o dostawie i odbiorze -> „brak danych”
    $missingDeliveryOffer = new PublicOffer(
        id: 999,
        area: Area::Care,
        legacyId: 'CH0015',
        variant: '',
        priceGrosze: 2500,
        freeQty: 5,
        validFrom: now()->subDay(),
        validTo: now()->addDays(10),
        shopId: $shopPickup->id,
        shopName: $shopPickup->name,
        locationId: $locPickup->id,
        locationName: '',
        locationAddress: '',
        locationCity: '',
        pickupAvailable: false,
    );

    expect($missingDeliveryOffer->deliveryFromLabel())->toBe('Dostawa: brak danych');
});

it('displays full seller company data and return policy on offer page and allows editing return policy in shop panel', function (): void {
    $import = app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    expect($import->status)->toBe('imported');

    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop(nip: '5260250274', name: 'Akwarystyka Bałtyk Sp. z o.o.');
    $staff = staffOf($shop, $owner);
    $shop->forceFill([
        'address' => 'ul. Morska 12, 81-001 Gdynia',
        'contact_email' => 'kontakt@baltyk.example',
        'contact_phone' => '58 555 44 33',
        'prohibited_species_declared_at' => now(),
        'return_policy' => null,
    ])->save();

    $faunaOffer = start2PublishOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);
    $faunaName = app(Catalog::class)->labels(Area::Fauna, ['FN0001'])['FN0001'];
    $offerUrl = route('offers.show', [$faunaOffer->id, PublicOffer::slugFor($faunaName)]);

    // Brak zapisanych zasad zwrotów: pełne dane firmy + 14 dni + komunikat i link do regulaminu serwisu
    $this->get($offerUrl)
        ->assertOk()
        ->assertSee('Akwarystyka Bałtyk Sp. z o.o.')
        ->assertSee('5260250274')
        ->assertSee('ul. Morska 12, 81-001 Gdynia')
        ->assertSee('kontakt@baltyk.example')
        ->assertSee('58 555 44 33')
        ->assertSee('14 dni')
        ->assertSee('Dla zwierząt żywych obowiązują poniższe zasady sklepu.')
        ->assertSee('Sklep nie podał zasad zwrotów.')
        ->assertSee('href="'.route('page', 'regulamin').'"', false);

    // Pracownik sklepu nie może edytować zasad zwrotów
    expect(fn () => app(SaveShopCompanyProfile::class)->handle($staff, $shop, new ShopCompanyProfileData(
        address: 'ul. Morska 12, 81-001 Gdynia',
        contactEmail: 'kontakt@baltyk.example',
        contactPhone: '58 555 44 33',
        declareProhibitedSpecies: true,
        returnPolicy: 'Nieautoryzowana zmiana',
        updateReturnPolicy: true,
    )))->toThrow(AuthorizationException::class);

    // Panel sklepu: domyślny wzór do edycji i zapis własnych zasad zwrotów
    inShopPanel($shop, $owner);
    Livewire::test(CompanyProfile::class)
        ->assertOk()
        ->assertSet('data.return_policy', Shop::DEFAULT_RETURN_POLICY)
        ->fillForm([
            'slug' => $shop->slug,
            'address' => 'ul. Morska 12, 81-001 Gdynia',
            'contact_email' => 'kontakt@baltyk.example',
            'contact_phone' => '58 555 44 33',
            'return_policy' => 'Zwrot sprzętu w ciągu 14 dni. Zwierzęta żywe są sprawdzane przy odbiorze i nie podlegają zwrotowi.',
            'declare_prohibited_species' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($shop->refresh()->return_policy)->toBe('Zwrot sprzętu w ciągu 14 dni. Zwierzęta żywe są sprawdzane przy odbiorze i nie podlegają zwrotowi.');

    // Strona oferty wyświetla zapisane zasady zwrotów sklepu
    $this->get($offerUrl)
        ->assertOk()
        ->assertSee('Zwrot sprzętu w ciągu 14 dni. Zwierzęta żywe są sprawdzane przy odbiorze i nie podlegają zwrotowi.')
        ->assertDontSee('Sklep nie podał zasad zwrotów.');

    // Wyczyszczenie pola w panelu przywraca komunikat o braku zasad zwrotów i link do regulaminu
    Livewire::test(CompanyProfile::class)
        ->fillForm([
            'slug' => $shop->slug,
            'address' => 'ul. Morska 12, 81-001 Gdynia',
            'contact_email' => 'kontakt@baltyk.example',
            'contact_phone' => '58 555 44 33',
            'return_policy' => '',
            'declare_prohibited_species' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($shop->refresh()->return_policy)->toBeNull();

    $this->get($offerUrl)
        ->assertOk()
        ->assertSee('Sklep nie podał zasad zwrotów.')
        ->assertSee('href="'.route('page', 'regulamin').'"', false);
});
