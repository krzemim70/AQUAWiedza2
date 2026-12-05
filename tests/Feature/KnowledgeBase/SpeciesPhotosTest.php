<?php

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\ImportSpeciesPhotoFromUrl;
use App\Domain\KnowledgeBase\Actions\UploadSpeciesPhoto;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\ImportSpeciesPhotoFromUrlData;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Pages\SpeciesPhotos;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    app(ImportPackage::class)->handle(kbPackage());
    $this->admin = User::factory()->admin()->create();
});

function activeEntry(Area $area, string $legacyId): Entry
{
    return Entry::query()
        ->inActiveBatch()
        ->whereHas('record', fn ($q) => $q->where('area', $area->value)->where('legacy_id', $legacyId))
        ->firstOrFail();
}

it('shows all active species without photos, coverage counter, filters and name search', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $rotala = activeEntry(Area::Flora, 'FL0001');
    $filter = activeEntry(Area::Equipment, 'SP0001');
    $care = activeEntry(Area::Care, 'CH0001');

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    Livewire::test(SpeciesPhotos::class)
        ->assertOk()
        ->assertSee('0 z 612 gatunków ma zdjęcie')
        ->assertSee('brak zdjęcia')
        ->assertCanSeeTableRecords([$guppy])
        ->filterTable('area', Area::Flora->value)
        ->assertCanSeeTableRecords([$rotala])
        ->assertCanNotSeeTableRecords([$guppy])
        ->filterTable('area', Area::Equipment->value)
        ->assertCanSeeTableRecords([$filter])
        ->filterTable('area', Area::Care->value)
        ->assertCanSeeTableRecords([$care])
        ->resetTableFilters()
        ->searchTable('Poecilia reticulata')
        ->assertCanSeeTableRecords([$guppy])
        ->searchTable('Rotala okrągłolistna')
        ->assertCanSeeTableRecords([$rotala]);
});

it('uploads a test photo via Filament action, preserves history and selects current photo by priority', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $rotala = activeEntry(Area::Flora, 'FL0001');

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    // Wgranie pierwszego zdjęcia testowego (importowane FN0001 nie ma flagi testowej ani weryfikacji)
    Livewire::test(SpeciesPhotos::class)
        ->callTableAction('uploadPhoto', $guppy, data: [
            'file_path' => UploadedFile::fake()->image('gupik-test-1.jpg', 320, 240),
            'is_test' => true,
        ])
        ->assertHasNoTableActionErrors()
        ->assertSee('1 z 612 gatunków ma zdjęcie');

    $firstTest = Photo::query()
        ->where('record_id', $guppy->record_id)
        ->where('is_test', true)
        ->sole();

    expect($firstTest->verified)->toBeFalse()
        ->and($firstTest->is_test)->toBeTrue()
        ->and($firstTest->file_path)->toStartWith('photos/species/')
        ->and(Storage::disk('public')->exists($firstTest->file_path))->toBeTrue();

    // Wgranie drugiego zdjęcia testowego dla tego samego gatunku nie kasuje pierwszego
    Livewire::test(SpeciesPhotos::class)
        ->callTableAction('uploadPhoto', $guppy, data: [
            'file_path' => UploadedFile::fake()->image('gupik-test-2.png', 400, 300),
            'author' => 'Jan Nowak',
            'licence' => 'CC BY-SA 4.0',
            'source_url' => 'https://example.test/gupik',
            'is_test' => true,
        ])
        ->assertHasNoTableActionErrors();

    $testPhotos = Photo::query()
        ->where('record_id', $guppy->record_id)
        ->where('is_test', true)
        ->orderBy('id')
        ->get();

    expect($testPhotos)->toHaveCount(2)
        ->and(Storage::disk('public')->exists($firstTest->file_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($testPhotos[1]->file_path))->toBeTrue();

    // Zdjęcie testowe jest domyślnie ukryte; po włączeniu ustawienia bieżące zdjęcie to najnowsze testowe
    expect(app(Catalog::class)->find(Area::Fauna, 'FN0001')?->photos)->toBe([]);

    shopSetting(SettingKey::ShowTestPhotos, true);
    $card = app(Catalog::class)->find(Area::Fauna, 'FN0001');
    expect($card?->photos[0]['url'])->toBe($testPhotos[1]->publicUrl())
        ->and($card?->photos[0]['is_test'])->toBeTrue();

    // Filtr „bez zdjęcia” i filtr statusu „testowe”
    Livewire::test(SpeciesPhotos::class)
        ->filterTable('without_photo')
        ->assertCanNotSeeTableRecords([$guppy])
        ->resetTableFilters()
        ->filterTable('status', 'test')
        ->assertCanSeeTableRecords([$guppy])
        ->assertCanNotSeeTableRecords([$rotala]);
});

