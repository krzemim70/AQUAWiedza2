<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\ImportPhotoMetadataFromCsv;
use App\Domain\KnowledgeBase\Actions\ImportSpecsFromCsv;
use App\Domain\KnowledgeBase\Actions\SaveRecordSpec;
use App\Domain\KnowledgeBase\Actions\VerifyRecordSpec;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\KnowledgeBase\RecordSpecValidator;
use App\Filament\Resources\RecordSpecs\Pages\CreateRecordSpec;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    app(ImportPackage::class)->handle(kbPackage());
    $this->admin = User::factory()->admin()->create();
    $this->csvDir = base_path('tests/Fixtures/KnowledgeBase/csv');
});

function csvTempDir(array $files): string
{
    $dir = storage_path('framework/testing/csv-'.bin2hex(random_bytes(6)));
    mkdir($dir, 0777, true);
    foreach ($files as $name => $content) {
        file_put_contents($dir.DIRECTORY_SEPARATOR.$name, $content);
    }

    return $dir;
}

function csvRecord(Area $area, string $legacyId): Record
{
    return Record::query()->where('area', $area->value)->where('legacy_id', $legacyId)->firstOrFail();
}

it('imports specs exclusively as drafts with placeholder quote, hides them from StructuredSpecs, and blocks verification until quote is filled', function () {
    $report = app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);
    $specs = app(StructuredSpecs::class);

    expect($report->created)->toBe(6)
        ->and($report->unchanged)->toBe(0)
        ->and($report->skipped)->toBe(5)
        ->and(RecordSpec::count())->toBe(6)
        ->and(RecordSpec::where('status', RecordSpecStatus::Draft->value)->count())->toBe(6)
        ->and(RecordSpec::whereNotNull('verified_by')->count())->toBe(0)
        ->and(RecordSpec::whereNotNull('verified_at')->count())->toBe(0)
        ->and($specs->forArea(Area::Fauna))->toBe([])
        ->and($specs->forArea(Area::Care))->toBe([]);

    $guppySpec = csvRecord(Area::Fauna, 'FN0001')->spec()->firstOrFail();
    expect($guppySpec->evidence_quote)
        ->toContain(RecordSpecValidator::PLACEHOLDER_QUOTE)
        ->toContain('https://www.seriouslyfish.com/species/poecilia-reticulata/');

    // VerifyRecordSpec odmawia weryfikacji, dopóki cytat ma tekst zastępczy
    try {
        app(VerifyRecordSpec::class)->handle($this->admin, $guppySpec);
        $this->fail('Oczekiwano ValidationException przy próbie weryfikacji szkicu z zastępczym cytatem.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('evidence_quote')
            ->and(implode(' ', $e->errors()['evidence_quote']))->toContain('Uzupełnij cytat ze źródła');
    }

    expect($guppySpec->refresh()->status)->toBe(RecordSpecStatus::Draft)
        ->and($specs->find(Area::Fauna, 'FN0001'))->toBeNull();
});

it('skips rows failing validation or containing decimal commas while importing the remaining valid rows', function () {
    $report = app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);

    $reasons = collect($report->skippedRows)->map(fn (array $r): string => "{$r['file']}:{$r['row']}: {$r['reason']}")->implode("\n");

    expect($reasons)
        ->toContain('gatunki-zakresy.csv:5:')
        ->toContain('gatunki-zakresy.csv:6:')
        ->toContain('produkty.csv:9: Sprzeczne dawki między wariantami.')
        ->toContain('produkty.csv:11: Produkt spoza bazy wiedzy')
        ->toContain('produkty.csv:12: Nieznana jednostka wariantu: kg.');

    expect(csvRecord(Area::Fauna, 'FN0041')->spec()->exists())->toBeFalse()
        ->and(csvRecord(Area::Fauna, 'FN0042')->spec()->exists())->toBeFalse()
        ->and(csvRecord(Area::Care, 'CH0032')->spec()->exists())->toBeFalse()
        ->and(csvRecord(Area::Care, 'CH0085')->spec()->exists())->toBeFalse();

    // przecinek dziesiętny w kolumnie liczbowej i BOM UTF-8 na początku pliku
    $bomDir = csvTempDir([
        'gatunki-zakresy.csv' => "\xEF\xBB\xBF".implode("\n", [
            'kb_id,nazwa_pl,nazwa_lac,temp_min,temp_max,ph_min,ph_max,gh_min,gh_max,kh_min,kh_max,litraz_min,wielkosc_cm,grupa_min,dieta,zrodla,uwagi',
            '38,Danio Pręgowany,Danio rerio,18,25,"6,0",8.0,5,20,,,,,,,https://www.seriouslyfish.com/species/danio-rerio/,przecinek',
            '39,Kardynałek Chiński,Tanichthys albonubes,14,22,6.0,8.5,5,20,,,,,,,https://www.seriouslyfish.com/species/tanichthys-albonubes/,ok z BOM',
        ]),
        'produkty.csv' => "\xEF\xBB\xBFkb_id,marka,produkt,kategoria,wariant,ilosc,jednostka,ean,dawka,na_litry,interwal_dni,zrodla,uwagi\n",
    ]);

    $bomReport = app(ImportSpecsFromCsv::class)->handle($this->admin, $bomDir);
    expect($bomReport->created)->toBe(1)
        ->and($bomReport->skipped)->toBe(1)
        ->and($bomReport->skippedRows[0]['reason'])->toContain('Przecinek dziesiętny')
        ->and(csvRecord(Area::Fauna, 'FN0042')->spec()->exists())->toBeTrue();
});

