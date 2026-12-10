<?php

use App\Domain\Aquarium\Actions\CreateTank;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\SaveRecordSpec;
use App\Domain\KnowledgeBase\Actions\VerifyRecordSpec;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\EanNumber;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function api5MobileToken(User $user, string $device = 'Telefon skanera'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

function api5VerifiedCareSpec(
    string $legacyId,
    ?string $ean,
    array $attributes,
    string $quote = 'Dawkowanie: 5 ml na 200 l wody raz w tygodniu.',
    string $sourceRef = 'Seachem Prime: karta produktu',
    bool $verify = true,
): void {
    $admin = User::factory()->admin()->create();
    $record = Record::query()
        ->where('area', Area::Care->value)
        ->where('legacy_id', $legacyId)
        ->firstOrFail();

    $spec = app(SaveRecordSpec::class)->handle($admin, new SaveRecordSpecData(
        recordId: $record->id,
        sourceKind: SpecSourceKind::ManufacturerLabel,
        sourceRef: $sourceRef,
        evidenceQuote: $quote,
        ean: $ean,
        attributes: $attributes,
    ));

    if ($verify) {
        app(VerifyRecordSpec::class)->handle($admin, $spec);
    }
}

it('allows guests to scan known barcodes with rate limiting and blocks supplies endpoints', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    api5VerifiedCareSpec('CH0048', '4004218294561', [
        'dose_amount' => 5,
        'unit' => 'ml',
        'dose_per_liters' => 200,
        'interval_days' => 7,
        'packages' => [
            ['ean' => '4004218294561', 'package_amount' => 250, 'unit' => 'ml', 'label' => '250 ml'],
        ],
    ]);

    $owner = aquarist();
    $tank = tankFor($owner);

    // Gość ma podgląd produktu po skanie, ale bez możliwości zapisu.
    $scan = $this->getJson('/api/v1/barcodes/4004218294561')
        ->assertOk()
        ->assertHeader('X-Request-Id')
        ->assertHeader('X-RateLimit-Limit')
        ->assertHeader('X-RateLimit-Remaining')
        ->assertJsonPath('data.code', '4004218294561')
        ->assertJsonPath('data.format', 'EAN-13')
        ->assertJsonPath('data.record.catalog_id', 'CH0048')
        ->assertJsonPath('data.package.package_amount', 250)
        ->assertJsonPath('data.package.unit', 'ml')
        ->assertJsonPath('data.dosage.verified', true)
        ->assertJsonPath('data.can_save_supply', false);

    expect($scan->json('data.dosage.evidence.record_id'))->toBe('CH0048');

    // Gość nie ma dostępu do żadnych endpointów Moich zapasów.
    $this->getJson('/api/v1/supplies')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/supplies', ['tank_id' => $tank->id])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->patchJson('/api/v1/supplies/1', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson('/api/v1/supplies/1')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/supplies/1/events', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

    // Limit zapytań dla gościa działa na endpoint skanera.
    $mobileConfig = (array) SettingKey::MobileApi->default();
    $mobileConfig['requests_per_minute'] = 10;
    shopSetting(SettingKey::MobileApi, $mobileConfig);

    for ($i = 0; $i < 9; $i++) {
        $this->getJson('/api/v1/barcodes/4004218294561')->assertOk();
    }

    $this->getJson('/api/v1/barcodes/4004218294561')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');
});

