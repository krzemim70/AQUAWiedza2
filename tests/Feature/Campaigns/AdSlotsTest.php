<?php

use App\Domain\Campaigns\Actions\SaveAdBanner;
use App\Domain\Campaigns\Actions\SaveAdSlot;
use App\Domain\Campaigns\Contracts\AdSlots;
use App\Domain\Campaigns\Data\AdBannerData;
use App\Domain\Campaigns\Data\AdSlotData;
use App\Domain\Campaigns\Data\AdSlotView;
use App\Domain\Campaigns\Models\AdBanner;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\Campaigns\Models\AdSlotMode;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Filament\Resources\AdBanners\Pages\CreateAdBanner;
use App\Filament\Resources\AdBanners\Pages\EditAdBanner;
use App\Filament\Resources\AdBanners\Pages\ListAdBanners;
use App\Filament\Resources\AdSlots\Pages\EditAdSlot;
use App\Filament\Resources\AdSlots\Pages\ListAdSlots;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');
});

afterEach(fn () => Carbon::setTestNow());

function adSlotByCode(string $code): AdSlot
{
    return AdSlot::query()->where('code', $code)->firstOrFail();
}

function createBanner(
    User $admin,
    AdSlot $slot,
    string $title = 'Baner testowy',
    int $priority = 0,
    ?string $areaFilter = null,
    ?string $city = null,
    ?Carbon $startsAt = null,
    ?Carbon $endsAt = null,
    bool $active = true,
    string $targetUrl = 'https://example.com/promocja',
    string $altText = 'Opis alternatywny banera',
): AdBanner {
    return app(SaveAdBanner::class)->handle(
        $admin,
        new AdBannerData(
            slotId: $slot->id,
            title: $title,
            imagePath: 'ads/banners/test.png',
            imageWidth: 728,
            imageHeight: 90,
            altText: $altText,
            targetUrl: $targetUrl,
            startsAt: $startsAt ?? now()->subHour(),
            endsAt: $endsAt ?? now()->addDay(),
            priority: $priority,
            areaFilter: $areaFilter,
            city: $city,
            active: $active,
        ),
    );
}

it('seeds default active ad slots in own_then_external mode', function (): void {
    $slots = AdSlot::query()->orderBy('code')->get();

    expect($slots->pluck('code')->all())->toBe([
        AdSlot::CODE_HOME_MID,
        AdSlot::CODE_OFFER_BOTTOM,
        AdSlot::CODE_PRODUCT_BOTTOM,
        AdSlot::CODE_PROMOTIONS_SIDEBAR,
        AdSlot::CODE_SEARCH_SIDEBAR,
    ]);

    foreach ($slots as $slot) {
        expect($slot->active)->toBeTrue()
            ->and($slot->mode)->toBe(AdSlotMode::OwnThenExternal);
    }
});

it('selects banner by highest priority, newest on tie, and strictly enforces [starts_at, ends_at) window', function (): void {
    $admin = User::factory()->admin()->create();
    $slot = adSlotByCode(AdSlot::CODE_HOME_MID);
    $adSlots = app(AdSlots::class);

    // Baner nieaktywny oraz poza oknem czasowym są pomijane
    createBanner($admin, $slot, title: 'Nieaktywny', priority: 100, active: false);
    $future = createBanner($admin, $slot, title: 'Przyszły', priority: 100, startsAt: now()->addSecond(), endsAt: now()->addDay());
    createBanner($admin, $slot, title: 'Wygasły dokładnie teraz', priority: 100, startsAt: now()->subDay(), endsAt: now());

    expect($adSlots->resolve(AdSlot::CODE_HOME_MID))->toBeNull();

    // Granica dolna starts_at == now() jest wliczona
    $low = createBanner($admin, $slot, title: 'Niższy priorytet', priority: 5, startsAt: now(), endsAt: now()->addHour());
    expect($adSlots->resolve(AdSlot::CODE_HOME_MID)?->bannerId)->toBe($low->id);

    // Wyższy priorytet wygrywa
    $highOlder = createBanner($admin, $slot, title: 'Wysoki starszy', priority: 10);
    expect($adSlots->resolve(AdSlot::CODE_HOME_MID)?->bannerId)->toBe($highOlder->id);

    // Przy remisie priorytetu wygrywa nowszy baner (wyłączamy przyszły baner przed przesunięciem zegara)
    $future->forceFill(['active' => false])->save();
    Carbon::setTestNow('2026-12-10 10:05:00');
    $highNewer = createBanner($admin, $slot, title: 'Wysoki nowszy', priority: 10, startsAt: now()->subMinutes(10), endsAt: now()->addDay());
    expect($adSlots->resolve(AdSlot::CODE_HOME_MID)?->bannerId)->toBe($highNewer->id);

    // Wyłączony slot nic nie zwraca
    app(SaveAdSlot::class)->handle($admin, $slot, new AdSlotData(AdSlotMode::OwnThenExternal, false));
    expect($adSlots->resolve(AdSlot::CODE_HOME_MID))->toBeNull();
});