it('is idempotent on repeat runs and never overwrites verified or manually edited specs', function () {
    $first = app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);
    $activityBefore = Activity::query()->where('log_name', 'catalog_record_specs')->count();

    $second = app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);
    $activityAfter = Activity::query()->where('log_name', 'catalog_record_specs')->count();

    expect($first->created)->toBe(6)
        ->and($second->created)->toBe(0)
        ->and($second->unchanged)->toBe(6)
        ->and($activityAfter)->toBe($activityBefore);

    // ręczna aktualizacja cytatu i weryfikacja wpisu redakcji
    $guppy = csvRecord(Area::Fauna, 'FN0001');
    $edited = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $guppy->id,
        sourceKind: SpecSourceKind::Literature,
        sourceRef: 'SeriouslyFish: Poecilia reticulata (redakcja)',
        evidenceQuote: 'Temperature 17-28 C, pH 7.0-8.5, hardness 8-30 dGH.',
        ean: null,
        attributes: ['temp_c' => ['min' => 17, 'max' => 28], 'ph' => ['min' => 7.0, 'max' => 8.5]],
    ));
    $verified = app(VerifyRecordSpec::class)->handle($this->admin, $edited);

    $activityBeforeThird = Activity::query()->where('log_name', 'catalog_record_specs')->count();
    $third = app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);

    expect($third->created)->toBe(0)
        ->and($third->unchanged)->toBe(5)
        ->and($third->skipped)->toBe(6)
        ->and(collect($third->skippedRows)->pluck('reason')->all())->toContain('Istnieje wpis redakcji, import nie nadpisuje.')
        ->and($verified->refresh()->status)->toBe(RecordSpecStatus::Verified)
        ->and($verified->evidence_quote)->toBe('Temperature 17-28 C, pH 7.0-8.5, hardness 8-30 dGH.')
        ->and(Activity::query()->where('log_name', 'catalog_record_specs')->count())->toBe($activityBeforeThird);
});

it('preserves 12-digit Seachem UPC-A leading zeros and matches both UPC-A, EAN-13 and package variant EANs in findByEan', function () {
    app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);

    $primeRecord = csvRecord(Area::Care, 'CH0048');
    $primeSpec = $primeRecord->spec()->firstOrFail();

    expect($primeSpec->ean)->toBe('000116043403')
        ->and($primeSpec->attributes['dose_amount'])->toEqual(5.0)
        ->and($primeSpec->attributes['unit'])->toBe('ml')
        ->and($primeSpec->attributes['dose_per_liters'])->toEqual(200.0)
        ->and($primeSpec->attributes['packages'])->toHaveCount(2)
        ->and($primeSpec->attributes['packages'][0]['ean'])->toBe('000116043403')
        ->and($primeSpec->attributes['packages'][1]['ean'])->toBe('000116043502');

    $specs = app(StructuredSpecs::class);
    // niezweryfikowany szkic nie jest zwracany
    expect($specs->findByEan('000116043403'))->toBe([])
        ->and($specs->findByEan('0000116043403'))->toBe([]);

    // uzupełnienie prawdziwego cytatu i weryfikacja
    $updated = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $primeRecord->id,
        sourceKind: SpecSourceKind::ManufacturerLabel,
        sourceRef: $primeSpec->source_ref,
        evidenceQuote: 'Use 1 capful (5 mL) for each 200 L of new water.',
        ean: $primeSpec->ean,
        attributes: $primeSpec->attributes,
    ));
    app(VerifyRecordSpec::class)->handle($this->admin, $updated);

    // dopasowanie 12-cyfrowego UPC-A i 13-cyfrowego EAN-13 z wiodącym zerem oraz wariantu z packages
    $byUpc = $specs->findByEan('000116043403');
    $byEan13 = $specs->findByEan('0000116043403');
    $byVariantUpc = $specs->findByEan('000116043502');
    $byVariantEan13 = $specs->findByEan('0000116043502');

    expect($byUpc)->toHaveCount(1)->and($byUpc[0]->id)->toBe('CH0048')
        ->and($byUpc[0]->packages())->toHaveCount(2)
        ->and($byEan13)->toHaveCount(1)->and($byEan13[0]->id)->toBe('CH0048')
        ->and($byVariantUpc)->toHaveCount(1)->and($byVariantUpc[0]->id)->toBe('CH0048')
        ->and($byVariantEan13)->toHaveCount(1)->and($byVariantEan13[0]->id)->toBe('CH0048');

    // odwrotna para: w bazie zapisany 13-cyfrowy EAN z wiodącym zerem, skan zwraca 12-cyfrowy UPC-A
    $acidBuffer = csvRecord(Area::Care, 'CH0089');
    $acidDraft = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $acidBuffer->id,
        sourceKind: SpecSourceKind::ManufacturerLabel,
        sourceRef: 'Seachem Acid Buffer',
        evidenceQuote: '2 g na 80 l wody.',
        ean: '0000116032605',
        attributes: ['parameter' => 'ph', 'direction' => 'down'],
    ));
    app(VerifyRecordSpec::class)->handle($this->admin, $acidDraft);

    expect($specs->findByEan('000116032605'))->toHaveCount(1)
        ->and($specs->findByEan('000116032605')[0]->id)->toBe('CH0089');
});

