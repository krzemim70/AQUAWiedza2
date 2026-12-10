<?php

use App\Domain\Aquarium\Models\Livestock;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Settings\SettingKey;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function api2BundleToken(User $user, string $device = 'Telefon testowy'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

it('serves versioned offline bundle with ETag/304, Free vs Pro split, synonyms and only verified RecordSpec', function (): void {
    Carbon::setTestNow('2026-12-10 08:00:00');
    app(ImportPackage::class)->handle(kbPackage());

    $primeRecord = Record::where('area', Area::Care->value)->where('legacy_id', 'CH0048')->firstOrFail();
    $acidBufferRecord = Record::where('area', Area::Care->value)->where('legacy_id', 'CH0089')->firstOrFail();
    $biotopolRecord = Record::where('area', Area::Care->value)->where('legacy_id', 'CH0047')->firstOrFail();

    RecordSpec::create([
        'record_id' => $primeRecord->id,
        'status' => RecordSpecStatus::Verified,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Etykieta Seachem Prime',
        'evidence_quote' => '5 ml na każde 200 l nowej wody.',
        'ean' => '0000116043304',
        'attributes' => ['dose_amount' => 5, 'dose_unit' => 'ml', 'dose_per_liters' => 200],
        'verified_at' => now(),
    ]);

    RecordSpec::create([
        'record_id' => $acidBufferRecord->id,
        'status' => RecordSpecStatus::Draft,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Szkic',
        'evidence_quote' => 'Niezweryfikowany szkic.',
        'ean' => '0000116043311',
        'attributes' => ['dose_amount' => 2, 'dose_unit' => 'g', 'dose_per_liters' => 80],
    ]);

    RecordSpec::create([
        'record_id' => $biotopolRecord->id,
        'status' => RecordSpecStatus::Disabled,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Wyłączony',
        'evidence_quote' => 'Wyłączona specyfikacja.',
        'ean' => '4014162230010',
        'attributes' => ['dose_amount' => 10, 'dose_unit' => 'ml', 'dose_per_liters' => 40],
        'disabled_reason' => 'Zmiana partii',
        'disabled_at' => now(),
    ]);

    $freeUser = aquarist(fishroom: false);
    $freeToken = api2BundleToken($freeUser, 'Free phone');
    $proUser = aquarist(fishroom: true);
    $proToken = api2BundleToken($proUser, 'Pro phone');

    // Manifest dla Free (variant = basic).
    $freeManifest = $this->withToken($freeToken)
        ->getJson('/api/v1/kb/bundle')
        ->assertOk()
        ->assertJsonPath('data.variant', 'basic')
        ->assertJsonStructure(['data' => ['version', 'variant', 'batch_id', 'size_bytes', 'sha256', 'generated_at', 'url']]);

    $freeVersion = (string) $freeManifest->json('data.version');
    expect($freeManifest->json('data.size_bytes'))->toBeGreaterThan(100);

    // Pobranie paczki Free z ETag i 304 przy If-None-Match.
    $freeDownload = $this->withToken($freeToken)
        ->get("/api/v1/kb/bundle/{$freeVersion}")
        ->assertOk()
        ->assertHeader('ETag', "\"{$freeVersion}\"");

    $this->withToken($freeToken)
        ->withHeaders(['If-None-Match' => "\"{$freeVersion}\""])
        ->get("/api/v1/kb/bundle/{$freeVersion}")
        ->assertStatus(304)
        ->assertHeader('ETag', "\"{$freeVersion}\"");

    /** @var array<string, mixed> $freeBody */
    $freeBody = $freeDownload->json();
    $freeFaunaFirst = $freeBody['fauna'][0];
    expect($freeBody['variant'])->toBe('basic')
        ->and(array_key_exists('description', $freeFaunaFirst))->toBeFalse()
        ->and($freeBody['synonyms'])->toHaveKey('neonki innesa')
        ->and($freeBody['synonyms'])->toHaveKey('paracheirodon innesi');

    // Tylko zweryfikowane RecordSpec trafiają do paczki (Draft i Disabled są null).
    $careById = array_column($freeBody['care'], null, 'id');
    expect($careById['CH0048']['spec'])->not->toBeNull()
        ->and($careById['CH0048']['spec']['ean'])->toBe('0000116043304')
        ->and($careById['CH0089']['spec'])->toBeNull()
        ->and($careById['CH0047']['spec'])->toBeNull();

    // Manifest i paczka dla Pro (variant = full, zawiera pełne opisy i ma inną wersję).
    $proManifest = $this->withToken($proToken)
        ->getJson('/api/v1/kb/bundle')
        ->assertOk()
        ->assertJsonPath('data.variant', 'full');

    $proVersion = (string) $proManifest->json('data.version');
    expect($proVersion)->not->toBe($freeVersion)
        ->and($proManifest->json('data.size_bytes'))->toBeGreaterThan($freeManifest->json('data.size_bytes'));

    $proBody = $this->withToken($proToken)
        ->get("/api/v1/kb/bundle/{$proVersion}")
        ->assertOk()
        ->assertHeader('ETag', "\"{$proVersion}\"")
        ->json();

    expect($proBody['variant'])->toBe('full')
        ->and(array_key_exists('description', $proBody['fauna'][0]))->toBeTrue();

    // Użytkownik Free nie może pobrać wersji paczki Pro (403 fishroom_required).
    $this->withToken($freeToken)
        ->getJson("/api/v1/kb/bundle/{$proVersion}")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required');

    // Aktywacja nowej partii bazy wiedzy unieważnia cache i zmienia wersję manifestu.
    Carbon::setTestNow('2026-12-10 09:00:00');
    $secondPackage = kbPackage();
    $careFile = $secondPackage.DIRECTORY_SEPARATOR.Area::Care->file();
    $careContents = (string) file_get_contents($careFile);
    file_put_contents($careFile, str_replace('nie rysując szkła', 'nie rysując szyb', $careContents));
    app(ImportPackage::class)->handle($secondPackage);

    $afterBatchManifest = $this->withToken($freeToken)
        ->getJson('/api/v1/kb/bundle')
        ->assertOk();

    expect($afterBatchManifest->json('data.version'))->not->toBe($freeVersion)
        ->and($afterBatchManifest->json('data.batch_id'))->toBeGreaterThan($freeManifest->json('data.batch_id'));
});

it('allows guest catalog search by name or synonym and shows only approved photos with evidence on record card', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    $neonRecord = Record::where('area', Area::Fauna->value)->where('legacy_id', 'FN0011')->firstOrFail();

    // Niezweryfikowane zdjęcie nie może pojawić się publicznie.
    Photo::create([
        'record_id' => $neonRecord->id,
        'url' => 'https://example.com/neon-draft.jpg',
        'verified' => false,
        'is_test' => false,
    ]);

    // Wyszukiwanie dla gościa bez tokenu po synonimie oraz nazwie łacińskiej.
    $searchBySynonym = $this->getJson('/api/v1/catalog/search?q=neonki+innesa')
        ->assertOk()
        ->assertHeader('X-Request-Id');

    expect(array_column($searchBySynonym->json('data'), 'id'))->toContain('FN0011');

    $searchByLatin = $this->getJson('/api/v1/catalog/search?q=Paracheirodon+innesi')
        ->assertOk();
    expect(array_column($searchByLatin->json('data'), 'id'))->toContain('FN0011');

    // Karta rekordu dla gościa: dowody obecne, niezweryfikowane zdjęcie ukryte.
    $cardWithoutPhoto = $this->getJson('/api/v1/catalog/fauna/FN0011')
        ->assertOk()
        ->assertJsonPath('data.id', 'FN0011')
        ->assertJsonPath('data.area', 'fauna')
        ->assertJsonPath('data.photo', null)
        ->assertJsonPath('data.photos', []);

    expect($cardWithoutPhoto->json('data.evidence'))->not->toBeEmpty()
        ->and($cardWithoutPhoto->json('data.evidence.0.record_id'))->toBe('FN0011');

    // Dopiero zweryfikowane zdjęcie zostaje pokazane w karcie rekordu.
    Photo::create([
        'record_id' => $neonRecord->id,
        'url' => 'https://example.com/neon-verified.jpg',
        'author' => 'Redakcja',
        'licence' => 'CC-BY-4.0',
        'verified' => true,
        'is_test' => false,
        'verified_at' => now(),
    ]);

    $this->getJson('/api/v1/catalog/fauna/FN0011')
        ->assertOk()
        ->assertJsonPath('data.photo.url', 'https://example.com/neon-verified.jpg')
        ->assertJsonCount(1, 'data.photos');

    // Błędny token Bearer na trasie opcjonalnej nadal zwraca 401.
    $this->withToken('akw_app_nieprawidlowy')
        ->getJson('/api/v1/catalog/search?q=neon')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');
});