it('filters banners by area and normalized city with null matching all', function (): void {
    $admin = User::factory()->admin()->create();
    $slot = adSlotByCode(AdSlot::CODE_PRODUCT_BOTTOM);
    $adSlots = app(AdSlots::class);

    $global = createBanner($admin, $slot, title: 'Ogólny', priority: 1, areaFilter: null, city: null);
    $faunaOnly = createBanner($admin, $slot, title: 'Tylko fauna', priority: 10, areaFilter: 'fauna', city: null);
    $poznanFauna = createBanner($admin, $slot, title: 'Fauna Poznań', priority: 20, areaFilter: 'fauna', city: 'Poznań');
    $lodzAll = createBanner($admin, $slot, title: 'Cała Łódź', priority: 15, areaFilter: null, city: '  ŁÓDŹ ');

    expect($poznanFauna->city_key)->toBe('poznan')
        ->and($lodzAll->city_key)->toBe('lodz');

    // Brak obszaru i miasta -> tylko ogólny
    expect($adSlots->resolve(AdSlot::CODE_PRODUCT_BOTTOM, null, null)?->bannerId)->toBe($global->id);

    // Obszar flora bez miasta -> nadal ogólny (baner fauny nie pasuje)
    expect($adSlots->resolve(AdSlot::CODE_PRODUCT_BOTTOM, Area::Flora, null)?->bannerId)->toBe($global->id);

    // Obszar fauna bez miasta -> pasuje baner dla fauny (priorytet 10 > 1)
    expect($adSlots->resolve(AdSlot::CODE_PRODUCT_BOTTOM, Area::Fauna, null)?->bannerId)->toBe($faunaOnly->id);

    // Obszar fauna + Poznań (różna wielkość liter i diakrytyki) -> wygrywa Fauna Poznań (priorytet 20)
    expect($adSlots->resolve(AdSlot::CODE_PRODUCT_BOTTOM, Area::Fauna, 'poznan')?->bannerId)->toBe($poznanFauna->id);
    expect($adSlots->resolve(AdSlot::CODE_PRODUCT_BOTTOM, 'fauna', 'POZNAŃ')?->bannerId)->toBe($poznanFauna->id);

    // Obszar flora + Łódź -> wygrywa Cała Łódź (priorytet 15 > 1)
    expect($adSlots->resolve(AdSlot::CODE_PRODUCT_BOTTOM, Area::Flora, 'Łódź')?->bannerId)->toBe($lodzAll->id);
});