it('shows test photo with caption on public species card and creator bundle when enabled, and hides it when disabled', function () {
    $rotalaRecord = Record::query()->where('area', Area::Flora->value)->where('legacy_id', 'FL0001')->firstOrFail();
    $filePath = UploadedFile::fake()->image('rotala.webp', 400, 300)->store('photos/species', 'public');

    app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $this->admin,
        record: $rotalaRecord,
        filePath: $filePath,
        isTest: true,
    ));

    // Domyślnie ustawienie „Pokazuj zdjęcia testowe na stronach publicznych” jest wyłączone
    $this->get(route('catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertDontSee($filePath)
        ->assertSee('images/aikwarium-akwarium-800.jpg')
        ->assertSee('Zdjęcie poglądowe akwarium z roślinami');

    $bundle = app(CreatorBundle::class);
    $versionDefaultDisabled = $bundle->currentVersion();
    $payloadDefaultDisabled = $this->get(route('creator.bundle', ['version' => $versionDefaultDisabled]))->assertOk()->json();
    $floraItemDefaultDisabled = collect($payloadDefaultDisabled['flora'])->firstWhere('id', 'FL0001');

    expect($floraItemDefaultDisabled['thumb'])->toBeNull()
        ->and($floraItemDefaultDisabled['thumbIsTest'])->toBeFalse();

    // Włączenie ustawienia pokazuje zdjęcie testowe na karcie gatunku i w pakiecie kreatora
    app(ChangeSetting::class)->handle(new ChangeSettingData(
        actor: $this->admin,
        key: SettingKey::ShowTestPhotos,
        value: true,
        reason: 'Podgląd roboczy zdjęć',
        effectiveFrom: now()->subSeconds(5),
    ));

    $this->get(route('catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertSee($filePath)
        ->assertSee('Zdjęcie poglądowe');

    $versionEnabled = $bundle->currentVersion();
    expect($versionEnabled)->not->toBe($versionDefaultDisabled);
    $payloadEnabled = $this->get(route('creator.bundle', ['version' => $versionEnabled]))->assertOk()->json();
    $floraItemEnabled = collect($payloadEnabled['flora'])->firstWhere('id', 'FL0001');

    expect($floraItemEnabled['thumb'])->not->toBeNull()
        ->and($floraItemEnabled['thumbIsTest'])->toBeTrue();

    // Wyłączenie ustawienia ukrywa zdjęcie testowe i przywraca zastępnik
    app(ChangeSetting::class)->handle(new ChangeSettingData(
        actor: $this->admin,
        key: SettingKey::ShowTestPhotos,
        value: false,
        reason: 'Start produkcyjny',
    ));

    $this->get(route('catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertDontSee($filePath)
        ->assertSee('images/aikwarium-akwarium-800.jpg')
        ->assertSee('Zdjęcie poglądowe akwarium z roślinami');

    $versionDisabled = $bundle->currentVersion();
    expect($versionDisabled)->not->toBe($versionEnabled);

    $payloadDisabled = $this->get(route('creator.bundle', ['version' => $versionDisabled]))->assertOk()->json();
    $floraItemDisabled = collect($payloadDisabled['flora'])->firstWhere('id', 'FL0001');

    expect($floraItemDisabled['thumb'])->toBeNull()
        ->and($floraItemDisabled['thumbIsTest'])->toBeFalse();
});

it('requires author and licence to approve a test photo as verified and prefers verified over newer test photos', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $testFile = UploadedFile::fake()->image('gupik-do-zatwierdzenia.jpg', 300, 200)->store('photos/species', 'public');

    $testPhoto = app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $this->admin,
        record: $guppy->record,
        filePath: $testFile,
        isTest: true,
    ));

    // Brak autora i licencji blokuje zatwierdzenie w akcji domenowej
    expect(fn () => app(ApprovePhotos::class)->handle($this->admin, [$testPhoto->id], requireAttribution: true))
        ->toThrow(ValidationException::class);

    expect($testPhoto->refresh()->verified)->toBeFalse();

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    Livewire::test(SpeciesPhotos::class)
        ->assertTableActionVisible('approvePhoto', $guppy)
        ->callTableAction('approvePhoto', $guppy, data: [
            'author' => 'Anna Zielińska',
            'licence' => 'CC BY 4.0',
            'source_url' => 'https://example.test/autor',
        ])
        ->assertHasNoTableActionErrors()
        ->assertTableActionHidden('approvePhoto', $guppy);

    $testPhoto->refresh();
    expect($testPhoto->verified)->toBeTrue()
        ->and($testPhoto->is_test)->toBeFalse()
        ->and($testPhoto->author)->toBe('Anna Zielińska')
        ->and($testPhoto->licence)->toBe('CC BY 4.0');

    // Po zatwierdzeniu wgranie nowego testowego zdjęcia nie zastępuje zweryfikowanego
    $newerTestFile = UploadedFile::fake()->image('gupik-nowy-test.jpg', 300, 200)->store('photos/species', 'public');
    app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $this->admin,
        record: $guppy->record,
        filePath: $newerTestFile,
        isTest: true,
    ));

    $card = app(Catalog::class)->find(Area::Fauna, 'FN0001');
    expect($card?->photos[0]['url'])->toBe($testPhoto->publicUrl())
        ->and($card?->photos[0]['is_test'])->toBeFalse();

    $this->get(route('catalog.show', ['fauna', 'FN0001']))
        ->assertOk()
        ->assertSee('Autor zdjęcia: Anna Zielińska')
        ->assertDontSee('Zdjęcie poglądowe');
});

