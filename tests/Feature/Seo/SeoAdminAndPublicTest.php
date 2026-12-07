<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Seo\Actions\DeleteSeoEntry;
use App\Domain\Seo\Actions\DeleteSeoRedirect;
use App\Domain\Seo\Actions\RestoreSeoEntryVersion;
use App\Domain\Seo\Actions\SaveSeoEntry;
use App\Domain\Seo\Actions\SaveSeoRedirect;
use App\Domain\Seo\Data\SaveSeoEntryData;
use App\Domain\Seo\Data\SaveSeoRedirectData;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Seo\Models\SeoEntryVersion;
use App\Domain\Seo\Models\SeoRedirect;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Resources\SeoEntries\Pages\CreateSeoEntry;
use App\Filament\Resources\SeoEntries\Pages\EditSeoEntry;
use App\Filament\Resources\SeoEntries\Pages\ListSeoEntries;
use App\Filament\Resources\SeoRedirects\Pages\ListSeoRedirects;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    app(ImportPackage::class)->handle(kbPackage());
    $this->admin = User::factory()->admin()->create();
});

it('serves migrated 301 redirects from the database and legacy offer URLs', function (string $from, string $to) {
    $response = app(Kernel::class)->handle(Request::create($from));

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toEndWith($to);
})->with([
    ['/wp-login.php', '/logowanie'],
    ['/redfield/', '/moje-akwarium/redfield'],
    ['/dashboard', '/moje-akwarium'],
    ['/polityka-prywatnosci', '/prywatnosc'],
    ['/oferty-w-twojej-okolicy?aqs_db=fauna&rid=FN0001', '/katalog/fauna/FN0001'],
]);