it('skips external HTML without marketing consent or when policy disables slots or external ads', function (): void {
    $admin = User::factory()->admin()->create();
    $slot = adSlotByCode(AdSlot::CODE_SEARCH_SIDEBAR);
    $adSlots = app(AdSlots::class);

    app(SaveAdSlot::class)->handle(
        $admin,
        $slot,
        new AdSlotData(
            mode: AdSlotMode::OwnThenExternal,
            active: true,
            externalHtml: '<div class="ext-unit">Kod sieci testowej</div>',
            externalProvider: 'Sieć testowa',
        ),
    );

    // Domyślna polityka ma external_enabled = false -> kod zewnętrzny pominięty nawet ze zgodą
    expect($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: false))->toBeNull()
        ->and($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: true))->toBeNull();

    // Po włączeniu external_enabled = true bez zgody nadal null; ze zgodą zwraca kod zewnętrzny
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => true,
        'csp_hosts' => ['script' => [], 'frame' => [], 'img' => [], 'connect' => []],
    ]);

    expect($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: false))->toBeNull();

    $external = $adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: true);
    expect($external)->not->toBeNull()
        ->and($external->kind)->toBe(AdSlotView::KIND_EXTERNAL)
        ->and($external->isExternal())->toBeTrue()
        ->and($external->externalHtml)->toContain('Kod sieci testowej')
        ->and($external->externalProvider)->toBe('Sieć testowa');

    // W trybie own_then_external baner własny ma pierwszeństwo przed kodem zewnętrznym
    $banner = createBanner($admin, $slot, title: 'Własny baner', priority: 1);
    $ownFirst = $adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: true);
    expect($ownFirst)->not->toBeNull()
        ->and($ownFirst->isBanner())->toBeTrue()
        ->and($ownFirst->bannerId)->toBe($banner->id);

    // W trybie external_only baner własny jest ignorowany; brak zgody nadal daje null
    app(SaveAdSlot::class)->handle(
        $admin,
        $slot,
        new AdSlotData(AdSlotMode::ExternalOnly, true, '<div class="ext-unit">Tylko zewnętrzny</div>', 'Sieć testowa'),
    );
    expect($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: false))->toBeNull();
    expect($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: true)?->isExternal())->toBeTrue();

    // W trybie own_only kod zewnętrzny nigdy nie wraca (nawet bez banerów własnych)
    app(SaveAdSlot::class)->handle(
        $admin,
        $slot,
        new AdSlotData(AdSlotMode::OwnOnly, true, '<div class="ext-unit">Zablokowany</div>', 'Sieć testowa'),
    );
    $banner->forceFill(['active' => false])->save();
    expect($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: true))->toBeNull();

    // Gdy AdSlotsPolicy.enabled = false, nic nie wraca (ani baner własny, ani kod zewnętrzny)
    $banner->forceFill(['active' => true])->save();
    Carbon::setTestNow('2026-12-10 10:01:00');
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => false,
        'external_enabled' => true,
        'csp_hosts' => ['script' => [], 'frame' => [], 'img' => [], 'connect' => []],
    ]);
    expect($adSlots->resolve(AdSlot::CODE_SEARCH_SIDEBAR, null, null, marketingAllowed: true))->toBeNull();
});

it('renders ad-slot component on home and product pages with Reklama label and rel=sponsored, and leaves nothing when empty', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    $faunaId = app(Catalog::class)->snapshot(Area::Fauna)[0]->id;
    $floraId = app(Catalog::class)->snapshot(Area::Flora)[0]->id;

    // Puste sloty nie renderują żadnego znacznika
    $this->get('/')
        ->assertOk()
        ->assertDontSee('data-ad-slot', false)
        ->assertDontSee('class="ad-slot"', false);

    $this->get("/katalog/fauna/{$faunaId}")
        ->assertOk()
        ->assertDontSee('data-ad-slot', false);

    $admin = User::factory()->admin()->create();
    $homeSlot = adSlotByCode(AdSlot::CODE_HOME_MID);
    $productSlot = adSlotByCode(AdSlot::CODE_PRODUCT_BOTTOM);

    createBanner(
        $admin,
        $homeSlot,
        title: 'Baner główny',
        priority: 10,
        targetUrl: 'https://partner.example.com/oferta',
        altText: 'Promocja akwariów w sklepie partnerskim',
    );
    createBanner(
        $admin,
        $productSlot,
        title: 'Baner fauna',
        priority: 10,
        areaFilter: 'fauna',
        targetUrl: 'https://partner.example.com/pokarm',
        altText: 'Pokarm dla ryb tropikalnych',
    );

    $homeHtml = $this->get('/')->assertOk()->getContent();
    expect($homeHtml)
        ->toContain('data-ad-slot="home_mid"')
        ->toContain('Reklama')
        ->toContain('rel="sponsored noopener"')
        ->toContain('loading="lazy"')
        ->toContain('width="728"')
        ->toContain('height="90"')
        ->toContain('alt="Promocja akwariów w sklepie partnerskim"')
        ->toContain('href="https://partner.example.com/oferta"');

    // Strona produktu fauny widzi baner fauny; strona flory nie widzi banera fauny
    $faunaHtml = $this->get("/katalog/fauna/{$faunaId}")->assertOk()->getContent();
    expect($faunaHtml)
        ->toContain('data-ad-slot="product_bottom"')
        ->toContain('Reklama')
        ->toContain('rel="sponsored noopener"')
        ->toContain('alt="Pokarm dla ryb tropikalnych"');

    $this->get("/katalog/flora/{$floraId}")
        ->assertOk()
        ->assertDontSee('data-ad-slot="product_bottom"', false);

    // Kod zewnętrzny na stronie flory renderuje się wyłącznie po zgodzie marketingowej i przy włączonej polityce
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => true,
        'csp_hosts' => ['script' => [], 'frame' => [], 'img' => [], 'connect' => []],
    ]);
    app(SaveAdSlot::class)->handle(
        $admin,
        $productSlot,
        new AdSlotData(AdSlotMode::OwnThenExternal, true, '<div class="ext-ad-box">Zewnętrzna reklama testowa</div>', 'Partner'),
    );

    $this->get("/katalog/flora/{$floraId}")
        ->assertOk()
        ->assertDontSee('Zewnętrzna reklama testowa');

    $marketingCookie = json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => false, 'm' => true, 's' => false], JSON_THROW_ON_ERROR);
    $this->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get("/katalog/flora/{$floraId}")
        ->assertOk()
        ->assertSee('data-ad-slot="product_bottom"', false)
        ->assertSee('Reklama')
        ->assertSee('Zewnętrzna reklama testowa');
});