it('forbids users without admin knowledge permissions from viewing or uploading species photos', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $user = aquarist(fishroom: true);
    $suspendedAdmin = User::factory()->admin()->create(['suspended_at' => now()]);

    expect(fn () => app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $user,
        record: $guppy->record,
        filePath: 'photos/species/fake.jpg',
    )))->toThrow(AuthorizationException::class);

    expect(fn () => app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $suspendedAdmin,
        record: $guppy->record,
        filePath: 'photos/species/fake.jpg',
    )))->toThrow(AuthorizationException::class);

    $this->actingAs($user)->get('/admin/zdjecia-gatunkow')->assertForbidden();

    Filament::setCurrentPanel('admin');
    $this->actingAs($user, 'admin');
    Livewire::test(SpeciesPhotos::class)->assertForbidden();

    $this->actingAs($suspendedAdmin, 'admin');
    Livewire::test(SpeciesPhotos::class)->assertForbidden();
});

it('imports a test photo from URL via Filament action, auto-fills source_url and stores local file', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $jpegBytes = file_get_contents(public_path('images/aikwarium-akwarium-800.jpg'));
    $imageUrl = 'https://1.1.1.1/zdjecia/gupik-nazwa-z-url.jpg';

    Http::preventStrayRequests()->fake([
        $imageUrl => Http::response('', 302, ['Location' => '?format=jpeg']),
        $imageUrl.'?format=jpeg' => Http::response($jpegBytes, 200, ['Content-Type' => 'image/jpeg']),
    ]);

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    $component = Livewire::test(SpeciesPhotos::class)->mountTableAction('uploadPhoto', $guppy);
    expect($component->effects['partials']['action-modals'])->toContain('Używaj zdjęć, do których masz prawa albo zgodę autora (np. sklepu). Zapisz autora i licencję — bez nich zdjęcie nie może zostać zweryfikowane.');

    $component
        ->set('mountedActions.0.data.source_type', 'url')
        ->set('mountedActions.0.data.image_url', $imageUrl)
        ->assertTableActionDataSet([
            'source_url' => $imageUrl,
            'is_test' => true,
        ])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('1 z 612 gatunków ma zdjęcie');

    Http::assertSentCount(2);

    $photo = Photo::query()
        ->where('record_id', $guppy->record_id)
        ->where('is_test', true)
        ->sole();

    expect($photo->verified)->toBeFalse()
        ->and($photo->is_test)->toBeTrue()
        ->and($photo->source_url)->toBe($imageUrl)
        ->and($photo->file_path)->toStartWith('photos/species/')
        ->and($photo->file_path)->toEndWith('.jpg')
        ->and($photo->file_path)->not->toContain('gupik-nazwa-z-url')
        ->and($photo->publicUrl())->not->toContain('1.1.1.1')
        ->and(Storage::disk('public')->exists($photo->file_path))->toBeTrue();
});