it('requires token for advisor/check and returns compatibility findings with Evidence', function (): void {
    app(ImportPackage::class)->handle(kbPackage());

    $this->postJson('/api/v1/advisor/check', [
        'species' => ['FN0011', 'FN0090'],
        'size_band' => 'small',
    ])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

    $user = aquarist();
    $token = api2BundleToken($user);

    // Neon Innesa (18-21,5 C, kwaśna) vs Bojownik Syjamski (26-30 C, obojętna) -> różnice z dowodami.
    $response = $this->withToken($token)
        ->postJson('/api/v1/advisor/check', [
            'species' => ['FN0011', 'FN0090'],
            'volume_liters' => 60,
            'temp_band' => 'warm',
            'ph_band' => 'neutral',
        ])
        ->assertOk()
        ->assertJsonPath('data.assessed', true)
        ->assertJsonPath('data.verdict', 'notes');

    /** @var list<array<string, mixed>> $findings */
    $findings = $response->json('data.findings');
    expect($findings)->not->toBeEmpty();
    foreach ($findings as $finding) {
        expect($finding['evidence'])->not->toBeEmpty()
            ->and($finding['evidence'][0])->toHaveKeys(['column', 'value', 'record_id', 'text']);
    }

    // Delegacja do CheckLivestockFit po tank_id własnego zbiornika oraz 404 dla cudzego zbiornika.
    $ownTank = tankFor($user, 'Mój zbiornik');
    Livestock::create(['tank_id' => $ownTank->id, 'area' => Area::Fauna, 'catalog_id' => 'FN0011', 'quantity' => 8]);

    $tankCheck = $this->withToken($token)
        ->postJson('/api/v1/advisor/check', [
            'tank_id' => $ownTank->id,
            'candidate' => ['area' => 'fauna', 'id' => 'FN0090', 'quantity' => 1],
        ])
        ->assertOk()
        ->assertJsonPath('data.assessed', true);

    expect($tankCheck->json('data.findings'))->not->toBeEmpty();

    $otherOwner = aquarist();
    $otherTank = tankFor($otherOwner, 'Cudzy zbiornik');

    $this->withToken($token)
        ->postJson('/api/v1/advisor/check', ['tank_id' => $otherTank->id])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');
});

