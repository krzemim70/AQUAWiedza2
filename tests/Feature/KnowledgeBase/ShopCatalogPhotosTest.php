<?php

use App\Domain\Advisor\Actions\ExportCreatorBundle;
use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\SubmitShopPhoto;
use App\Domain\KnowledgeBase\Actions\UploadSpeciesPhoto;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\SubmitShopPhotoData;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\PhotoReport;
use App\Domain\KnowledgeBase\Models\PhotoReportReason;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishShopTermsVersion;
use App\Domain\Shops\Data\PublishShopTermsData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Filament\Pages\SpeciesPhotos;
use App\Filament\Resources\Photos\Pages\ListPhotos;
use App\Filament\Shop\Pages\CatalogPhotos;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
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

function shopPhotoRecord(Area $area = Area::Fauna, string $legacyId = 'FN0001'): Record
{
    return Record::query()->where('area', $area->value)->where('legacy_id', $legacyId)->firstOrFail();
}

function seedShopTerms(User $admin, string $version = '1.0', ?Carbon $effectiveFrom = null): ShopTermsVersion
{
    return app(PublishShopTermsVersion::class)->handle($admin, new PublishShopTermsData(
        version: $version,
        title: 'Regulamin dla Sklepów',
        summary: 'Warunki współpracy i publikacji zdjęć.',
        body: str_repeat('Pełna treść regulaminu dla sklepów. ', 3),
        effectiveFrom: $effectiveFrom ?? now(),
    ));
}

/** @return array{0: Shop, 1: User} */
function activeShopWithTerms(User $admin, string $nip = '5260250274', string $name = 'AquaSklep', string $version = '1.0'): array
{
    if (! ShopTermsVersion::query()->where('version', $version)->exists()) {
        seedShopTerms($admin, $version);
    }

    [$shop, $owner] = openShop($nip, $name);
    $shop->forceFill([
        'state' => ShopState::Active,
        'activated_at' => now(),
        'shop_terms_version' => $version,
        'shop_terms_accepted_at' => now(),
    ])->save();

    return [$shop, $owner];
}

it('requires declaration checkbox and saves shop, declaration timestamp, terms version and automatic licence', function () {
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Rybka Studio');
    $record = shopPhotoRecord();
    $filePath = UploadedFile::fake()->image('neon.jpg', 400, 300)->store('photos/species', 'public');

    expect(fn () => app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        author: 'Rybka Studio',
        description: 'Zdjęcie z hodowli',
        declarationAccepted: false,
    )))->toThrow(ValidationException::class);

    $photo = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        author: null,
        description: 'Zdjęcie z hodowli',
        declarationAccepted: true,
    ));

    expect($photo->shop_id)->toBe($shop->id)
        ->and($photo->shop_name)->toBe('Rybka Studio')
        ->and($photo->shop_status)->toBe(ShopPhotoStatus::Pending)
        ->and($photo->shop_description)->toBe('Zdjęcie z hodowli')
        ->and($photo->shop_declaration_text)->toBe(SubmitShopPhoto::DECLARATION_TEXT)
        ->and($photo->shop_declared_at)->not->toBeNull()
        ->and($photo->shop_terms_version)->toBe('1.0')
        ->and($photo->submitted_by)->toBe($owner->id)
        ->and($photo->author)->toBe('Rybka Studio')
        ->and($photo->licence)->toContain('Zgoda sklepu Rybka Studio')
        ->and($photo->licence)->toContain('regulamin wersja 1.0')
        ->and($photo->is_test)->toBeFalse()
        ->and($photo->verified)->toBeFalse();
});