it('scans known 13-digit and 12-digit codes, hides drafts, rejects invalid check digits and returns 404 for unknown codes', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    expect(EanNumber::isValidEan13('4004218294561'))->toBeTrue()
        ->and(EanNumber::isValidUpcA('000116043304'))->toBeTrue()
        ->and(EanNumber::isValidEan13('0000116043304'))->toBeTrue()
        ->and(EanNumber::isValidEan13('5901234123457'))->toBeTrue();

    api5VerifiedCareSpec('CH0048', '4004218294561', [
        'dose_amount' => 5,
        'unit' => 'ml',
        'dose_per_liters' => 200,
        'interval_days' => 7,
        'packages' => [
            ['ean' => '4004218294561', 'package_amount' => 250, 'unit' => 'ml', 'label' => '250 ml'],
            ['ean' => '0000116043304', 'package_amount' => 500, 'unit' => 'ml', 'label' => '500 ml'],
        ],
    ]);

    // Szkic (niezweryfikowana specyfikacja) nie może zostać zwrócony przez skaner.
    api5VerifiedCareSpec('CH0021', '4004218753419', [
        'packages' => [
            ['ean' => '4004218753419', 'package_amount' => 100, 'unit' => 'g', 'label' => '100 g'],
        ],
    ], quote: 'Opakowanie 100 g.', sourceRef: 'Tetra: karta produktu', verify: false);

    $user = aquarist();
    $token = api5MobileToken($user);

    // 13-cyfrowy EAN-13 zwraca właściwy wariant opakowania i dowód dawkowania.
    $this->withToken($token)
        ->getJson('/api/v1/barcodes/4004218294561')
        ->assertOk()
        ->assertJsonPath('data.format', 'EAN-13')
        ->assertJsonPath('data.record.area', 'care')
        ->assertJsonPath('data.record.catalog_id', 'CH0048')
        ->assertJsonPath('data.package.ean', '4004218294561')
        ->assertJsonPath('data.package.package_amount', 250)
        ->assertJsonPath('data.package.unit', 'ml')
        ->assertJsonPath('data.package.label', '250 ml')
        ->assertJsonPath('data.dosage.verified', true)
        ->assertJsonPath('data.dosage.dose_amount', 5)
        ->assertJsonPath('data.dosage.dose_per_liters', 200)
        ->assertJsonPath('data.dosage.interval_days', 7)
        ->assertJsonPath('data.dosage.evidence.quote', 'Dawkowanie: 5 ml na 200 l wody raz w tygodniu.')
        ->assertJsonPath('data.dosage.evidence.record_id', 'CH0048')
        ->assertJsonPath('data.can_save_supply', true);

    // 12-cyfrowy UPC-A dopasowuje 13-cyfrowy wariant z wiodącym zerem.
    $this->withToken($token)
        ->getJson('/api/v1/barcodes/000116043304')
        ->assertOk()
        ->assertJsonPath('data.code', '000116043304')
        ->assertJsonPath('data.format', 'UPC-A')
        ->assertJsonPath('data.record.catalog_id', 'CH0048')
        ->assertJsonPath('data.package.ean', '0000116043304')
        ->assertJsonPath('data.package.package_amount', 500)
        ->assertJsonPath('data.package.unit', 'ml')
        ->assertJsonPath('data.package.label', '500 ml');

    // Niezweryfikowany szkic oraz nieznany kod zwracają 404 z opcją wpisu ręcznego.
    $this->withToken($token)
        ->getJson('/api/v1/barcodes/4004218753419')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'barcode_not_found')
        ->assertJsonPath('error.message', 'Nie znamy tego kodu.')
        ->assertJsonPath('error.details.manual_entry_allowed', true);

    $this->withToken($token)
        ->getJson('/api/v1/barcodes/5901234123457')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'barcode_not_found')
        ->assertJsonPath('error.message', 'Nie znamy tego kodu.')
        ->assertJsonPath('error.details.manual_entry_allowed', true);

    // Błędna cyfra kontrolna i 8-cyfrowy kod są odrzucane z 422.
    $this->withToken($token)
        ->getJson('/api/v1/barcodes/5901234123458')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    $this->withToken($token)
        ->getJson('/api/v1/barcodes/40042181')
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');
});

