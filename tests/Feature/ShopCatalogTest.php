<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\DeleteShopCategory;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Actions\SaveShopCategory;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\SaveShopCategoryData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopCategory;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\OnlinePayments;
use App\Filament\Resources\ShopCategories\Pages\CreateShopCategory;
use App\Filament\Resources\ShopCategories\Pages\EditShopCategory;
use App\Filament\Resources\ShopCategories\Pages\ListShopCategories;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function importCatalogFixtures(): void
{
    $result = app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    expect($result->status)->toBe('imported');
}

function publishShopOffer(
    User $actor,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze = 2500,
    int $qty = 5,
    string $variant = '',
): Offer {
    $draft = app(SaveOffer::class)->handle($actor, $shop, new OfferData(
        locationId: $location->id,
        area: $area,
        legacyId: $legacyId,
        variant: $variant,
        priceGrosze: $priceGrosze,
        validFrom: now()->subDay(),
        validTo: now()->addDays(30),
        freeQty: $qty,
    ));

    return app(PublishOffer::class)->handle($actor, $draft);
}

it('builds category tree with accurate counts and hides empty subcategories', function () {
    importCatalogFixtures();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop();

    // Fauna: 2 ryby + 1 krewetka (brak ślimaków -> podkategoria slimaki ukryta)
    publishShopOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1200);
    publishShopOffer($owner, $shop, $location, Area::Fauna, 'FN0011', 1500);
    publishShopOffer($owner, $shop, $location, Area::Fauna, 'FN0150', 1800);

    // Care według rodzaju produktu: pokarm dla ryb, pokarm dla krewetek, nawóz, uzdatniacz, test
    publishShopOffer($owner, $shop, $location, Area::Care, 'CH0015', 3200);
    publishShopOffer($owner, $shop, $location, Area::Care, 'CH0007', 2900);
    publishShopOffer($owner, $shop, $location, Area::Care, 'CH0031', 4500);
    publishShopOffer($owner, $shop, $location, Area::Care, 'CH0046', 3900);
    publishShopOffer($owner, $shop, $location, Area::Care, 'CH0100', 5500);

    $tree = app(ShopCatalog::class)->tree();
    $bySlug = collect($tree)->keyBy('slug');

    expect($bySlug->keys()->all())->toBe(['ryby', 'rosliny', 'sprzet', 'pielegnacja', 'dekoracje']);
    expect($bySlug['ryby']->offerCount)->toBe(3);
    expect(collect($bySlug['ryby']->children)->pluck('offerCount', 'slug')->all())->toBe([
        'ryby-akwariowe' => 2,
        'krewetki-i-skorupiaki' => 1,
    ]);
    expect(collect($bySlug['ryby']->children)->pluck('slug')->all())->not->toContain('slimaki');

    expect($bySlug['pielegnacja']->offerCount)->toBe(5);
    expect(collect($bySlug['pielegnacja']->children)->pluck('offerCount', 'slug')->all())->toBe([
        'pokarmy' => 2,
        'nawozy' => 1,
        'uzdatniacze' => 1,
        'testy' => 1,
    ]);
    expect($bySlug['rosliny']->offerCount)->toBe(0);
    expect($bySlug['rosliny']->children)->toBe([]);
});