it('imports a shop photo from URL using the shared domain logic', function () {
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Sklep URL');
    $record = shopPhotoRecord(Area::Flora, 'FL0001');
    $jpegBytes = file_get_contents(public_path('images/aikwarium-akwarium-800.jpg'));
    $imageUrl = 'https://1.1.1.1/roslina.jpg';

    Http::preventStrayRequests()->fake([
        $imageUrl => Http::response($jpegBytes, 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $photo = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'url',
        imageUrl: $imageUrl,
        author: 'Fotograf Sklepu',
        declarationAccepted: true,
    ));

    expect($photo->shop_id)->toBe($shop->id)
        ->and($photo->author)->toBe('Fotograf Sklepu')
        ->and($photo->source_url)->toBe($imageUrl)
        ->and($photo->file_path)->toStartWith('photos/species/')
        ->and(Storage::disk('public')->exists($photo->file_path))->toBeTrue()
        ->and($photo->is_test)->toBeFalse();
});

it('publishes shop photo immediately when approval is disabled with shop caption and follows editorial > shop > test priority', function () {
    shopSetting(SettingKey::ShopPhotosRequireApproval, false);
    shopSetting(SettingKey::ShowTestPhotos, true);
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'ZOO Wodne');
    $record = shopPhotoRecord();

    $testPath = UploadedFile::fake()->image('test.jpg', 300, 200)->store('photos/species', 'public');
    $testPhoto = app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $this->admin,
        record: $record,
        filePath: $testPath,
        isTest: true,
    ));

    $shopPath = UploadedFile::fake()->image('shop.jpg', 400, 300)->store('photos/species', 'public');
    $shopPhoto = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $shopPath,
        declarationAccepted: true,
    ));

    $entry = app(Catalog::class)->find(Area::Fauna, 'FN0001');
    expect($entry?->photos[0]['url'])->toBe($shopPhoto->publicUrl())
        ->and($entry?->photos[0]['is_shop'])->toBeTrue()
        ->and($entry?->photos[0]['shop_name'])->toBe('ZOO Wodne');

    $this->get(route('catalog.show', ['fauna', 'FN0001']))
        ->assertOk()
        ->assertSee($shopPath)
        ->assertSee('Zdjęcie: ZOO Wodne')
        ->assertSee('Zgłoś błędne zdjęcie');

    $bundle = app(ExportCreatorBundle::class)->handle();
    $faunaItem = collect($bundle['fauna'])->firstWhere('id', 'FN0001');
    expect($faunaItem['thumb'])->toBe($shopPhoto->publicUrl())
        ->and($faunaItem['thumbIsTest'])->toBeFalse()
        ->and($faunaItem['thumbShopName'])->toBe('ZOO Wodne');

    // Zdjęcie zweryfikowane przez redakcję ma pierwszeństwo przed zdjęciem od sklepu i testowym
    $verifiedPath = UploadedFile::fake()->image('redakcja.jpg', 400, 300)->store('photos/species', 'public');
    $verifiedPhoto = app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
        actor: $this->admin,
        record: $record,
        filePath: $verifiedPath,
        author: 'Redakcja',
        licence: 'CC BY 4.0',
        isTest: false,
    ));

    $entryAfterVerified = app(Catalog::class)->find(Area::Fauna, 'FN0001');
    expect($entryAfterVerified?->photos[0]['url'])->toBe($verifiedPhoto->publicUrl())
        ->and($entryAfterVerified?->photos[0]['is_shop'])->toBeFalse()
        ->and($testPhoto->id)->not->toBe($verifiedPhoto->id);
});

it('holds shop photo for approval when setting is enabled and notifies shop upon admin approval', function () {
    shopSetting(SettingKey::ShopPhotosRequireApproval, true);

    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Sklep Oczekujący');
    $record = shopPhotoRecord();
    $filePath = UploadedFile::fake()->image('pending.jpg', 400, 300)->store('photos/species', 'public');

    $photo = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        declarationAccepted: true,
    ));

    expect($photo->shop_status)->toBe(ShopPhotoStatus::Pending)
        ->and(app(Catalog::class)->find(Area::Fauna, 'FN0001')?->photos)->toBe([]);

    $this->get(route('catalog.show', ['fauna', 'FN0001']))
        ->assertOk()
        ->assertDontSee($filePath)
        ->assertDontSee('Zdjęcie: Sklep Oczekujący');

    $bundleBefore = app(ExportCreatorBundle::class)->handle();
    expect(collect($bundleBefore['fauna'])->firstWhere('id', 'FN0001')['thumb'])->toBeNull();

    app(ApprovePhotos::class)->handle($this->admin, [$photo->id]);
    $photo->refresh();

    expect($photo->verified)->toBeTrue()
        ->and($photo->shop_status)->toBe(ShopPhotoStatus::Approved);

    $this->get(route('catalog.show', ['fauna', 'FN0001']))
        ->assertOk()
        ->assertSee($filePath)
        ->assertSee('Zdjęcie: Sklep Oczekujący');

    $notification = $owner->notifications()->sole();
    expect($notification->data['title'] ?? null)->toBe('Zdjęcie do katalogu zostało zatwierdzone');
});