it('creates, toggles, chains and deletes 301 redirects while blocking open redirects and loops', function () {
    $save = app(SaveSeoRedirect::class);
    $delete = app(DeleteSeoRedirect::class);

    $redirect = $save->handle(new SaveSeoRedirectData(
        actor: $this->admin,
        sourcePath: '/stary-artykul/',
        targetPath: '/kreator-akwarium',
        active: true,
        reason: 'Migracja wpisu',
    ));

    expect($redirect->source_path)->toBe('/stary-artykul')
        ->and($redirect->target_path)->toBe('/kreator-akwarium');

    $this->get('/stary-artykul')->assertStatus(301)->assertRedirect('/kreator-akwarium');
    $this->get('/stary-artykul?utm_source=test')->assertStatus(301)->assertRedirect('/kreator-akwarium?utm_source=test');

    // Wyłączenie przekierowania natychmiast czyści cache i przestaje przekierowywać.
    $save->handle(new SaveSeoRedirectData(
        actor: $this->admin,
        sourcePath: '/stary-artykul',
        targetPath: '/kreator-akwarium',
        active: false,
        reason: 'Wyłączenie tymczasowe',
        id: $redirect->id,
    ));

    $this->get('/stary-artykul')->assertNotFound();

    // Wieloskokowy łańcuch zwraca pojedyncze 301 na adres końcowy.
    $save->handle(new SaveSeoRedirectData($this->admin, '/krok-a', '/krok-b', true, 'Łańcuch 1'));
    $save->handle(new SaveSeoRedirectData($this->admin, '/krok-b', '/kreator-akwarium', true, 'Łańcuch 2'));

    $this->get('/krok-a')->assertStatus(301)->assertRedirect('/kreator-akwarium');

    // Walidacja Open Redirect, ścieżek zastrzeżonych oraz pętli.
    foreach ([
        ['https://example.com', '/doradca'],
        ['//example.com', '/doradca'],
        ['/zly', 'https://example.com'],
        ['/zly', '//example.com'],
        ['/admin', '/doradca'],
        ['/admin/seo', '/doradca'],
        ['/', '/doradca'],
        ['/robots.txt', '/doradca'],
        ['/stary?a=1', '/doradca'],
        ['/petla', '/petla'],
        ['/krok-b', '/krok-b'],
    ] as [$source, $target]) {
        expect(fn () => $save->handle(new SaveSeoRedirectData($this->admin, $source, $target, true, 'Test')))
            ->toThrow(ValidationException::class);
    }

    // Pętla A -> B i B -> A.
    $save->handle(new SaveSeoRedirectData($this->admin, '/petla-a', '/petla-b', true, 'Skok A'));
    expect(fn () => $save->handle(new SaveSeoRedirectData($this->admin, '/petla-b', '/petla-a', true, 'Pętla')))
        ->toThrow(ValidationException::class);

    // Łańcuch powyżej 5 skoków jest odrzucany.
    $save->handle(new SaveSeoRedirectData($this->admin, '/s1', '/s2', true));
    $save->handle(new SaveSeoRedirectData($this->admin, '/s2', '/s3', true));
    $save->handle(new SaveSeoRedirectData($this->admin, '/s3', '/s4', true));
    $save->handle(new SaveSeoRedirectData($this->admin, '/s4', '/s5', true));
    $save->handle(new SaveSeoRedirectData($this->admin, '/s5', '/doradca', true));
    expect(fn () => $save->handle(new SaveSeoRedirectData($this->admin, '/s0', '/s1', true)))
        ->toThrow(ValidationException::class);

    $delete->handle($this->admin, $redirect, 'Porządki');
    expect(SeoRedirect::query()->whereKey($redirect->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('log_name', 'seo_redirects')->where('event', 'deleted')->exists())->toBeTrue();
});

it('overrides metadata for public pages and catalog cards with versioning, restore and delete', function () {
    $save = app(SaveSeoEntry::class);
    $restore = app(RestoreSeoEntryVersion::class);
    $delete = app(DeleteSeoEntry::class);

    // Nadpisanie dla /kreator-akwarium (wersja 1).
    $entry = $save->handle(new SaveSeoEntryData(
        actor: $this->admin,
        kind: SeoEntry::KIND_PAGE,
        path: '/kreator-akwarium',
        area: null,
        legacyId: null,
        title: 'Własny tytuł kreatora | Aikwarium',
        description: 'Własny opis kreatora akwarium dla wyszukiwarek.',
        reason: 'Optymalizacja CTR',
    ));

    expect($entry->version)->toBe(1)
        ->and(SeoEntryVersion::query()->where('seo_entry_id', $entry->id)->count())->toBe(1);

    $html = $this->get('/kreator-akwarium')->assertOk()->getContent();
    expect($html)->toContain('<title>Własny tytuł kreatora | Aikwarium</title>')
        ->toContain('<meta name="description" content="Własny opis kreatora akwarium dla wyszukiwarek.">')
        ->toContain('<meta property="og:title" content="Własny tytuł kreatora | Aikwarium">')
        ->toContain('<meta property="og:description" content="Własny opis kreatora akwarium dla wyszukiwarek.">');

    // Aktualizacja do wersji 2 (z czyszczeniem HTML).
    $entryV2 = $save->handle(new SaveSeoEntryData(
        actor: $this->admin,
        kind: SeoEntry::KIND_PAGE,
        path: '/kreator-akwarium',
        area: null,
        legacyId: null,
        title: '<b>Druga</b> wersja kreatora',
        description: 'Drugi opis <script>alert(1)</script> kreatora.',
        reason: 'Test wersji 2',
    ));

    expect($entryV2->version)->toBe(2)
        ->and($entryV2->title)->toBe('Druga wersja kreatora')
        ->and($entryV2->description)->toBe('Drugi opis alert(1) kreatora.')
        ->and(SeoEntryVersion::query()->where('seo_entry_id', $entry->id)->count())->toBe(2);

    // Przywrócenie wersji 1 tworzy wersję 3 z treścią wersji 1 (bez nadpisywania historii).
    $entryV3 = $restore->handle($this->admin, $entryV2, 1, 'Powrót do wersji 1');

    expect($entryV3->version)->toBe(3)
        ->and($entryV3->title)->toBe('Własny tytuł kreatora | Aikwarium')
        ->and($entryV3->description)->toBe('Własny opis kreatora akwarium dla wyszukiwarek.')
        ->and(SeoEntryVersion::query()->where('seo_entry_id', $entry->id)->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3]);

    expect(Activity::query()->where('log_name', 'seo_entries')->where('subject_id', $entry->id)->pluck('event')->all())
        ->toBe(['created', 'updated', 'restored']);

    // Usunięcie nadpisania przywraca domyślny tytuł i opis z widoku.
    $delete->handle($this->admin, $entryV3, 'Powrót do domyślnych');

    $defaultHtml = $this->get('/kreator-akwarium')->assertOk()->getContent();
    expect($defaultHtml)->toContain('<title>Kreator akwarium | Aikwarium</title>')
        ->and(Activity::query()->where('log_name', 'seo_entries')->where('subject_id', $entry->id)->where('event', 'deleted')->exists())->toBeTrue();

    // Nadpisanie dla gatunku /katalog/fauna/FN0001.
    $speciesEntry = $save->handle(new SaveSeoEntryData(
        actor: $this->admin,
        kind: SeoEntry::KIND_CATALOG,
        path: null,
        area: Area::Fauna,
        legacyId: 'FN0001',
        title: 'Gupik pawie oczko: wymagania i opis',
        description: 'Sprawdź wymagania temperatury i pH dla gatunku FN0001 oraz oferty sklepów.',
        reason: 'Opis karty gatunku',
    ));

    $speciesHtml = $this->get('/katalog/fauna/FN0001')->assertOk()->getContent();
    expect($speciesHtml)->toContain('<title>Gupik pawie oczko: wymagania i opis</title>')
        ->toContain('<meta name="description" content="Sprawdź wymagania temperatury i pH dla gatunku FN0001 oraz oferty sklepów.">')
        ->toContain('<meta property="og:title" content="Gupik pawie oczko: wymagania i opis">')
        ->toContain('<meta property="og:description" content="Sprawdź wymagania temperatury i pH dla gatunku FN0001 oraz oferty sklepów.">');

    $delete->handle($this->admin, $speciesEntry, 'Reset gatunku');
    $this->get('/katalog/fauna/FN0001')->assertOk()->assertDontSee('Gupik pawie oczko: wymagania i opis');

    // Nieistniejący rekord katalogu oraz niedozwolona ścieżka prywatna są odrzucane.
    expect(fn () => $save->handle(new SaveSeoEntryData($this->admin, SeoEntry::KIND_CATALOG, null, Area::Fauna, 'FN9999', 'Tytuł', 'Opis', 'Powód')))
        ->toThrow(ValidationException::class)
        ->and(fn () => $save->handle(new SaveSeoEntryData($this->admin, SeoEntry::KIND_PAGE, '/moje-akwarium', null, null, 'Tytuł', 'Opis', 'Powód')))
        ->toThrow(ValidationException::class);
});