it('requires either file or URL depending on selected source in upload modal', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    Livewire::test(SpeciesPhotos::class)
        ->callTableAction('uploadPhoto', $guppy, data: [
            'source_type' => 'file',
        ])
        ->assertHasTableActionErrors(['file_path' => 'required']);

    Livewire::test(SpeciesPhotos::class)
        ->callTableAction('uploadPhoto', $guppy, data: [
            'source_type' => 'url',
        ])
        ->assertHasTableActionErrors(['image_url' => 'required']);
});

it('rejects private, loopback, link-local, localhost and non-http URLs when importing photo', function (string $blockedUrl) {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $photoCount = Photo::query()->where('record_id', $guppy->record_id)->count();

    Http::fake();

    expect(fn () => app(ImportSpeciesPhotoFromUrl::class)->handle(new ImportSpeciesPhotoFromUrlData(
        actor: $this->admin,
        record: $guppy->record,
        imageUrl: $blockedUrl,
    )))->toThrow(ValidationException::class);

    Http::assertNothingSent();
    expect(Photo::query()->where('record_id', $guppy->record_id)->count())->toBe($photoCount);
})->with([
    'loopback ipv4' => ['http://127.0.0.1/x.jpg'],
    'localhost' => ['http://localhost/x.jpg'],
    'private 10.x' => ['http://10.0.0.5/x.jpg'],
    'private 192.168.x' => ['http://192.168.1.10/x.jpg'],
    'link-local metadata' => ['http://169.254.169.254/latest/meta-data'],
    'loopback ipv6' => ['http://[::1]/x.jpg'],
    'ftp scheme' => ['ftp://example.com/x.jpg'],
]);

it('rejects redirect to private URL during photo import', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $photoCount = Photo::query()->where('record_id', $guppy->record_id)->count();

    Http::fake([
        'https://1.1.1.1/redirect.jpg' => Http::response('', 302, ['Location' => 'http://127.0.0.1/internal.jpg']),
        '*' => Http::response('should not be reached', 200),
    ]);

    expect(fn () => app(ImportSpeciesPhotoFromUrl::class)->handle(new ImportSpeciesPhotoFromUrlData(
        actor: $this->admin,
        record: $guppy->record,
        imageUrl: 'https://1.1.1.1/redirect.jpg',
    )))->toThrow(ValidationException::class);

    Http::assertSentCount(1);
    expect(Photo::query()->where('record_id', $guppy->record_id)->count())->toBe($photoCount);
});