it('forbids inactive shops, shops without current terms acceptance and non-members from submitting photos', function () {
    $termsV1 = seedShopTerms($this->admin, '1.0');
    $record = shopPhotoRecord();
    $filePath = UploadedFile::fake()->image('blocked.jpg', 300, 200)->store('photos/species', 'public');

    // Sklep w przygotowaniu (nieaktywny) mimo zaakceptowanego regulaminu
    [$prepShop, $prepOwner] = openShop('5260250274', 'Sklep W Przygotowaniu');
    $prepShop->forceFill([
        'shop_terms_version' => $termsV1->version,
        'shop_terms_accepted_at' => now(),
    ])->save();

    expect(Gate::forUser($prepOwner)->allows('submitByShop', [Photo::class, $prepShop->id]))->toBeFalse();
    expect(fn () => app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $prepOwner,
        shopId: $prepShop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        declarationAccepted: true,
    )))->toThrow(AuthorizationException::class);

    // Aktywny sklep bez akceptacji regulaminu
    [$noTermsShop, $noTermsOwner] = openShop('7740001454', 'Sklep Bez Regulaminu');
    $noTermsShop->forceFill(['state' => ShopState::Active, 'activated_at' => now()])->save();

    expect(Gate::forUser($noTermsOwner)->allows('submitByShop', [Photo::class, $noTermsShop->id]))->toBeFalse();
    expect(fn () => app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $noTermsOwner,
        shopId: $noTermsShop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        declarationAccepted: true,
    )))->toThrow(AuthorizationException::class);

    // Aktywny sklep ze starszą wersją regulaminu po wejściu nowej wersji
    [$oldTermsShop, $oldTermsOwner] = activeShopWithTerms($this->admin, '5213017228', 'Sklep Stary Regulamin', '1.0');
    $staff = staffOf($oldTermsShop, $oldTermsOwner);
    expect(Gate::forUser($staff)->allows('submitByShop', [Photo::class, $oldTermsShop->id]))->toBeTrue();

    seedShopTerms($this->admin, '2.0', now()->addDays(15)->addMinute());
    Carbon::setTestNow(now()->addDays(16));

    expect(Gate::forUser($oldTermsOwner)->allows('submitByShop', [Photo::class, $oldTermsShop->id]))->toBeFalse();

    // Osoba spoza zespołu sklepu
    $outsider = aquarist();
    expect(Gate::forUser($outsider)->allows('submitByShop', [Photo::class, $oldTermsShop->id]))->toBeFalse();

    Carbon::setTestNow();
});

it('allows eligible shop members to submit and list photos in shop panel and hides action for ineligible shops', function () {
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Sklep Panel');
    // Sklep tworzony przed wejściem do panelu: zasięg tenanta panelu nie podmienia wtedy shop_id członka.
    [$prepShop, $prepOwner] = openShop('7740001454', 'Nieaktywny');

    inShopPanel($shop, $owner);

    Livewire::test(CatalogPhotos::class)
        ->assertOk()
        ->assertActionVisible('submitPhoto')
        ->callAction('submitPhoto', data: [
            'record' => 'fauna:FN0001',
            'source_type' => 'file',
            'file_path' => UploadedFile::fake()->image('panel-gupik.jpg', 320, 240),
            'author' => 'Sklep Panel',
            'description' => 'Samiec gupika',
            'declaration_accepted' => true,
        ])
        ->assertHasNoActionErrors();

    $photo = Photo::query()->fromShop($shop->id)->sole();
    expect($photo->shop_status)->toBe(ShopPhotoStatus::Pending)
        ->and($photo->shop_description)->toBe('Samiec gupika');

    Livewire::test(CatalogPhotos::class)
        ->assertCanSeeTableRecords([$photo])
        ->assertSee('Gupik Pawie Oczko')
        ->assertSee('Oczekuje');

    // Brak zaznaczenia oświadczenia zatrzymuje wysłanie w formularzu panelu
    Livewire::test(CatalogPhotos::class)
        ->callAction('submitPhoto', data: [
            'record' => 'fauna:FN0002',
            'source_type' => 'file',
            'file_path' => UploadedFile::fake()->image('brak-zgody.jpg', 320, 240),
            'author' => 'Sklep Panel',
            'declaration_accepted' => false,
        ])
        ->assertHasActionErrors(['declaration_accepted']);

    // Sklep nieaktywny widzi komunikat i nie ma przycisku dodawania
    inShopPanel($prepShop, $prepOwner);

    Livewire::test(CatalogPhotos::class)
        ->assertOk()
        ->assertActionHidden('submitPhoto')
        ->assertSee('Tylko aktywny sklep może dodawać zdjęcia do katalogu.');
});