it('never renders ad slots on /koszyk or other routes listed in config security', function (): void {
    $admin = User::factory()->admin()->create();
    $homeSlot = adSlotByCode(AdSlot::CODE_HOME_MID);

    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => true,
        'csp_hosts' => ['script' => [], 'frame' => [], 'img' => [], 'connect' => []],
    ]);
    app(SaveAdSlot::class)->handle(
        $admin,
        $homeSlot,
        new AdSlotData(AdSlotMode::OwnThenExternal, true, '<div>Kod zewnętrzny</div>', 'Sieć'),
    );
    createBanner($admin, $homeSlot, title: 'Baner publiczny', priority: 10);

    $user = aquarist();
    $marketingCookie = json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => true, 'm' => true, 's' => false], JSON_THROW_ON_ERROR);

    $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get('/koszyk')
        ->assertOk()
        ->assertDontSee('data-ad-slot', false)
        ->assertDontSee('Reklama');

    foreach (['/koszyk', '/moje-konto', '/platnosci/123', '/admin/sloty-reklamowe', '/panel-sklepu/1'] as $blockedPath) {
        $blockedRequest = Request::create($blockedPath, 'GET', cookies: [ConsentState::COOKIE_NAME => $marketingCookie]);
        $this->app->instance('request', $blockedRequest);

        $rendered = trim(Blade::render('<x-ad-slot code="home_mid" />'));
        expect($rendered)->toBe('');
    }

    $publicRequest = Request::create('/', 'GET', cookies: [ConsentState::COOKIE_NAME => $marketingCookie]);
    $this->app->instance('request', $publicRequest);
    expect(Blade::render('<x-ad-slot code="home_mid" />'))->toContain('data-ad-slot="home_mid"');
});

