<?php

use App\Domain\Advisor\Actions\RunDrop;
use App\Domain\Advisor\Actions\RunTank;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TankProfile;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\ImportSpecsFromCsv;
use App\Domain\KnowledgeBase\Actions\SaveCatalogEntry;
use App\Domain\KnowledgeBase\Actions\SavePhoto;
use App\Domain\KnowledgeBase\Actions\SaveRecordSpec;
use App\Domain\KnowledgeBase\Actions\UploadSpeciesPhoto;
use App\Domain\KnowledgeBase\Actions\VerifyRecordSpec;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\SaveCatalogEntryData;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Settings\SettingVersion;
use App\Filament\Pages\VerificationQueue;
use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Filament\Resources\Entries\Pages\ViewEntry;
use App\Filament\Resources\Entries\RelationManagers\PhotosRelationManager;
use App\Filament\Resources\Entries\RelationManagers\SpecsRelationManager;
use App\Filament\Resources\RecordSpecs\Pages\CreateRecordSpec;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    app(ImportPackage::class)->handle(kbPackage());
    $this->admin = User::factory()->admin()->create();
});

function kbedEntry(Area $area, string $legacyId): Entry
{
    return Entry::query()
        ->inActiveBatch()
        ->whereHas('record', fn ($q) => $q->where('area', $area->value)->where('legacy_id', $legacyId))
        ->with(['record', 'description'])
        ->firstOrFail();
}

it('validates new fauna specification fields including closed diet list and numeric bounds', function () {
    $fauna = kbedEntry(Area::Fauna, 'FN0001')->record;

    $valid = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $fauna->id,
        sourceKind: SpecSourceKind::Literature,
        sourceRef: 'SeriouslyFish: Poecilia reticulata',
        evidenceQuote: 'Minimum tank 45 L, size 6 cm, group 5, omnivore.',
        ean: null,
        attributes: [
            'litraz_min' => 45,
            'wielkosc_cm' => 6.5,
            'grupa_min' => 5,
            'dieta' => 'wszystkozerny',
        ],
    ));

    expect($valid->status)->toBe(RecordSpecStatus::Draft)
        ->and($valid->attributes['litraz_min'])->toEqual(45.0)
        ->and($valid->attributes['wielkosc_cm'])->toEqual(6.5)
        ->and($valid->attributes['grupa_min'])->toBe(5)
        ->and($valid->attributes['dieta'])->toBe('wszystkozerny');

    $invalidCases = [
        ['dieta' => 'nieznana_dieta'],
        ['litraz_min' => 0],
        ['wielkosc_cm' => -2],
        ['grupa_min' => 0],
        ['grupa_min' => '3.5'],
    ];

    foreach ($invalidCases as $badAttributes) {
        expect(fn () => app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
            recordId: $fauna->id,
            sourceKind: SpecSourceKind::Literature,
            sourceRef: 'SeriouslyFish',
            evidenceQuote: 'Cytat testowy.',
            ean: null,
            attributes: $badAttributes,
        )))->toThrow(ValidationException::class);
    }
});

it('imports new fauna CSV columns as drafts and skips rows with invalid diet or decimal comma', function () {
    $dir = storage_path('framework/testing/kbed-csv-'.bin2hex(random_bytes(6)));
    mkdir($dir, 0777, true);
    file_put_contents($dir.DIRECTORY_SEPARATOR.'gatunki-zakresy.csv', implode("\n", [
        'kb_id,nazwa_pl,nazwa_lac,temp_min,temp_max,ph_min,ph_max,gh_min,gh_max,kh_min,kh_max,litraz_min,wielkosc_cm,grupa_min,dieta,zrodla,uwagi',
        '1,Gupik Pawie Oczko,Poecilia reticulata,18,28,7.0,8.5,8,30,,,54,5.5,6,wszystkozerny,https://www.seriouslyfish.com/species/poecilia-reticulata/,ok',
        '2,Gupik Endlera,Poecilia wingei,20,28,7.0,8.5,15,35,,,40,3.5,6,kosmiczna,https://www.seriouslyfish.com/species/poecilia-wingei/,zla dieta',
        '3,Molinezja Ostrousta,Poecilia sphenops,22,28,7.2,8.5,10,30,,,80,"10,5",4,roslinozerny,https://www.seriouslyfish.com/species/poecilia-sphenops/,przecinek',
    ]));
    file_put_contents($dir.DIRECTORY_SEPARATOR.'produkty.csv', "kb_id,marka,produkt,kategoria,wariant,ilosc,jednostka,ean,dawka,na_litry,interwal_dni,zrodla,uwagi\n");

    $report = app(ImportSpecsFromCsv::class)->handle($this->admin, $dir);

    expect($report->created)->toBe(1)
        ->and($report->skipped)->toBe(2);

    $spec = kbedEntry(Area::Fauna, 'FN0001')->record->spec()->firstOrFail();
    expect($spec->status)->toBe(RecordSpecStatus::Draft)
        ->and($spec->attributes['litraz_min'])->toEqual(54.0)
        ->and($spec->attributes['wielkosc_cm'])->toEqual(5.5)
        ->and($spec->attributes['grupa_min'])->toBe(6)
        ->and($spec->attributes['dieta'])->toBe('wszystkozerny')
        ->and(kbedEntry(Area::Fauna, 'FN0002')->record->spec()->exists())->toBeFalse()
        ->and(kbedEntry(Area::Fauna, 'FN0003')->record->spec()->exists())->toBeFalse();
});