it('saves supplies with verified forecast, missing tank volume notice and unverified manual reminder supply', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    Carbon::setTestNow('2026-12-08 08:00:00');

    api5VerifiedCareSpec('CH0048', '4004218294561', [
        'dose_amount' => 5,
        'unit' => 'ml',
        'dose_per_liters' => 200,
        'interval_days' => 7,
        'packages' => [
            ['ean' => '4004218294561', 'package_amount' => 250, 'unit' => 'ml', 'label' => '250 ml'],
        ],
    ]);

    $user = aquarist(fishroom: true);
    $token = api5MobileToken($user);

    $tankWithVolume = app(CreateTank::class)->handle($user, new TankData(
        name: 'Roślinne 100',
        type: 'Roślinne',
        sizeBand: '',
        volumeLiters: 100,
        hasVolumeLiters: true,
    ));

    $tankWithoutVolume = app(CreateTank::class)->handle($user, new TankData(
        name: 'Bez litrażu',
        type: 'Ogólne / Towarzyskie',
        sizeBand: 'medium',
    ));

    // Zapas ze zweryfikowanym dawkowaniem (po EAN) i litrażem -> wyliczona prognoza od opened_at.
    $withForecast = $this->withToken($token)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $tankWithVolume->id,
            'ean' => '4004218294561',
            'opened_at' => '2026-12-01T08:00:00Z',
        ])
        ->assertCreated()
        ->assertJsonPath('data.catalog_id', 'CH0048')
        ->assertJsonPath('data.unit', 'ml')
        ->assertJsonPath('data.opened_at', '2026-12-01T08:00:00Z')
        ->assertJsonPath('data.interval_days', 7)
        ->assertJsonPath('data.dosage.verified', true)
        ->assertJsonPath('data.forecast.has_forecast', true)
        ->assertJsonPath('data.forecast.missing_data_reason', null)
        ->assertJsonPath('data.forecast.needs_tank_volume', false);

    // 7 dni od otwarcia = 1 dawka 2,5 ml -> pozostało 247,5 ml -> 99 dawek * 7 dni = 693 dni.
    expect($withForecast->json('data.package_amount'))->toEqual(250)
        ->and($withForecast->json('data.forecast.dose_per_use'))->toBe(2.5)
        ->and($withForecast->json('data.forecast.remaining_amount'))->toBe(247.5)
        ->and($withForecast->json('data.forecast.days_remaining'))->toBe(693);

    $forecastSupplyId = (int) $withForecast->json('data.id');

    // Zapas ze zweryfikowanym dawkowaniem na litry w zbiorniku bez litrażu -> brak danych z prośbą o uzupełnienie.
    $this->withToken($token)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $tankWithoutVolume->id,
            'catalog_id' => 'CH0048',
            'unit' => 'ml',
            'package_amount' => 250,
            'opened_at' => '2026-12-08T08:00:00Z',
        ])
        ->assertCreated()
        ->assertJsonPath('data.forecast.has_forecast', false)
        ->assertJsonPath('data.forecast.days_remaining', null)
        ->assertJsonPath('data.forecast.dose_per_use', null)
        ->assertJsonPath('data.forecast.needs_tank_volume', true)
        ->assertJsonPath('data.forecast.missing_data_reason', 'brak danych: uzupełnij litraż zbiornika');

    // Zapas bez zweryfikowanego dawkowania (karma CH0021) -> brak prognozy i zapis ręcznego przypomnienia.
    $manualSupply = $this->withToken($token)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $tankWithVolume->id,
            'catalog_id' => 'CH0021',
            'unit' => 'g',
            'package_amount' => 100,
            'opened_at' => '2026-12-08T08:00:00Z',
            'interval_days' => 1,
            'manual_reminder_on' => '2027-01-15',
        ])
        ->assertCreated()
        ->assertJsonPath('data.catalog_id', 'CH0021')
        ->assertJsonPath('data.dosage', null)
        ->assertJsonPath('data.interval_days', null)
        ->assertJsonPath('data.manual_reminder_on', '2027-01-15')
        ->assertJsonPath('data.forecast.has_forecast', false)
        ->assertJsonPath('data.forecast.days_remaining', null)
        ->assertJsonPath('data.forecast.missing_data_reason', 'brak danych dawkowania producenta w bazie');

    $manualSupplyId = (int) $manualSupply->json('data.id');

    // Edycja (PATCH): zmiana ręcznego przypomnienia działa, a próba włączenia interwału bez dawkowania daje 422.
    $this->withToken($token)
        ->patchJson("/api/v1/supplies/{$manualSupplyId}", [
            'manual_reminder_on' => '2027-02-01',
        ])
        ->assertOk()
        ->assertJsonPath('data.manual_reminder_on', '2027-02-01');

    $this->withToken($token)
        ->patchJson("/api/v1/supplies/{$manualSupplyId}", [
            'interval_days' => 7,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    // Lista z filtrem tank_id zwraca oba zapasy tego zbiornika.
    $this->withToken($token)
        ->getJson("/api/v1/supplies?tank_id={$tankWithVolume->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // Archiwizacja (DELETE) usuwa pozycję z aktywnej listy bez usuwania wiersza z bazy.
    $this->withToken($token)
        ->deleteJson("/api/v1/supplies/{$forecastSupplyId}")
        ->assertOk()
        ->assertJsonPath('data.id', $forecastSupplyId)
        ->assertJsonPath('data.archived', true);

    expect(TankSupply::find($forecastSupplyId)?->archived_at)->not->toBeNull();

    $this->withToken($token)
        ->getJson("/api/v1/supplies?tank_id={$tankWithVolume->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $manualSupplyId);
});

it('records use and restock supply events idempotently for offline queue', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    Carbon::setTestNow('2026-12-09 12:00:00');

    api5VerifiedCareSpec('CH0048', '4004218294561', [
        'dose_amount' => 5,
        'unit' => 'ml',
        'dose_per_liters' => 200,
        'interval_days' => 7,
        'packages' => [
            ['ean' => '4004218294561', 'package_amount' => 250, 'unit' => 'ml', 'label' => '250 ml'],
        ],
    ]);

    $user = aquarist();
    $token = api5MobileToken($user);
    $tank = app(CreateTank::class)->handle($user, new TankData(
        name: 'Salon',
        type: 'Ogólne / Towarzyskie',
        sizeBand: '',
        volumeLiters: 100,
        hasVolumeLiters: true,
    ));

    $created = $this->withToken($token)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $tank->id,
            'ean' => '4004218294561',
            'opened_at' => '2026-12-08T08:00:00Z',
        ])
        ->assertCreated();
    $supplyId = (int) $created->json('data.id');

    // Zastosowałem (use): odejmuje 2,5 ml i zachowuje pierwotne opened_at.
    $useFirst = $this->withToken($token)
        ->postJson("/api/v1/supplies/{$supplyId}/events", [
            'kind' => 'use',
            'idempotency_key' => 'offline-use-001',
            'occurred_at' => '2026-12-08T09:00:00Z',
        ])
        ->assertCreated()
        ->assertJsonPath('data.event.kind', 'use')
        ->assertJsonPath('data.event.idempotency_key', 'offline-use-001')
        ->assertJsonPath('data.supply.opened_at', '2026-12-08T08:00:00Z');

    $useEventId = (int) $useFirst->json('data.event.id');
    expect($useFirst->json('data.event.delta_amount'))->toBe(-2.5)
        ->and($useFirst->json('data.supply.remaining_amount'))->toBe(247.5);

    // Ponowienie tego samego klucza z kolejki offline zwraca 200 i nie odejmuje drugi raz.
    $useReplay = $this->withToken($token)
        ->postJson("/api/v1/supplies/{$supplyId}/events", [
            'kind' => 'use',
            'idempotency_key' => 'offline-use-001',
            'occurred_at' => '2026-12-08T09:00:00Z',
        ])
        ->assertOk()
        ->assertJsonPath('data.event.id', $useEventId);

    expect($useReplay->json('data.supply.remaining_amount'))->toBe(247.5)
        ->and(TankSupplyEvent::where('supply_id', $supplyId)->count())->toBe(1);

    // Otwórz nowe opakowanie (restock) z nagłówkiem Idempotency-Key: dodaje 250 ml i aktualizuje opened_at.
    $restockFirst = $this->withToken($token)
        ->withHeader('Idempotency-Key', 'offline-restock-001')
        ->postJson("/api/v1/supplies/{$supplyId}/events", [
            'kind' => 'restock',
            'occurred_at' => '2026-12-09T10:00:00Z',
        ])
        ->assertCreated()
        ->assertJsonPath('data.event.kind', 'restock')
        ->assertJsonPath('data.event.idempotency_key', 'offline-restock-001')
        ->assertJsonPath('data.supply.opened_at', '2026-12-09T10:00:00Z');

    $restockEventId = (int) $restockFirst->json('data.event.id');
    expect($restockFirst->json('data.event.delta_amount'))->toEqual(250)
        ->and($restockFirst->json('data.supply.remaining_amount'))->toBe(497.5);

    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'offline-restock-001')
        ->postJson("/api/v1/supplies/{$supplyId}/events", [
            'kind' => 'restock',
            'occurred_at' => '2026-12-09T10:00:00Z',
        ])
        ->assertOk()
        ->assertJsonPath('data.event.id', $restockEventId);

    expect(TankSupplyEvent::where('supply_id', $supplyId)->count())->toBe(2);
});