it('renders /sklep, /sklep/{department} and /sklep/{department}/{subcategory} with cards, header link and ad slots', function () {
    importCatalogFixtures();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop(name: 'Sklep Akwarystyczny Warta');

    $record = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0001')->firstOrFail();
    Photo::query()->create([
        'record_id' => $record->id,
        'url' => '/storage/kb/gupik.jpg',
        'licence' => 'CC BY 4.0',
        'verified' => true,
        'verified_at' => now(),
    ]);

    MerchantAccount::query()->create([
        'shop_id' => $shop->id,
        'provider' => OnlinePayments::driver(),
        'external_merchant_id' => 'ext-'.$shop->id,
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $offer = publishShopOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 2500);
    $offer->forceFill([
        'created_at' => now()->subDays(2),
        'stock_source' => StockSource::Integration,
        'stock_synced_at' => now(),
    ])->save();
    app(SetOfferPromotion::class)->handle($owner, $offer, 1990, now()->addMinute(), now()->addDays(5));
    $this->travel(2)->minutes();

    publishShopOffer($owner, $shop, $location, Area::Care, 'CH0015', 3100);

    $admin = User::factory()->admin()->create();
    $ryby = ShopCategory::query()->where('slug', 'ryby')->firstOrFail();
    app(SaveShopCategory::class)->handle($admin, new SaveShopCategoryData(
        parentId: null,
        slug: 'ryby',
        name: 'Ryby i bezkręgowce',
        area: Area::Fauna,
        intro: 'Wstęp działu ryby.',
        description: 'Rozszerzony opis działu pod paginacją.',
        seoTitle: null,
        seoDescription: null,
        sortOrder: 10,
        active: true,
    ), $ryby);

    $buyer = aquarist();

    $this->actingAs($buyer)->get('/sklep')
        ->assertOk()
        ->assertSee('href="'.route('shop.index').'"', false)
        ->assertSee('Sklep akwarystyczny')
        ->assertSee('data-ad-slot="shop_sidebar"', false)
        ->assertSee('Gupik Pawie Oczko')
        ->assertSee('Algae Wafers')
        ->assertSee('Sklep Akwarystyczny Warta')
        ->assertSee('Poznań')
        ->assertSee('19,90', false)
        ->assertSee('Najniższa cena', false)
        ->assertDontSee('offer-card-badge-instock', false)
        ->assertDontSee('Zobacz produkt')
        ->assertSee('loading="lazy"', false)
        ->assertSee('width="400"', false)
        ->assertSee('height="300"', false)
        ->assertSee('Dodaj do koszyka')
        ->assertSee('data-cart-add-form', false)
        ->assertDontSee('Dostępna ilość:');

    $this->actingAs($buyer)->get('/sklep/ryby')
        ->assertOk()
        ->assertSee('<h1>Ryby i bezkręgowce</h1>', false)
        ->assertSee('Wstęp działu ryby.')
        ->assertSee('Rozszerzony opis działu pod paginacją.')
        ->assertSee('Ryby akwariowe')
        ->assertDontSee('Ślimaki')
        ->assertSee('Gupik Pawie Oczko')
        ->assertDontSee('Algae Wafers');

    auth()->logout();

    $this->get('/sklep/ryby/ryby-akwariowe')
        ->assertOk()
        ->assertSee('<h1>Ryby akwariowe</h1>', false)
        ->assertSee('Gupik Pawie Oczko')
        ->assertSee('Dodaj do koszyka')
        ->assertSee(e(route('login', ['wroc' => '/sklep/ryby/ryby-akwariowe'])), false)
        ->assertDontSee('Zaloguj się, aby kupić')
        ->assertDontSee('data-cart-add-form', false)
        ->assertDontSee('Algae Wafers');

    $this->get('/sklep/pielegnacja/pokarmy')
        ->assertOk()
        ->assertSee('<h1>Pokarmy</h1>', false)
        ->assertSee('Algae Wafers')
        ->assertDontSee('Gupik Pawie Oczko');
});

it('filters and paginates category offers with 12 per page from settings and inline slot after 8th offer', function () {
    importCatalogFixtures();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shopPoznan, $owner1, $locPoznan] = openShop(nip: '5260250274', name: 'Sklep Poznań');
    [$shopKrakow, $owner2, $locKrakow] = openShop(nip: '5261040828', name: 'Sklep Kraków');
    app(SaveLocation::class)->handle($owner2, $shopKrakow, new LocationData(
        name: 'Krakowska',
        address: 'Floriańska 5',
        city: 'Kraków',
        latitude: 50.0614,
        longitude: 19.9366,
        postalCode: '31-019',
    ), $locKrakow);

    $ids = ['FN0001', 'FN0002', 'FN0003', 'FN0004', 'FN0005', 'FN0006', 'FN0007', 'FN0008', 'FN0009', 'FN0010', 'FN0011', 'FN0012', 'FN0013', 'FN0014'];
    foreach ($ids as $index => $legacyId) {
        publishShopOffer($owner1, $shopPoznan, $locPoznan, Area::Fauna, $legacyId, 1000 + ($index * 100));
    }
    publishShopOffer($owner2, $shopKrakow, $locKrakow, Area::Fauna, 'FN0015', 5000);

    // Strona 1: 12 z 15 ofert, slot shop_inline po 8. ofercie
    $page1 = $this->get('/sklep/ryby')
        ->assertOk()
        ->assertSee('Wyświetlono 1 do 12 z 15')
        ->assertSee('data-ad-slot="shop_inline"', false);

    $html = $page1->getContent();
    expect(substr_count((string) $html, 'data-offer-card'))->toBe(12);

    // Strona 2: pozostałe 3 oferty (brak 8. oferty, więc bez slotu śródlistowego)
    $this->get('/sklep/ryby?page=2')
        ->assertOk()
        ->assertSee('Wyświetlono 13 do 15 z 15');

    // Filtr miasta i ceny
    $this->get('/sklep/ryby?miasto=Kraków&cena_od=40')
        ->assertOk()
        ->assertSee('Sklep Kraków')
        ->assertDontSee('Sklep Poznań')
        ->assertSee('Liczba ofert: 1');

    // Zmiana ustawienia shop_per_page działa bez zmian w kodzie
    shopSetting(SettingKey::ListingConfig, ['per_page' => 24, 'shop_per_page' => 5, 'similar_limit' => 4, 'recent_views_limit' => 10]);
    $this->get('/sklep/ryby')
        ->assertOk()
        ->assertSee('Wyświetlono 1 do 5 z 15');
});