it('maps fauna ranges and additional fields, and matches by nazwa_lac despite kb_id mismatch', function () {
    $report = app(ImportSpecsFromCsv::class)->handle($this->admin, $this->csvDir);

    $guppySpec = csvRecord(Area::Fauna, 'FN0001')->spec()->firstOrFail();
    expect($guppySpec->source_kind)->toBe(SpecSourceKind::Literature)
        ->and($guppySpec->attributes)->toEqual([
            'temp_c' => ['min' => 17.0, 'max' => 28.0],
            'ph' => ['min' => 7.0, 'max' => 8.5],
            'gh' => ['min' => 8.0, 'max' => 30.0],
            'litraz_min' => 41.0,
            'wielkosc_cm' => 6.0,
            'dieta' => 'wszystkozerny',
        ])
        ->and(array_keys($guppySpec->attributes))->toEqualCanonicalizing(['temp_c', 'ph', 'gh', 'litraz_min', 'wielkosc_cm', 'dieta']);

    expect($report->skippedColumns)->toEqual([
        'kategoria' => 11,
    ]);

    $warningsText = collect($report->warningItems)->pluck('message')->implode("\n");
    expect($warningsText)->toContain('Niezgodność kb_id dla Poecilia reticulata (FN0001): w CSV 999');
});