it('returns 404 resource_not_found for another users tanks and supplies', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    api5VerifiedCareSpec('CH0048', '4004218294561', [
        'dose_amount' => 5,
        'unit' => 'ml',
        'dose_per_liters' => 200,
        'interval_days' => 7,
        'packages' => [
            ['ean' => '4004218294561', 'package_amount' => 250, 'unit' => 'ml', 'label' => '250 ml'],
        ],
    ]);

    $owner = aquarist();
    $ownerToken = api5MobileToken($owner);
    $ownerTank = app(CreateTank::class)->handle($owner, new TankData(
        name: 'Prywatny',
        type: 'Ogólne / Towarzyskie',
        sizeBand: '',
        volumeLiters: 120,
        hasVolumeLiters: true,
    ));

    $supplyId = (int) $this->withToken($ownerToken)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $ownerTank->id,
            'ean' => '4004218294561',
        ])
        ->assertCreated()
        ->json('data.id');

    $intruder = aquarist(fishroom: true);
    $intruderToken = api5MobileToken($intruder);

    $this->withToken($intruderToken)
        ->getJson("/api/v1/supplies?tank_id={$ownerTank->id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($intruderToken)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $ownerTank->id,
            'ean' => '4004218294561',
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($intruderToken)
        ->patchJson("/api/v1/supplies/{$supplyId}", ['remaining_amount' => 10])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($intruderToken)
        ->deleteJson("/api/v1/supplies/{$supplyId}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($intruderToken)
        ->postJson("/api/v1/supplies/{$supplyId}/events", [
            'kind' => 'use',
            'idempotency_key' => 'idor-attempt',
        ])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($intruderToken)
        ->getJson("/api/v1/barcodes/4004218294561?tank_id={$ownerTank->id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    expect(TankSupply::find($supplyId)?->archived_at)->toBeNull();
});

it('returns cheapest delivery offer with delivery_label or empty list when no delivery offers exist', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    api5VerifiedCareSpec('CH0048', '4004218294561', [
        'dose_amount' => 5,
        'unit' => 'ml',
        'dose_per_liters' => 200,
        'interval_days' => 7,
        'packages' => [
            ['ean' => '4004218294561', 'package_amount' => 250, 'unit' => 'ml', 'label' => '250 ml'],
        ],
    ]);

    $freeUser = aquarist(fishroom: false);
    $freeToken = api5MobileToken($freeUser);
    $tank = app(CreateTank::class)->handle($freeUser, new TankData(
        name: 'Startowe',
        type: 'Ogólne / Towarzyskie',
        sizeBand: '',
        volumeLiters: 100,
        hasVolumeLiters: true,
    ));

    // Sklep wyłącznie z odbiorem osobistym (brak wysyłki i dowozu) -> pusta lista propozycji z dostawą.
    [$pickupShop, $pickupOwner, $pickupLocation] = openShop('5260250274', 'Sklep Odbiór');
    $pickupOffer = app(SaveOffer::class)->handle($pickupOwner, $pickupShop, new OfferData(
        locationId: $pickupLocation->id,
        area: Area::Care,
        legacyId: 'CH0048',
        variant: '250 ml',
        priceGrosze: 3500,
        validFrom: now()->subHour(),
        validTo: now()->addDays(30),
        freeQty: 5,
        ean: '4004218294561',
        updateEan: true,
        shippable: false,
        updateShippable: true,
    ));
    app(PublishOffer::class)->handle($pickupOwner, $pickupOffer);

    $created = $this->withToken($freeToken)
        ->postJson('/api/v1/supplies', [
            'tank_id' => $tank->id,
            'ean' => '4004218294561',
        ])
        ->assertCreated()
        ->assertJsonPath('data.reorder_offers', []);

    expect($created->json('data.reorder_offers'))->toBe([]);

    // Dwa sklepy z wysyłką kurierską: Sklep B ma wyższą cenę towaru, ale niższy łączny koszt z dostawą.
    [$shopA, $ownerA, $locationA] = openShop('5260250280', 'Sklep Droższa Wysyłka');
    app(SaveShippingMethod::class)->handle($ownerA, $shopA, $locationA, new ShippingMethodData('Kurier', 1500));
    $offerA = app(SaveOffer::class)->handle($ownerA, $shopA, new OfferData(
        locationId: $locationA->id,
        area: Area::Care,
        legacyId: 'CH0048',
        variant: '250 ml',
        priceGrosze: 4000,
        validFrom: now()->subHour(),
        validTo: now()->addDays(30),
        freeQty: 10,
        ean: '4004218294561',
        updateEan: true,
        shippable: true,
        updateShippable: true,
    ));
    app(PublishOffer::class)->handle($ownerA, $offerA);

    [$shopB, $ownerB, $locationB] = openShop('5260250297', 'Sklep Tania Wysyłka');
    app(SaveShippingMethod::class)->handle($ownerB, $shopB, $locationB, new ShippingMethodData('Paczkomat', 999));
    $offerB = app(SaveOffer::class)->handle($ownerB, $shopB, new OfferData(
        locationId: $locationB->id,
        area: Area::Care,
        legacyId: 'CH0048',
        variant: '250 ml',
        priceGrosze: 4200,
        validFrom: now()->subHour(),
        validTo: now()->addDays(30),
        freeQty: 4,
        ean: '4004218294561',
        updateEan: true,
        shippable: true,
        updateShippable: true,
    ));
    app(PublishOffer::class)->handle($ownerB, $offerB);

    // Konto Free dostaje propozycję najtańszej oferty z dostawą i etykietą „Dostawa od X zł”.
    $this->withToken($freeToken)
        ->getJson('/api/v1/supplies')
        ->assertOk()
        ->assertJsonCount(2, 'data.0.reorder_offers')
        ->assertJsonPath('data.0.reorder_offers.0.offer_id', $offerB->id)
        ->assertJsonPath('data.0.reorder_offers.0.shop_name', 'Sklep Tania Wysyłka')
        ->assertJsonPath('data.0.reorder_offers.0.price_grosze', 4200)
        ->assertJsonPath('data.0.reorder_offers.0.delivery_fee_grosze', 999)
        ->assertJsonPath('data.0.reorder_offers.0.total_grosze', 5199)
        ->assertJsonPath('data.0.reorder_offers.0.delivery_label', "Dostawa od 9,99\u{00A0}zł")
        ->assertJsonPath('data.0.reorder_offers.1.offer_id', $offerA->id)
        ->assertJsonPath('data.0.reorder_offers.1.total_grosze', 5500);

    // Skaner dla gościa zwraca tę samą najtańszą ofertę z dostawą.
    $this->getJson('/api/v1/barcodes/4004218294561')
        ->assertOk()
        ->assertJsonCount(2, 'data.offers')
        ->assertJsonPath('data.offers.0.offer_id', $offerB->id)
        ->assertJsonPath('data.offers.0.delivery_label', "Dostawa od 9,99\u{00A0}zł");
});