it('returns 404 for unknown, mismatched or inactive category slugs', function () {
    $this->get('/sklep/nieistniejacy-dzial')->assertNotFound();
    $this->get('/sklep/ryby/nieistniejaca-podkategoria')->assertNotFound();
    $this->get('/sklep/rosliny/ryby-akwariowe')->assertNotFound();

    ShopCategory::query()->where('slug', 'slimaki')->update(['active' => false]);
    $this->get('/sklep/ryby/slimaki')->assertNotFound();
});

it('outputs category SEO metadata, canonical, noindex on filters and BreadcrumbList JSON-LD', function () {
    config()->set('seo.indexable', true);
    importCatalogFixtures();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    [$shop, $owner, $location] = openShop();
    publishShopOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);

    $admin = User::factory()->admin()->create();
    $sub = ShopCategory::query()->where('slug', 'ryby-akwariowe')->firstOrFail();
    app(SaveShopCategory::class)->handle($admin, new SaveShopCategoryData(
        parentId: $sub->parent_id,
        slug: 'ryby-akwariowe',
        name: 'Ryby akwariowe',
        area: Area::Fauna,
        filterColumn: 'Typ',
        filterValue: 'Ryba',
        intro: 'Ryby słodkowodne do zbiorników domowych.',
        description: null,
        seoTitle: 'Ryby akwariowe w lokalnych sklepach | Aikwarium',
        seoDescription: 'Sprawdź ceny i dostępność ryb akwariowych w lokalnych sklepach.',
        sortOrder: 10,
        active: true,
    ), $sub);

    // Własne pola SEO + canonical + BreadcrumbList
    $subUrl = route('shop.subcategory', ['ryby', 'ryby-akwariowe']);
    $this->get('/sklep/ryby/ryby-akwariowe')
        ->assertOk()
        ->assertSee('<title>Ryby akwariowe w lokalnych sklepach | Aikwarium</title>', false)
        ->assertSee('<meta name="description" content="Sprawdź ceny i dostępność ryb akwariowych w lokalnych sklepach.">', false)
        ->assertSee('<link rel="canonical" href="'.$subUrl.'">', false)
        ->assertDontSee('noindex', false)
        ->assertSee('"@type":"BreadcrumbList"', false)
        ->assertSee('"name":"Ryby akwariowe"', false);

    // Domyślne pola SEO z nazwy kategorii na dziale bez nadpisań
    $deptUrl = route('shop.department', 'sprzet');
    $this->get('/sklep/sprzet')
        ->assertOk()
        ->assertSee('<title>Sprzęt | Sklep | Aikwarium</title>', false)
        ->assertSee('<link rel="canonical" href="'.$deptUrl.'">', false);

    // ?page=2 kanoniczny bez filtrów
    $this->get('/sklep/ryby/ryby-akwariowe?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.$subUrl.'?page=2">', false)
        ->assertDontSee('noindex', false);

    // Filtry i sortowanie: noindex,follow i brak kanonicznego linku
    $this->get('/sklep/ryby/ryby-akwariowe?miasto=Poznań')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertDontSee('<link rel="canonical"', false);

    $this->get('/sklep/ryby/ryby-akwariowe?sortuj=cena_rosnaco')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertDontSee('<link rel="canonical"', false);
});

