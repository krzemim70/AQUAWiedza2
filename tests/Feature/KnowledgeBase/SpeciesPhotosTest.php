<?php

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\UploadSpeciesPhoto;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Filament\Pages\SpeciesPhotos;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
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

    // Bieżące zdjęcie to najnowsze testowe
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

    // Domyślnie ustawienie „Pokazuj zdjęcia testowe na stronach publicznych” jest włączone
    $this->get(route('catalog.show', ['flora', 'FL0001']))
        ->assertOk()
        ->assertSee($filePath)
        ->assertSee('Zdjęcie poglądowe');

    $bundle = app(CreatorBundle::class);
    $versionEnabled = $bundle->currentVersion();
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

    $this->actingAs($user)->get('/admin/zdjecia-gatunkow')->assertRedirect('/admin/login');

    Filament::setCurrentPanel('admin');
    $this->actingAs($user, 'admin');
    Livewire::test(SpeciesPhotos::class)->assertForbidden();

    $this->actingAs($suspendedAdmin, 'admin');
    Livewire::test(SpeciesPhotos::class)->assertForbidden();
});