it('runs all 5 calculators with explicit formula_name and guest access rules', function (): void {
    app(ImportPackage::class)->handle(kbPackage());

    // 1. Litraż (gość).
    $volume = $this->postJson('/api/v1/calculators/volume', [
        'shape' => 'cuboid',
        'length' => 80,
        'width' => 35,
        'height' => 40,
    ])
        ->assertOk()
        ->assertJsonPath('data.calculator', 'volume')
        ->assertJsonPath('data.unit', 'l')
        ->assertJsonPath('data.details.band', 'medium')
        ->assertJsonStructure(['data' => ['formula_name', 'steps', 'notes']]);
    expect($volume->json('data.value'))->toEqual(112);

    // 2. Dawkowanie (gość).
    $dosage = $this->postJson('/api/v1/calculators/dosage', [
        'dose' => 5,
        'label_volume' => 100,
        'volume' => 120,
        'unit' => 'ml',
    ])
        ->assertOk()
        ->assertJsonPath('data.calculator', 'dosage')
        ->assertJsonPath('data.unit', 'ml');
    expect($dosage->json('data.value'))->toEqual(6)
        ->and($dosage->json('data.formula_name'))->not->toBeEmpty();

    // 3. CO2 (gość) oraz wariant „brak danych” przy innych buforach.
    $co2 = $this->postJson('/api/v1/calculators/co2', [
        'kh' => 5,
        'ph' => 6.8,
    ])
        ->assertOk()
        ->assertJsonPath('data.calculator', 'co2')
        ->assertJsonPath('data.unit', 'mg/l');
    expect($co2->json('data.value'))->toEqual(23.8)
        ->and($co2->json('data.formula_name'))->toContain('KH/pH');

    $this->postJson('/api/v1/calculators/co2', [
        'kh' => 5,
        'ph' => 6.8,
        'other_buffers' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'brak danych')
        ->assertJsonPath('data.value', null);

    // 4. Obsada cm/l (gość).
    $stocking = $this->postJson('/api/v1/calculators/stocking', [
        'volume' => 100,
        'items' => [
            ['species' => 'FN0011', 'quantity' => 10, 'length' => 4],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.calculator', 'stocking')
        ->assertJsonPath('data.unit', 'cm/l');
    expect($stocking->json('data.value'))->toEqual(0.4)
        ->and($stocking->json('data.formula_name'))->not->toBeEmpty();

    // 5. Redfield: wymaga tokenu (401 dla gościa), z tokenem zwraca wynik i nazwę wzoru.
    $this->postJson('/api/v1/calculators/redfield', ['no3' => 10, 'po4' => 1])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    $token = api2BundleToken(aquarist());
    $redfield = $this->withToken($token)
        ->postJson('/api/v1/calculators/redfield', ['no3' => 10, 'po4' => 1])
        ->assertOk()
        ->assertJsonPath('data.calculator', 'redfield')
        ->assertJsonPath('data.zone', 'balanced');

    expect($redfield->json('data.formula_name'))->toContain('Redfielda')
        ->and($redfield->json('data.molar_ratio'))->toBe(15.32);

    // Nieznany kalkulator zwraca 404.
    $this->postJson('/api/v1/calculators/nieznany', [])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');
});

it('enforces mobile API rate limits on both authenticated and guest endpoints', function (): void {
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'requests_per_minute' => 2,
    ]);

    // Limit dla gościa (per IP).
    $this->getJson('/api/v1/catalog/search?q=neon')->assertOk();
    $this->getJson('/api/v1/catalog/search?q=neon')->assertOk();
    $this->getJson('/api/v1/catalog/search?q=neon')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Osobny limit dla zalogowanego tokenu.
    $token = api2BundleToken(aquarist());
    $this->withToken($token)->postJson('/api/v1/assistant/parse', ['text' => 'Policz CO2 dla KH 5 i pH 6,8'])->assertOk();
    $this->withToken($token)->postJson('/api/v1/assistant/parse', ['text' => 'Policz CO2 dla KH 5 i pH 6,8'])->assertOk();
    $this->withToken($token)->postJson('/api/v1/assistant/parse', ['text' => 'Policz CO2 dla KH 5 i pH 6,8'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');
});