it('enforces admin-only policies, Filament resources with upload and validation, and activitylog audit', function (): void {
    Carbon::setTestNow();
    Storage::fake('public');
    shopSetting(SettingKey::AdminTwoFactorRequired, false);

    $admin = User::factory()->admin()->create();
    $suspendedAdmin = User::factory()->admin()->create(['suspended_at' => now()->subMinute()]);
    $regularUser = User::factory()->create();
    $slot = adSlotByCode(AdSlot::CODE_HOME_MID);

    // Policy: zwykły użytkownik i zawieszony admin nie mają dostępu
    expect(Gate::forUser($regularUser)->allows('viewAny', AdSlot::class))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('update', $slot))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('create', AdBanner::class))->toBeFalse()
        ->and(Gate::forUser($suspendedAdmin)->allows('update', $slot))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('viewAny', AdSlot::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('create', AdSlot::class))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('delete', $slot))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('update', $slot))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('create', AdBanner::class))->toBeTrue();

    // Zwykły użytkownik otrzymuje 403 w panelu i wyjątek autoryzacji w akcjach
    $this->actingAs($regularUser)->get('/admin/sloty-reklamowe')->assertForbidden();
    $this->actingAs($regularUser)->get('/admin/banery-reklamowe')->assertForbidden();

    expect(fn () => app(SaveAdSlot::class)->handle(
        $regularUser,
        $slot,
        new AdSlotData(AdSlotMode::OwnOnly, true),
    ))->toThrow(AuthorizationException::class);

    expect(fn () => createBanner($regularUser, $slot))->toThrow(AuthorizationException::class);

    // Walidacja: wymagany alt i bezpieczny URL docelowy
    expect(fn () => createBanner($admin, $slot, altText: '   '))->toThrow(ValidationException::class);
    expect(fn () => createBanner($admin, $slot, targetUrl: 'javascript:alert(1)'))->toThrow(ValidationException::class);

    // Admin ma dostęp do ekranów zasobów w Filament
    $this->actingAs($admin, 'admin')->get('/admin/sloty-reklamowe')->assertOk();
    $this->actingAs($admin, 'admin')->get('/admin/banery-reklamowe')->assertOk();

    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');

    // Edycja slotu w Filament
    Livewire::test(ListAdSlots::class)
        ->assertCanSeeTableRecords([$slot]);

    Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])
        ->fillForm([
            'name' => 'Strona główna: baner środkowy',
            'mode' => AdSlotMode::OwnOnly->value,
            'active' => true,
            'external_provider' => 'Sieć A',
            'external_html' => '<div class="ad-ext">Test</div>',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $slot->refresh();
    expect($slot->mode)->toBe(AdSlotMode::OwnOnly)
        ->and($slot->external_provider)->toBe('Sieć A')
        ->and($slot->updated_by)->toBe($admin->id);

    // Utworzenie banera z uploadem obrazu (automatyczny odczyt wymiarów PNG) w Filament
    $upload = UploadedFile::fake()->image('baner-glowny.png', 728, 90);

    $tz = (string) config('app.display_timezone');
    Livewire::test(CreateAdBanner::class)
        ->fillForm([
            'slot_id' => $slot->id,
            'title' => 'Baner z panelu',
            'image_path' => $upload,
            'alt_text' => 'Baner promocyjny sklepu',
            'target_url' => 'https://sklep.example.com/oferta',
            'starts_at' => now()->subHour()->timezone($tz)->format('Y-m-d H:i:s'),
            'ends_at' => now()->addDays(7)->timezone($tz)->format('Y-m-d H:i:s'),
            'priority' => 25,
            'area_filter' => 'fauna',
            'city_key' => 'Poznań',
            'active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $banner = AdBanner::query()->where('title', 'Baner z panelu')->firstOrFail();
    expect($banner->image_path)->toStartWith('ads/banners/')
        ->and($banner->image_width)->toBe(728)
        ->and($banner->image_height)->toBe(90)
        ->and($banner->city_key)->toBe('poznan')
        ->and($banner->area_filter)->toBe('fauna')
        ->and($banner->priority)->toBe(25)
        ->and($banner->created_by)->toBe($admin->id);

    Storage::disk('public')->assertExists($banner->image_path);

    Livewire::test(ListAdBanners::class)
        ->assertCanSeeTableRecords([$banner]);

    Livewire::test(EditAdBanner::class, ['record' => $banner->getKey()])
        ->fillForm([
            'priority' => 40,
            'active' => false,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $banner->refresh();
    expect($banner->priority)->toBe(40)
        ->and($banner->active)->toBeFalse();

    // Audyt w activity_log
    $events = Activity::query()
        ->where('log_name', 'campaigns')
        ->orderBy('id')
        ->pluck('event')
        ->all();

    expect($events)->toContain('ad_slot_updated', 'ad_banner_created', 'ad_banner_updated');
});