it('filters sitemap.xml sections using SeoSitemapSections setting and includes creator and calculators', function () {
    $sitemapXml = fn () => collect(['static', 'catalog-fauna', 'catalog-flora', 'catalog-equipment'])
        ->map(fn (string $name) => $this->get('/sitemap-'.$name.'.xml')->getContent())
        ->implode('
');
    $xmlAll = $sitemapXml();
    $floraId = Record::query()->where('area', Area::Flora->value)->value('legacy_id');
    $equipmentId = Record::query()->where('area', Area::Equipment->value)->value('legacy_id');

    expect($xmlAll)
        ->toContain(url('/kreator-akwarium'))
        ->toContain(url('/kalkulatory'))
        ->toContain(url('/kalkulatory/litraz'))
        ->toContain(url('/katalog/fauna/FN0001'))
        ->toContain(url('/katalog/flora/'.$floraId))
        ->toContain(url('/katalog/equipment/'.$equipmentId));

    // Wyłączenie sekcji flora i equipment usuwa je z mapy strony.
    shopSetting(SettingKey::SeoSitemapSections, [
        'static' => true,
        'pages' => true,
        'promotions' => true,
        'fauna' => true,
        'flora' => false,
        'equipment' => false,
        'care' => true,
    ]);

    $xmlFiltered = $sitemapXml();
    expect($xmlFiltered)
        ->toContain(url('/kreator-akwarium'))
        ->toContain(url('/kalkulatory'))
        ->toContain(url('/katalog/fauna/FN0001'))
        ->not->toContain('/katalog/flora/')
        ->not->toContain('/katalog/equipment/');
});

it('always sends noindex on private pages, panels and when seo.indexable is false', function () {
    $this->get('/admin/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    $this->get('/panel-sklepu/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');

    $aquarist = aquarist();
    $this->actingAs($aquarist);
    $this->get('/moje-akwarium')->assertOk()->assertSee('<meta name="robots" content="noindex">', false);

    config(['seo.indexable' => false]);
    $this->get('/kreator-akwarium')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertDontSee('rel="canonical"', false);

    foreach (['/kalkulatory', '/kalkulatory/litraz', '/kalkulatory/dawkowanie', '/kalkulatory/co2', '/kalkulatory/obsada'] as $calcUrl) {
        config(['seo.indexable' => true]);
        $this->get($calcUrl)->assertOk()->assertSee('rel="canonical"', false)->assertDontSee('<meta name="robots" content="noindex">', false);
    }
});

it('forbids unauthorized users from managing SEO entries and redirects', function () {
    $user = aquarist(fishroom: true);
    $suspendedAdmin = User::factory()->admin()->create(['suspended_at' => now()]);

    $entryDto = new SaveSeoEntryData($user, SeoEntry::KIND_PAGE, '/kreator-akwarium', null, null, 'Tytuł', 'Opis', 'Powód');
    $redirectDto = new SaveSeoRedirectData($user, '/stary', '/doradca', true, 'Powód');

    expect(fn () => app(SaveSeoEntry::class)->handle($entryDto))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveSeoRedirect::class)->handle($redirectDto))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveSeoEntry::class)->handle(new SaveSeoEntryData($suspendedAdmin, SeoEntry::KIND_PAGE, '/kreator-akwarium', null, null, 'Tytuł', 'Opis', 'Powód')))->toThrow(AuthorizationException::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs($user, 'admin');

    Livewire::test(ListSeoEntries::class)->assertForbidden();
    Livewire::test(CreateSeoEntry::class)->assertForbidden();
    Livewire::test(ListSeoRedirects::class)->assertForbidden();
});