it('enforces Policy, validation, CRUD and audit log in SaveShopCategory, DeleteShopCategory and admin panel', function () {
    shopSetting(SettingKey::AdminTwoFactorRequired, false);

    $regularUser = aquarist();
    $admin = User::factory()->admin()->create();
    $ryby = ShopCategory::query()->where('slug', 'ryby')->firstOrFail();

    // Policy: zwykły użytkownik nie może tworzyć, edytować ani usuwać kategorii
    expect(fn () => app(SaveShopCategory::class)->handle($regularUser, new SaveShopCategoryData(
        parentId: $ryby->id,
        slug: 'pielegnice',
        name: 'Pielęgnice',
        area: Area::Fauna,
        filterColumn: 'Typ',
        filterValue: 'Ryba',
    )))->toThrow(AuthorizationException::class);

    // Walidacja: seo_title maksymalnie 65 znaków
    expect(fn () => app(SaveShopCategory::class)->handle($admin, new SaveShopCategoryData(
        parentId: $ryby->id,
        slug: 'za-dlugi-tytul',
        name: 'Test SEO',
        area: Area::Fauna,
        filterColumn: 'Typ',
        filterValue: 'Ryba',
        seoTitle: str_repeat('a', 66),
    )))->toThrow(ValidationException::class);

    // Policy: nie można usunąć działu, który posiada podkategorie
    expect(fn () => app(DeleteShopCategory::class)->handle($admin, $ryby))
        ->toThrow(AuthorizationException::class);

    // Panel Filament: lista, tworzenie, edycja i audyt
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');
    Filament::bootCurrentPanel();

    Livewire::test(ListShopCategories::class)
        ->assertOk()
        ->assertSee('Ryby i bezkręgowce');

    Livewire::test(CreateShopCategory::class)
        ->fillForm([
            'parent_id' => $ryby->id,
            'name' => 'Ryby ławicowe',
            'slug' => 'ryby-lawicowe',
            'area' => Area::Fauna->value,
            'filter_column' => 'Typ',
            'filter_value' => 'Ryba',
            'intro' => 'Krótki wstęp kategorii.',
            'description' => 'Pełny opis kategorii.',
            'seo_title' => 'Ryby ławicowe | Aikwarium',
            'seo_description' => 'Oferty ryb ławicowych w sklepach.',
            'sort_order' => 99,
            'active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = ShopCategory::query()->where('slug', 'ryby-lawicowe')->first();
    expect($created)->not->toBeNull();
    expect($created?->updated_by)->toBe($admin->id);

    Livewire::test(EditShopCategory::class, ['record' => $created->getRouteKey()])
        ->fillForm([
            'name' => 'Ryby ławicowe i stadne',
            'seo_title' => 'Ryby ławicowe i stadne | Aikwarium',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($created->refresh()->name)->toBe('Ryby ławicowe i stadne');

    app(DeleteShopCategory::class)->handle($admin, $created);
    expect(ShopCategory::query()->where('slug', 'ryby-lawicowe')->exists())->toBeFalse();

    $events = DB::table('activity_log')
        ->where('log_name', 'shop_categories')
        ->where('causer_id', $admin->id)
        ->pluck('event')
        ->all();

    expect($events)->toContain('created', 'updated', 'deleted');
});

it('renders mobile-friendly offer card button labels, full shop name and concise delivery lines without city repetition', function () {
    importCatalogFixtures();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // Sklep z długą nazwą w Krakowie: dowóz do 50 km oraz wysyłka kurierska
    [$shopDelivery, $owner1, $locKrakow] = openShop(nip: '5260250274', name: 'Akwarium Testowe Centrum');
    $locKrakow = app(SaveLocation::class)->handle($owner1, $shopDelivery, new LocationData(
        name: 'Krakowska',
        address: 'Floriańska 5',
        city: 'Kraków',
        latitude: 50.064650,
        longitude: 19.944980,
        deliveryEnabled: true,
        deliveryRadiusKm: 50,
        deliveryFeeGrosze: 1500,
        postalCode: '31-019',
    ), $locKrakow);
    app(SaveShippingMethod::class)->handle(
        $owner1,
        $shopDelivery,
        $locKrakow,
        new ShippingMethodData('Kurier DPD', 1500, 15000, true, 0),
    );

    // Fauna (niewysyłalna) -> sam dowóz; Care (wysyłalne) -> wysyłka i dowóz
    publishShopOffer($owner1, $shopDelivery, $locKrakow, Area::Fauna, 'FN0001', 2500);
    publishShopOffer($owner1, $shopDelivery, $locKrakow, Area::Care, 'CH0015', 3200);

    // Sklep bez dowozu i bez wysyłki -> sam odbiór osobisty
    [$shopPickup, $owner2, $locGdansk] = openShop(nip: '7740001454', name: 'Akwarium Odbiorowe');
    $locGdansk = app(SaveLocation::class)->handle($owner2, $shopPickup, new LocationData(
        name: 'Gdańska',
        address: 'Długa 10',
        city: 'Gdańsk',
        latitude: 54.3520,
        longitude: 18.6466,
        postalCode: '80-827',
    ), $locGdansk);
    publishShopOffer($owner2, $shopPickup, $locGdansk, Area::Fauna, 'FN0011', 1800);

    // Sklep z samą wysyłką bez dowozu -> sama wysyłka kurierska
    [$shopShipping, $owner3, $locGdynia] = openShop(nip: '5252344078', name: 'Sklep Kurierski Bałtyk');
    $locGdynia = app(SaveLocation::class)->handle($owner3, $shopShipping, new LocationData(
        name: 'Gdyńska',
        address: 'Morska 3',
        city: 'Gdynia',
    ), $locGdynia);
    app(SaveShippingMethod::class)->handle(
        $owner3,
        $shopShipping,
        $locGdynia,
        new ShippingMethodData('InPost', 1200, null, true, 0),
    );
    publishShopOffer($owner3, $shopShipping, $locGdynia, Area::Care, 'CH0007', 2900);

    $buyer = aquarist();
    $response = $this->actingAs($buyer)->get('/sklep')
        ->assertOk()
        ->assertSee('<span class="offer-card-cta-label-short">Do koszyka</span>', false)
        ->assertSee('<span class="offer-card-cta-label-full">Dodaj do koszyka</span>', false)
        ->assertSee('aria-label="Dodaj do koszyka: Gupik Pawie Oczko, Akwarium Testowe Centrum"', false)
        ->assertSee('>Akwarium Testowe Centrum</a>', false)
        ->assertSee('<span class="offer-card-city">Kraków</span>', false)
        ->assertSee('title="Dowóz do 50 km od Kraków · Tylko odbiór i dowóz"', false);

    $html = (string) $response->getContent();
    preg_match_all('/<span class="offer-card-delivery-text tabular-nums">([^<]+)<\/span>/', $html, $matches);
    $deliveryLines = $matches[1];

    expect($deliveryLines)->toContain(
        'Dowóz do 50 km',
        'Wysyłka kurierem, Dowóz do 50 km',
        'Odbiór osobisty',
        'Wysyłka kurierem',
    );
    foreach ($deliveryLines as $line) {
        expect($line)->not->toContain('od Kraków')
            ->not->toContain('od Gdańsk')
            ->not->toContain('od Gdynia');
    }

    // Gość również dostaje krótki napis dla wąskich ekranów i pełny aria-label
    auth()->logout();
    $this->get('/sklep')
        ->assertOk()
        ->assertSee('<span class="offer-card-cta-label-short">Do koszyka</span>', false)
        ->assertSee('<span class="offer-card-cta-label-full">Dodaj do koszyka</span>', false)
        ->assertSee('aria-label="Dodaj do koszyka: Gupik Pawie Oczko, Akwarium Testowe Centrum, wymaga logowania"', false);
});