it('maps care packages, interval_days, warns on invalid EAN check digit, and supports dry-run via CLI', function () {
    $this->artisan('kb:specs-import', [
        'katalog' => $this->csvDir,
        '--by' => $this->admin->email,
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('Tryb --dry-run')
        ->expectsOutputToContain('Wpisy są w stanie Do weryfikacji')
        ->assertSuccessful();

    expect(RecordSpec::count())->toBe(0);

    $this->artisan('kb:specs-import', [
        'katalog' => $this->csvDir,
        '--by' => $this->admin->email,
    ])
        ->expectsOutputToContain('Pominięte kolumny')
        ->expectsOutputToContain('Wpisy są w stanie Do weryfikacji')
        ->assertSuccessful();

    $tropicaSpec = csvRecord(Area::Care, 'CH0038')->spec()->firstOrFail();
    expect($tropicaSpec->ean)->toBe('5703249615008')
        ->and($tropicaSpec->attributes['interval_days'])->toBe(7)
        ->and($tropicaSpec->attributes['packages'])->toHaveCount(2);

    $aquaSafeSpec = csvRecord(Area::Care, 'CH0050')->spec()->firstOrFail();
    expect($aquaSafeSpec->ean)->toBe('4004218736252')
        ->and($aquaSafeSpec->attributes['packages'])->toHaveCount(2);

    // niepoprawna cyfra kontrolna EAN generuje ostrzeżenie, ale nie blokuje zapisu szkicu
    $badCheckDir = csvTempDir([
        'gatunki-zakresy.csv' => "kb_id,nazwa_pl,nazwa_lac,temp_min,temp_max,ph_min,ph_max,gh_min,gh_max,kh_min,kh_max,litraz_min,wielkosc_cm,grupa_min,dieta,zrodla,uwagi\n",
        'produkty.csv' => implode("\n", [
            'kb_id,marka,produkt,kategoria,wariant,ilosc,jednostka,ean,dawka,na_litry,interwal_dni,zrodla,uwagi',
            'CH0047,JBL,Biotopol,uzdatniacz,250 ml,250,ml,4014162230020,10 ml,40,,https://www.zooplus.de/shop/jbl/1.md,zla cyfra kontrolna',
        ]),
    ]);

    $badCheckReport = app(ImportSpecsFromCsv::class)->handle($this->admin, $badCheckDir);
    expect($badCheckReport->created)->toBe(1)
        ->and(collect($badCheckReport->warningItems)->pluck('message')->implode("\n"))
        ->toContain('nieprawidłową cyfrę kontrolną');
});

it('rejects unauthorized actors and missing files without writing any specs', function () {
    $regularUser = aquarist(fishroom: true);

    expect(fn () => app(ImportSpecsFromCsv::class)->handle($regularUser, $this->csvDir))
        ->toThrow(AuthorizationException::class);

    $this->artisan('kb:specs-import', [
        'katalog' => $this->csvDir,
        '--by' => $regularUser->email,
    ])->assertFailed();

    $this->artisan('kb:specs-import', [
        'katalog' => $this->csvDir,
    ])->assertFailed();

    $this->artisan('kb:specs-import', [
        'katalog' => $this->csvDir.'/nieistniejacy',
        '--by' => $this->admin->email,
    ])->assertFailed();

    expect(RecordSpec::count())->toBe(0);
});

it('imports photo metadata as unverified, skips missing author or licence fields, reports automatic picks and stays idempotent', function () {
    $photosCsv = $this->csvDir.DIRECTORY_SEPARATOR.'zdjecia.csv';
    $beforeCount = Photo::count();

    $regularUser = aquarist(fishroom: true);
    $this->artisan('kb:photos-meta-import', [
        'plik' => $photosCsv,
        '--by' => $regularUser->email,
    ])->assertFailed();
    expect(Photo::count())->toBe($beforeCount);

    $report = app(ImportPhotoMetadataFromCsv::class)->handle($this->admin, $photosCsv);

    expect($report->created)->toBe(2)
        ->and($report->unchanged)->toBe(0)
        ->and($report->skipped)->toBe(3)
        ->and(Photo::count())->toBe($beforeCount + 2);

    $faunaPhoto = Photo::query()
        ->where('record_id', csvRecord(Area::Fauna, 'FN0091')->id)
        ->where('url', 'https://upload.wikimedia.org/wikipedia/commons/example/Trichogaster_lalius.jpg')
        ->sole();

    expect($faunaPhoto->verified)->toBeFalse()
        ->and($faunaPhoto->is_test)->toBeFalse()
        ->and($faunaPhoto->shop_id)->toBeNull()
        ->and($faunaPhoto->author)->toBe('Jan Kowalski')
        ->and($faunaPhoto->licence)->toBe('CC BY-SA 4.0 (https://creativecommons.org/licenses/by-sa/4.0)')
        ->and($faunaPhoto->isPubliclyVisible())->toBeFalse();

    $warningsText = collect($report->warningItems)->pluck('message')->implode("\n");
    expect($warningsText)->toContain('Wybór automatyczny dla FN0091');

    // powtórny import przez komendę nie tworzy duplikatów
    $this->artisan('kb:photos-meta-import', [
        'plik' => $photosCsv,
        '--by' => $this->admin->email,
    ])
        ->expectsOutputToContain('bez zmian')
        ->assertSuccessful();

    expect(Photo::count())->toBe($beforeCount + 2);
});

it('saves care packages and interval_days through the Filament RecordSpecResource form', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    $care = csvRecord(Area::Care, 'CH0048');

    $undoRepeaterFake = Repeater::fake();

    try {
        Livewire::test(CreateRecordSpec::class)
            ->set('data.record_id', $care->id)
            ->fillForm([
                'record_id' => $care->id,
                'source_kind' => SpecSourceKind::ManufacturerLabel->value,
                'source_ref' => 'Seachem Prime - etykieta',
                'evidence_quote' => 'Use 5 mL per 200 L every 7 days.',
                'ean' => '000116043403',
                'attributes' => [
                    'dose_amount' => 5,
                    'unit' => 'ml',
                    'dose_per_liters' => 200,
                    'interval_days' => 7,
                    'packages' => [
                        [
                            'label' => '50 ml',
                            'ean' => '000116043403',
                            'package_amount' => 50,
                            'unit' => 'ml',
                        ],
                        [
                            'label' => '100 ml',
                            'ean' => '000116043502',
                            'package_amount' => 100,
                            'unit' => 'ml',
                        ],
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();
    } finally {
        $undoRepeaterFake();
    }

    $spec = $care->spec()->firstOrFail();
    expect($spec->status)->toBe(RecordSpecStatus::Draft)
        ->and($spec->attributes['interval_days'])->toBe(7)
        ->and($spec->attributes['packages'])->toHaveCount(2)
        ->and($spec->attributes['packages'][0]['ean'])->toBe('000116043403');
});