it('rejects non-image payloads, spoofed content types and failed HTTP responses', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $photoCount = Photo::query()->where('record_id', $guppy->record_id)->count();
    $jpegBytes = file_get_contents(public_path('images/aikwarium-akwarium-800.jpg'));

    Http::preventStrayRequests()->fake([
        'https://1.1.1.1/html.jpg' => Http::response('<html><body>Nie obraz</body></html>', 200, ['Content-Type' => 'text/html']),
        'https://1.1.1.1/spoofed.jpg' => Http::response('not-an-image', 200, ['Content-Type' => 'image/jpeg']),
        'https://1.1.1.1/wrong-mime.jpg' => Http::response($jpegBytes, 200, ['Content-Type' => 'text/plain']),
        'https://1.1.1.1/missing.jpg' => Http::response('Not found', 404),
        'https://1.1.1.1/timeout.jpg' => fn () => throw new ConnectionException('Timeout'),
    ]);

    foreach ([
        ['https://1.1.1.1/html.jpg', 'Adres nie wskazuje na obraz JPG/PNG/WebP.'],
        ['https://1.1.1.1/spoofed.jpg', 'Adres nie wskazuje na obraz JPG/PNG/WebP.'],
        ['https://1.1.1.1/wrong-mime.jpg', 'Adres nie wskazuje na obraz JPG/PNG/WebP.'],
        ['https://1.1.1.1/missing.jpg', 'Nie udało się pobrać zdjęcia.'],
        ['https://1.1.1.1/timeout.jpg', 'Nie udało się pobrać zdjęcia.'],
    ] as [$url, $expectedMessage]) {
        try {
            app(ImportSpeciesPhotoFromUrl::class)->handle(new ImportSpeciesPhotoFromUrlData(
                actor: $this->admin,
                record: $guppy->record,
                imageUrl: $url,
            ));
            test()->fail("Oczekiwano wyjątku walidacji dla {$url}");
        } catch (ValidationException $e) {
            expect(collect($e->errors())->flatten()->implode(' '))->toContain($expectedMessage);
        }
    }

    expect(Photo::query()->where('record_id', $guppy->record_id)->count())->toBe($photoCount);
});

it('enforces configurable species photo max size setting for both file upload and URL import', function () {
    $guppy = activeEntry(Area::Fauna, 'FN0001');
    $jpegBytes = file_get_contents(public_path('images/aikwarium-akwarium-800.jpg'));

    expect(app(Settings::class)->get(SettingKey::SpeciesPhotoMaxMb))->toBe(12);

    // Ponad 2 MB (dawny limit logo sklepu) przechodzi przy domyślnym limicie 12 MB
    $overTwoMb = $jpegBytes.str_repeat("\0", 2_500_000);
    Http::preventStrayRequests()->fake([
        'https://1.1.1.1/medium.jpg' => Http::response($overTwoMb, 200, ['Content-Type' => 'image/jpeg']),
        'https://1.1.1.1/too-big-header.jpg' => Http::response($jpegBytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) (2 * 1024 * 1024),
        ]),
    ]);

    $saved = app(ImportSpeciesPhotoFromUrl::class)->handle(new ImportSpeciesPhotoFromUrlData(
        actor: $this->admin,
        record: $guppy->record,
        imageUrl: 'https://1.1.1.1/medium.jpg',
    ));
    expect($saved->is_test)->toBeTrue();

    // Po obniżeniu limitu do 1 MB zarówno URL, jak i plik ponad limit są odrzucane
    shopSetting(SettingKey::SpeciesPhotoMaxMb, 1);

    foreach (['https://1.1.1.1/medium.jpg', 'https://1.1.1.1/too-big-header.jpg'] as $url) {
        try {
            app(ImportSpeciesPhotoFromUrl::class)->handle(new ImportSpeciesPhotoFromUrlData(
                actor: $this->admin,
                record: $guppy->record,
                imageUrl: $url,
            ));
            test()->fail("Oczekiwano odrzucenia za dużego pliku dla {$url}");
        } catch (ValidationException $e) {
            expect(collect($e->errors())->flatten()->implode(' '))->toContain('Plik jest za duży.');
        }
    }

    $oversizedLocalPath = 'photos/species/too-big-local.jpg';
    Storage::disk('public')->put($oversizedLocalPath, $overTwoMb);

    try {
        app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
            actor: $this->admin,
            record: $guppy->record,
            filePath: $oversizedLocalPath,
        ));
        test()->fail('Oczekiwano odrzucenia za dużego pliku z dysku');
    } catch (ValidationException $e) {
        expect(collect($e->errors())->flatten()->implode(' '))->toContain('Plik jest za duży.');
    }
});