it('removes shop photo with reason in admin, deletes file, notifies shop and shows rejection reason in shop panel', function () {
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Sklep Moderacja');
    $record = shopPhotoRecord();
    $filePath = UploadedFile::fake()->image('do-usuniecia.jpg', 320, 240)->store('photos/species', 'public');

    $photo = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        declarationAccepted: true,
    ));

    expect(Storage::disk('public')->exists($filePath))->toBeTrue();

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    Livewire::test(ListPhotos::class)
        ->assertOk()
        ->filterTable('from_shops')
        ->assertCanSeeTableRecords([$photo])
        ->callTableAction('remove', $photo, data: [
            'reason' => 'Zdjęcie przedstawia inny gatunek.',
        ])
        ->assertHasNoTableActionErrors();

    $photo->refresh();
    expect($photo->shop_status)->toBe(ShopPhotoStatus::Rejected)
        ->and($photo->rejected_reason)->toBe('Zdjęcie przedstawia inny gatunek.')
        ->and($photo->rejected_by)->toBe($this->admin->id)
        ->and($photo->url)->toBeNull()
        ->and($photo->file_path)->toBeNull()
        ->and(Storage::disk('public')->exists($filePath))->toBeFalse();

    $this->get(route('catalog.show', ['fauna', 'FN0001']))
        ->assertOk()
        ->assertDontSee('Zdjęcie: Sklep Moderacja');

    $notification = $owner->notifications()->sole();
    expect($notification->data['title'] ?? null)->toBe('Zdjęcie do katalogu zostało usunięte')
        ->and($notification->data['body'] ?? null)->toContain('Zdjęcie przedstawia inny gatunek.');

    inShopPanel($shop, $owner);
    Livewire::test(CatalogPhotos::class)
        ->assertCanSeeTableRecords([$photo])
        ->assertSee('Odrzucone')
        ->assertSee('Zdjęcie przedstawia inny gatunek.');
});

it('saves user photo report with throttle without hiding the photo and displays reports in admin', function () {
    shopSetting(SettingKey::ShopPhotosRequireApproval, false);
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Sklep Zgłoszenia');
    $record = shopPhotoRecord();
    $filePath = UploadedFile::fake()->image('zgloszone.jpg', 320, 240)->store('photos/species', 'public');

    $photo = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        declarationAccepted: true,
    ));

    $user = aquarist();
    $route = route('catalog.photo.report', ['fauna', 'FN0001', $photo->id]);

    $this->actingAs($user)
        ->post($route, [
            'reason' => PhotoReportReason::WrongSpecies->value,
            'description' => 'To jest neon czerwony, nie Innesa.',
        ])
        ->assertRedirect(route('catalog.show', ['fauna', 'FN0001']))
        ->assertSessionHas('photo_report_status');

    $report = PhotoReport::query()->where('photo_id', $photo->id)->sole();
    expect($report->reason)->toBe(PhotoReportReason::WrongSpecies)
        ->and($report->description)->toBe('To jest neon czerwony, nie Innesa.')
        ->and($report->user_id)->toBe($user->id);

    // Zgłoszenie nie ukrywa automatycznie zdjęcia
    $this->get(route('catalog.show', ['fauna', 'FN0001']))
        ->assertOk()
        ->assertSee($filePath)
        ->assertSee('Zdjęcie: Sklep Zgłoszenia');

    // Wbudowany throttle ogranicza kolejne zgłoszenia (5/min)
    for ($i = 0; $i < 4; $i++) {
        $this->actingAs($user)->post($route, ['reason' => PhotoReportReason::PoorQuality->value])->assertRedirect();
    }
    $this->actingAs($user)->post($route, ['reason' => PhotoReportReason::Other->value])->assertStatus(429);

    // Zgłoszenia (licznik + lista) widoczne w obu widokach admina
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    $listPhotos = Livewire::test(ListPhotos::class)
        ->assertOk()
        ->filterTable('has_reports')
        ->assertCanSeeTableRecords([$photo])
        ->assertTableActionVisible('reports', $photo)
        ->mountTableAction('reports', $photo);

    expect($listPhotos->effects['partials']['action-modals'])
        ->toContain('Inny gatunek')
        ->toContain('To jest neon czerwony, nie Innesa.');

    $guppyEntry = $record->activeEntry()->firstOrFail();
    Livewire::test(SpeciesPhotos::class)
        ->assertOk()
        ->filterTable('from_shops')
        ->assertCanSeeTableRecords([$guppyEntry])
        ->assertTableActionVisible('viewReports', $guppyEntry)
        ->assertTableActionVisible('removePhoto', $guppyEntry);
});

it('filters pending shop photos in admin views when approval is required', function () {
    shopSetting(SettingKey::ShopPhotosRequireApproval, true);
    [$shop, $owner] = activeShopWithTerms($this->admin, name: 'Sklep Filtry');
    $record = shopPhotoRecord();
    $filePath = UploadedFile::fake()->image('oczekuje.jpg', 320, 240)->store('photos/species', 'public');

    $photo = app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
        actor: $owner,
        shopId: $shop->id,
        record: $record,
        sourceType: 'file',
        filePath: $filePath,
        declarationAccepted: true,
    ));

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    Livewire::test(ListPhotos::class)
        ->filterTable('shop_pending')
        ->assertCanSeeTableRecords([$photo]);

    $guppyEntry = $record->activeEntry()->firstOrFail();
    Livewire::test(SpeciesPhotos::class)
        ->filterTable('shop_pending')
        ->assertCanSeeTableRecords([$guppyEntry])
        ->assertSee('Oczekuje (od sklepu)');
});