it('creates and edits catalog records in admin with import-compatible validation, audit log and specs relation manager', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    // błędny prefiks ID jest odrzucany
    Livewire::test(CreateEntry::class)
        ->fillForm([
            'area' => Area::Fauna->value,
            'legacy_id' => 'FL9991',
            'name_pl' => 'Błędny rekord',
        ])
        ->call('create')
        ->assertHasFormErrors(['legacy_id']);

    // tworzenie poprawnego rekordu fauny
    Livewire::test(CreateEntry::class)
        ->fillForm([
            'area' => Area::Fauna->value,
            'legacy_id' => 'FN9901',
            'name_pl' => 'Razbora testowa',
            'name_latin' => 'Trigonostigma testacea',
            'fields' => [
                'Typ' => 'Ryba',
                'Region' => 'Azja',
                'fauna_wielkosc' => 'Mała (3-5 cm)',
                'Temperatura' => 'Grzałka często (22-25,5)',
                'pH' => ['Woda kwaśna (poniżej 6.8)', 'Woda obojętna (6.8 - 7.5)'],
                'Temperament' => 'Spokojny',
                'fauna_strefa' => 'Środkowa',
                'WielkośćAkwarium' => ['Małe (40L - 100L)'],
                'TypAkwarium' => ['Ogólne / Towarzyskie', 'Roślinne'],
            ],
            'description_body' => "Spokojna ryba ławicowa \u{2014} woda 22\u{2013}25°C.",
            'description_source_ref' => 'Redakcja testowa',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = kbedEntry(Area::Fauna, 'FN9901');
    expect($created->name_pl)->toBe('Razbora testowa')
        ->and($created->name_latin)->toBe('Trigonostigma testacea')
        ->and($created->fields['Typ'])->toBe('Ryba')
        ->and($created->tokens['pH'])->toBe(['Woda kwaśna (poniżej 6.8)', 'Woda obojętna (6.8 - 7.5)'])
        ->and($created->description?->body)->toBe('Spokojna ryba ławicowa, woda 22-25°C.')
        ->and(app(Catalog::class)->find(Area::Fauna, 'FN9901')?->name)->toBe('Razbora testowa');

    // duplikat ID z rejestru jest odrzucany
    expect(fn () => app(SaveCatalogEntry::class)->handle($this->admin, new SaveCatalogEntryData(
        area: Area::Fauna,
        legacyId: 'FN9901',
        namePl: 'Duplikat',
    )))->toThrow(ValidationException::class);

    // edycja rekordu w Filament
    Livewire::test(EditEntry::class, ['record' => $created->getKey()])
        ->fillForm([
            'name_pl' => 'Razbora testowa zaktualizowana',
            'name_latin' => 'Trigonostigma testacea',
            'fields' => [
                'Typ' => 'Ryba',
                'Region' => 'Azja Południowo-Wschodnia',
                'fauna_wielkosc' => 'Nano (do 3 cm)',
                'Temperatura' => 'Grzałka często (22-25,5)',
                'pH' => ['Woda kwaśna (poniżej 6.8)'],
                'Temperament' => 'Spokojny',
                'fauna_strefa' => 'Środkowa',
                'WielkośćAkwarium' => ['Nano (< 40L)', 'Małe (40L - 100L)'],
                'TypAkwarium' => ['Roślinne'],
            ],
            'description_body' => 'Zaktualizowany opis razbory.',
            'description_source_ref' => 'Redakcja v2',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $created->refresh()->load('description');
    expect($created->name_pl)->toBe('Razbora testowa zaktualizowana')
        ->and($created->fields['Wielkość'])->toBe('Nano (do 3 cm)')
        ->and($created->description?->body)->toBe('Zaktualizowany opis razbory.');

    expect(Activity::query()
        ->where('log_name', 'catalog_records')
        ->where('subject_id', $created->record_id)
        ->pluck('event')
        ->all())->toBe(['created', 'updated']);

    // RelationManager specyfikacji na stronie rekordu: najpierw przycisk dodania, potem lista i edycja
    Livewire::test(SpecsRelationManager::class, ['ownerRecord' => $created, 'pageClass' => ViewEntry::class])
        ->assertOk()
        ->assertActionVisible(TestAction::make('addSpec')->table());

    // CreateRecordSpec wypełnia record_id z parametru zapytania
    Livewire::withQueryParams(['record_id' => (string) $created->record_id])
        ->test(CreateRecordSpec::class)
        ->assertSet('data.record_id', $created->record_id);

    $spec = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $created->record_id,
        sourceKind: SpecSourceKind::Literature,
        sourceRef: 'SeriouslyFish',
        evidenceQuote: 'Minimum tank 40 L.',
        ean: null,
        attributes: ['litraz_min' => 40, 'dieta' => 'mikrodrapieznik'],
    ));

    Livewire::test(SpecsRelationManager::class, ['ownerRecord' => $created, 'pageClass' => ViewEntry::class])
        ->assertCanSeeTableRecords([$spec])
        ->assertActionHidden(TestAction::make('addSpec')->table())
        ->assertActionVisible(TestAction::make('editSpec')->table($spec));
});

it('keeps photos without licence non-public, enforces MIME and size settings, and verifies with separate button', function () {
    $plant = kbedEntry(Area::Flora, 'FL0001');

    // zdjęcie bez licencji (nawet oznaczone jako verified) nie jest publiczne
    $unlicensed = Photo::create([
        'record_id' => $plant->record_id,
        'url' => '/storage/photos/species/no-licence.jpg',
        'author' => 'Autor bez licencji',
        'licence' => null,
        'verified' => true,
        'verified_at' => now(),
        'is_test' => false,
    ]);

    expect($unlicensed->isPubliclyVisible(false))->toBeFalse()
        ->and(app(Catalog::class)->find(Area::Flora, 'FL0001')?->photos)->toBe([]);

    $this->get(route('catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertDontSee('no-licence.jpg')
        ->assertSee('Zdjęcie w przygotowaniu');

    $this->getJson(route('api.v1.catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertJsonPath('data.photos', []);

    // ustawienie dozwolonych typów MIME blokuje JPEG, gdy dozwolony jest tylko PNG
    shopSetting(SettingKey::SpeciesPhotoAllowedMimes, ['image/png']);
    $jpgPath = UploadedFile::fake()->image('blocked.jpg', 200, 150)->store('photos/species', 'public');

    expect(fn () => app(SavePhoto::class)->handle($this->admin, $plant->record, [
        'file_path' => $jpgPath,
        'author' => 'Jan',
        'licence' => 'CC BY 4.0',
    ]))->toThrow(ValidationException::class);

    expect(fn () => app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $this->admin,
        record: $plant->record,
        filePath: $jpgPath,
        author: 'Jan',
        licence: 'CC BY 4.0',
        isTest: false,
    )))->toThrow(ValidationException::class);

    // przywrócenie domyślnych MIME i wgranie pliku przez PhotosRelationManager jako niezweryfikowanego
    SettingVersion::create([
        'key' => SettingKey::SpeciesPhotoAllowedMimes->value,
        'value' => ['image/jpeg', 'image/png', 'image/webp'],
        'effective_from' => now()->subSeconds(5),
        'reason' => 'test',
    ]);
    app(Settings::class)->forget(SettingKey::SpeciesPhotoAllowedMimes);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    $page = Livewire::test(PhotosRelationManager::class, ['ownerRecord' => $plant, 'pageClass' => ViewEntry::class])
        ->callAction(TestAction::make('add')->table(), [
            'file_path' => UploadedFile::fake()->image('rotala-ok.png', 300, 200),
            'author' => 'Maria Nowak',
            'licence' => null,
            'source_url' => 'https://example.test/rotala',
            'verified' => false,
        ])
        ->assertHasNoActionErrors();

    $uploaded = Photo::query()
        ->where('record_id', $plant->record_id)
        ->where('id', '!=', $unlicensed->id)
        ->sole();

    expect($uploaded->verified)->toBeFalse()
        ->and($uploaded->isPubliclyVisible(false))->toBeFalse()
        ->and(app(Catalog::class)->find(Area::Flora, 'FL0001')?->photos)->toBe([]);

    // weryfikacja osobnym przyciskiem wymaga licencji i po jej podaniu zdjęcie staje się publiczne
    $page->callAction(TestAction::make('verify')->table($uploaded), [
        'author' => 'Maria Nowak',
        'licence' => 'CC BY-SA 4.0',
        'source_url' => 'https://example.test/rotala',
    ])->assertHasNoActionErrors();

    $uploaded->refresh();
    expect($uploaded->verified)->toBeTrue()
        ->and($uploaded->licence)->toBe('CC BY-SA 4.0')
        ->and($uploaded->isPubliclyVisible(false))->toBeTrue()
        ->and(app(Catalog::class)->find(Area::Flora, 'FL0001')?->photos)->toHaveCount(1);

    $this->get(route('catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertSee($uploaded->file_path)
        ->assertSee('Licencja: CC BY-SA 4.0');
});

it('shows draft specs and unverified photos in the verification queue with area filtering and inline verification', function () {
    $fauna = kbedEntry(Area::Fauna, 'FN0001')->record;
    $flora = kbedEntry(Area::Flora, 'FL0001')->record;

    $faunaSpec = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $fauna->id,
        sourceKind: SpecSourceKind::Literature,
        sourceRef: 'SeriouslyFish',
        evidenceQuote: 'Minimum tank 45 L.',
        ean: null,
        attributes: ['litraz_min' => 45, 'dieta' => 'wszystkozerny'],
    ));

    $floraPhotoWithLicence = Photo::create([
        'record_id' => $flora->id,
        'url' => '/storage/photos/species/flora-queue.jpg',
        'author' => 'Autor Flory',
        'licence' => 'CC BY 4.0',
        'verified' => false,
        'is_test' => false,
    ]);

    $floraPhotoNoLicence = Photo::create([
        'record_id' => $flora->id,
        'url' => '/storage/photos/species/flora-no-licence.jpg',
        'author' => 'Autor Bez Licencji',
        'licence' => null,
        'verified' => false,
        'is_test' => false,
    ]);

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    $component = Livewire::test(VerificationQueue::class)
        ->assertOk()
        ->assertSee('FN0001')
        ->assertSee('FL0001')
        ->set('area', Area::Flora->value)
        ->assertSee('FL0001')
        ->assertDontSee('FN0001')
        ->set('area', Area::Fauna->value)
        ->assertSee('FN0001')
        ->assertDontSee('FL0001')
        ->set('area', '');

    // weryfikacja zdjęcia bez licencji zostaje zablokowana
    $component->call('verifyPhoto', $floraPhotoNoLicence->id);
    expect($floraPhotoNoLicence->refresh()->verified)->toBeFalse();

    // weryfikacja zdjęcia z licencją oraz specyfikacji z prawdziwym cytatem kończy się sukcesem
    $component->call('verifyPhoto', $floraPhotoWithLicence->id);
    $component->call('verifySpec', $faunaSpec->id);

    expect($floraPhotoWithLicence->refresh()->verified)->toBeTrue()
        ->and($faunaSpec->refresh()->status)->toBe(RecordSpecStatus::Verified);
});

it('enforces editor permissions via ResolveAccess and Policies for entries, photos and verification queue', function () {
    $access = app(ResolveAccess::class);
    $regular = aquarist(fishroom: true);
    $suspendedAdmin = User::factory()->admin()->create(['suspended_at' => now()]);
    $entry = kbedEntry(Area::Fauna, 'FN0001');
    $photo = Photo::create([
        'record_id' => $entry->record_id,
        'url' => '/storage/photos/species/policy-test.jpg',
        'author' => 'Autor',
        'licence' => 'CC BY 4.0',
        'verified' => false,
    ]);

    expect($access->handle($this->admin, Feature::KnowledgeBaseEdit)->allowed)->toBeTrue()
        ->and($access->handle($regular, Feature::KnowledgeBaseEdit)->allowed)->toBeFalse()
        ->and($access->handle($suspendedAdmin, Feature::KnowledgeBaseEdit)->allowed)->toBeFalse()
        ->and(Gate::forUser($this->admin)->allows('create', Entry::class))->toBeTrue()
        ->and(Gate::forUser($this->admin)->allows('update', $entry))->toBeTrue()
        ->and(Gate::forUser($this->admin)->allows('verify', $photo))->toBeTrue()
        ->and(Gate::forUser($regular)->allows('create', Entry::class))->toBeFalse()
        ->and(Gate::forUser($regular)->allows('update', $entry))->toBeFalse()
        ->and(Gate::forUser($regular)->allows('verify', $photo))->toBeFalse()
        ->and(Gate::forUser($suspendedAdmin)->allows('create', Entry::class))->toBeFalse()
        ->and(Gate::forUser($suspendedAdmin)->allows('verify', $photo))->toBeFalse();

    expect(fn () => app(SaveCatalogEntry::class)->handle($regular, new SaveCatalogEntryData(
        area: Area::Fauna,
        legacyId: 'FN9990',
        namePl: 'Brak dostępu',
    )))->toThrow(AuthorizationException::class);

    expect(fn () => app(ApprovePhotos::class)->handle($regular, [$photo->id], requireAttribution: true))
        ->toThrow(AuthorizationException::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs($regular, 'admin');
    Livewire::test(CreateEntry::class)->assertForbidden();
    Livewire::test(EditEntry::class, ['record' => $entry->getKey()])->assertForbidden();
    Livewire::test(VerificationQueue::class)->assertForbidden();

    $this->actingAs($suspendedAdmin, 'admin');
    Livewire::test(CreateEntry::class)->assertForbidden();
    Livewire::test(VerificationQueue::class)->assertForbidden();
});

it('hides unverified fauna fields in Advisor and API v1 showing brak danych, and exposes them only after verification', function () {
    $user = aquarist(fishroom: true);
    $tank = tankFor($user, 'Testowy');
    $tankProfile = new TankProfile($tank->size_band, $tank->fish_size_band, $tank->temp_band, $tank->ph_band, $tank->type->value);
    $tankRanking = app(RunTank::class)->handle($tankProfile);
    $tankTopId = $tankRanking->topGroup()[0]->record->id;
    $tankTopRecord = kbedEntry(Area::Fauna, $tankTopId)->record;

    $dropProfile = new TankProfile(TankBand::Nano);
    $dropRanking = app(RunDrop::class)->handle($dropProfile);
    $dropTopId = $dropRanking->top()->record->id;

    // zapisujemy szkic specyfikacji z bardzo charakterystycznymi wartościami
    $draftSpec = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $tankTopRecord->id,
        sourceKind: SpecSourceKind::Literature,
        sourceRef: 'SeriouslyFish test',
        evidenceQuote: 'Minimum tank 123 L, size 8.5 cm, group 7, carnivore.',
        ean: null,
        attributes: [
            'litraz_min' => 123,
            'wielkosc_cm' => 8.5,
            'grupa_min' => 7,
            'dieta' => 'miesozerny',
        ],
    ));

    expect(app(StructuredSpecs::class)->find(Area::Fauna, $tankTopId))->toBeNull();

    // Karta produktu ukrywa szkic i pokazuje „brak danych”
    $this->get(route('catalog.show', ['fauna', $tankTopId]))
        ->assertOk()
        ->assertSee('Minimalny litraż')
        ->assertSee('brak danych')
        ->assertDontSee('123 l')
        ->assertDontSee('8,5 cm')
        ->assertDontSee('7 szt.')
        ->assertDontSee('Mięsożerna');

    // Doradca Tank ukrywa szkic i pokazuje „brak danych”
    $this->actingAs($user)
        ->get(route('advisor.tank', ['tank' => $tank->id, 'card' => $tankTopId]))
        ->assertOk()
        ->assertSee('Minimalny litraż')
        ->assertSee('brak danych')
        ->assertDontSee('123 l')
        ->assertDontSee('8,5 cm')
        ->assertDontSee('7 szt.')
        ->assertDontSee('Mięsożerna');

    // API v1 ukrywa szkic i zwraca brak danych w polach display
    $this->getJson(route('api.v1.catalog.show', ['fauna', $tankTopId]))
        ->assertOk()
        ->assertJsonPath('data.specs.verified', false)
        ->assertJsonPath('data.specs.litraz_min', null)
        ->assertJsonPath('data.specs.wielkosc_cm', null)
        ->assertJsonPath('data.specs.grupa_min', null)
        ->assertJsonPath('data.specs.dieta', null)
        ->assertJsonPath('data.specs.dieta_label', 'brak danych')
        ->assertJsonPath('data.specs.display.litraz_min', 'brak danych')
        ->assertJsonPath('data.specs.display.wielkosc_cm', 'brak danych')
        ->assertJsonPath('data.specs.display.grupa_min', 'brak danych')
        ->assertJsonPath('data.specs.display.dieta', 'brak danych')
        ->assertJsonPath('data.specs.evidence', null);

    // Weryfikacja specyfikacji udostępnia wartości w karcie, Doradcy i API v1
    app(VerifyRecordSpec::class)->handle($this->admin, $draftSpec);

    $this->get(route('catalog.show', ['fauna', $tankTopId]))
        ->assertOk()
        ->assertSee('123 l')
        ->assertSee('8,5 cm')
        ->assertSee('7 szt.')
        ->assertSee('Mięsożerna');

    $this->actingAs($user)
        ->get(route('advisor.tank', ['tank' => $tank->id, 'card' => $tankTopId]))
        ->assertOk()
        ->assertSee('123 l')
        ->assertSee('8,5 cm')
        ->assertSee('7 szt.')
        ->assertSee('Mięsożerna');

    $this->getJson(route('api.v1.catalog.show', ['fauna', $tankTopId]))
        ->assertOk()
        ->assertJsonPath('data.specs.verified', true)
        ->assertJsonPath('data.specs.litraz_min', 123)
        ->assertJsonPath('data.specs.wielkosc_cm', 8.5)
        ->assertJsonPath('data.specs.grupa_min', 7)
        ->assertJsonPath('data.specs.dieta', 'miesozerny')
        ->assertJsonPath('data.specs.dieta_label', 'Mięsożerna')
        ->assertJsonPath('data.specs.display.litraz_min', '123 l')
        ->assertJsonPath('data.specs.display.wielkosc_cm', '8,5 cm')
        ->assertJsonPath('data.specs.display.grupa_min', '7 szt.')
        ->assertJsonPath('data.specs.display.dieta', 'Mięsożerna')
        ->assertJsonPath('data.specs.evidence.quote', 'Minimum tank 123 L, size 8.5 cm, group 7, carnivore.');

    // Szybki dobór (/dobor) dla gościa: szkic ukryty, a po weryfikacji częściowej brakujące pola nadal pokazują „brak danych”
    $dropRecord = kbedEntry(Area::Fauna, $dropTopId)->record;
    $dropSpec = app(SaveRecordSpec::class)->handle($this->admin, new SaveRecordSpecData(
        recordId: $dropRecord->id,
        sourceKind: SpecSourceKind::Literature,
        sourceRef: 'SeriouslyFish drop',
        evidenceQuote: 'Minimum tank 35 L, omnivore.',
        ean: null,
        attributes: [
            'litraz_min' => 35,
            'dieta' => 'roslinozerny',
        ],
    ));

    shopSetting(SettingKey::DropFreeSelections, 5);
    auth()->logout();
    $this->post(route('drop.run'), ['size' => TankBand::Nano->value, 'reveal' => 1])
        ->assertOk()
        ->assertSee('brak danych')
        ->assertDontSee('35 l')
        ->assertDontSee('Roślinożerna');

    app(VerifyRecordSpec::class)->handle($this->admin, $dropSpec);

    $this->post(route('drop.run'), ['size' => TankBand::Nano->value, 'reveal' => 1])
        ->assertOk()
        ->assertSee('35 l')
        ->assertSee('Roślinożerna')
        ->assertSee('brak danych');
});