it('manages SEO metadata, version history, sitemap sections and redirects in the admin panel', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin, 'admin');

    // Tworzenie wpisu SEO w panelu z podglądem SERP.
    Livewire::test(CreateSeoEntry::class)
        ->fillForm([
            'kind' => SeoEntry::KIND_PAGE,
            'path' => '/kreator-akwarium',
            'title' => 'Kreator panelowy | Aikwarium',
            'description' => 'Opis kreatora zapisany z panelu administratora.',
            'reason' => 'Pierwsza wersja z panelu',
        ])
        ->assertSee('Podgląd wyniku wyszukiwania')
        ->call('create')
        ->assertHasNoFormErrors();

    $entry = SeoEntry::query()->where('path', '/kreator-akwarium')->sole();
    expect($entry->version)->toBe(1);

    // Edycja, przywrócenie wersji z modala historii oraz przywrócenie domyślnych.
    Livewire::test(EditSeoEntry::class, ['record' => $entry->getKey()])
        ->fillForm([
            'title' => 'Kreator wersja druga | Aikwarium',
            'description' => 'Drugi opis z panelu.',
            'reason' => 'Korekta opisu',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->callAction('versionHistory', data: [
            'version' => 1,
            'reason' => 'Przywrócenie z panelu',
        ])
        ->assertHasNoActionErrors();

    expect($entry->refresh()->version)->toBe(3)
        ->and($entry->title)->toBe('Kreator panelowy | Aikwarium');

    Livewire::test(EditSeoEntry::class, ['record' => $entry->getKey()])
        ->callAction('restoreDefaults', data: [
            'reason' => 'Usunięcie nadpisania w panelu',
        ])
        ->assertHasNoActionErrors();

    expect(SeoEntry::query()->whereKey($entry->id)->exists())->toBeFalse();

    // Ustawienie sekcji mapy strony z nagłówka listy SEO.
    Livewire::test(ListSeoEntries::class)
        ->callAction('sitemapSections', data: [
            'static' => true,
            'pages' => false,
            'promotions' => true,
            'fauna' => true,
            'flora' => false,
            'equipment' => true,
            'care' => true,
            'reason' => 'Wyłączenie flory i stron informacyjnych',
        ])
        ->assertHasNoActionErrors();

    /** @var array<string, bool> $savedSections */
    $savedSections = (array) app(Settings::class)->get(SettingKey::SeoSitemapSections);
    expect($savedSections['flora'])->toBeFalse()
        ->and($savedSections['pages'])->toBeFalse()
        ->and($savedSections['fauna'])->toBeTrue();

    // Zarządzanie przekierowaniami 301 w tabeli panelu.
    Livewire::test(ListSeoRedirects::class)
        ->callAction('create', data: [
            'source_path' => '/stary-poradnik',
            'target_path' => '/doradca',
            'active' => true,
            'reason' => 'Nowy wpis w panelu',
        ])
        ->assertHasNoActionErrors();

    $redirect = SeoRedirect::query()->where('source_path', '/stary-poradnik')->sole();

    Livewire::test(ListSeoRedirects::class)
        ->assertCanSeeTableRecords([$redirect])
        ->filterTable('active', true)
        ->assertCanSeeTableRecords([$redirect])
        ->callTableAction('edit', $redirect, data: [
            'source_path' => '/stary-poradnik',
            'target_path' => '/kreator-akwarium',
            'active' => false,
            'reason' => 'Wyłączono po zmianie',
        ])
        ->assertHasNoTableActionErrors();

    expect($redirect->refresh()->active)->toBeFalse()
        ->and($redirect->target_path)->toBe('/kreator-akwarium');

    Livewire::test(ListSeoRedirects::class)
        ->callTableAction('delete', $redirect, data: [
            'reason' => 'Niepotrzebne przekierowanie',
        ])
        ->assertHasNoTableActionErrors();

    expect(SeoRedirect::query()->whereKey($redirect->id)->exists())->toBeFalse();
});
