<?php

use App\Domain\IdentityAccess\Actions\ApproveShopApplication;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\EvaluateShop;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShopCompanyProfile;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Services\Actions\ModerateServiceOffer;
use App\Domain\Shops\Services\Actions\PublishServiceOffer;
use App\Domain\Shops\Services\Actions\SaveServiceCategory;
use App\Domain\Shops\Services\Actions\SaveServiceOffer;
use App\Domain\Shops\Services\Actions\WithdrawServiceOffer;
use App\Domain\Shops\Services\Data\ServiceCategoryData;
use App\Domain\Shops\Services\Data\ServiceOfferData;
use App\Domain\Shops\Services\Data\ServiceOfferPhotoData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use App\Filament\Resources\ServiceCategories\Pages\CreateServiceCategory;
use App\Filament\Resources\ServiceCategories\Pages\EditServiceCategory;
use App\Filament\Resources\ServiceCategories\Pages\ListServiceCategories;
use App\Filament\Resources\ServiceOffers\Pages\ListServiceOffers as AdminListServiceOffers;
use App\Filament\Shop\Pages\ApiIntegrationPage;
use App\Filament\Shop\Pages\CatalogPhotos;
use App\Filament\Shop\Pages\CompanyProfile;
use App\Filament\Shop\Pages\LocalDemand;
use App\Filament\Shop\Pages\OfferImport;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Resources\Offers\OfferResource;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Filament\Shop\Resources\ServiceOffers\Pages\CreateServiceOffer;
use App\Filament\Shop\Resources\ServiceOffers\Pages\EditServiceOffer;
use App\Filament\Shop\Resources\ServiceOffers\Pages\ListServiceOffers;
use App\Filament\Shop\Resources\ServiceOffers\ServiceOfferResource;
use App\Filament\Shop\Resources\StockItems\StockItemResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/** @return array{0: Shop, 1: User, 2: Location} */
function openCompanyWithProfile(
    ShopProfile $profile,
    string $nip = '5260250274',
    string $name = 'Firma Akwarystyczna',
    bool $withLocation = true,
): array {
    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle(
        owner: $owner,
        name: $name,
        nip: $nip,
        address: 'ul. Wodna 1, Poznań',
        contactPhone: '+48 600 100 200',
        contactEmail: $owner->email,
        prohibitedSpeciesDeclaredAt: $profile->requiresProhibitedSpeciesDeclaration() ? now() : null,
        profileType: $profile,
    );

    $location = null;
    if ($withLocation) {
        $location = app(SaveLocation::class)->handle(
            $owner,
            $shop,
            new LocationData('Baza główna', 'ul. Wodna 1', 'Poznań', hideStreetAddress: $profile === ShopProfile::ServiceProvider),
        );
        $shop->refresh();
    }

    return [$shop, $owner, $location ?? new Location];
}

function starterServiceCategory(string $slug = 'serwis-i-czyszczenie'): ServiceCategory
{
    return ServiceCategory::query()->where('slug', $slug)->firstOrFail();
}

function sampleServiceOfferData(
    Location $location,
    ?ServiceCategory $category = null,
    string $title = 'Kompleksowe czyszczenie akwarium',
    int $priceFrom = 15000,
    ?int $priceTo = 35000,
    ServicePriceUnit $unit = ServicePriceUnit::Service,
    ServiceMode $mode = ServiceMode::Onsite,
    ?int $radiusKm = 30,
    ?int $travelFee = 0,
    ?array $photos = null,
): ServiceOfferData {
    return new ServiceOfferData(
        locationId: $location->id,
        categoryId: ($category ?? starterServiceCategory())->id,
        title: $title,
        description: 'Regularny serwis, podmiana wody, przycinanie roślin oraz czyszczenie filtra.',
        priceFromGrosze: $priceFrom,
        priceToGrosze: $priceTo,
        priceUnit: $unit,
        serviceMode: $mode,
        serviceRadiusKm: $radiusKm,
        travelFeeGrosze: $travelFee,
        leadTimeLabel: '2-4 dni robocze',
        photos: $photos,
    );
}

it('seeds six starter service categories', function (): void {
    $slugs = ServiceCategory::query()->orderBy('sort_order')->pluck('slug')->all();

    expect($slugs)->toBe([
        'zakladanie-akwarium',
        'serwis-i-czyszczenie',
        'szkolenia-i-konsultacje',
        'opieka-wakacyjna',
        'przeprowadzka-akwarium',
        'sprzet-i-pomiary',
    ]);
});

it('handles all three profiles in registration and approval with conditional prohibited species declaration', function (): void {
    shopSetting(SettingKey::RegistrationRate, ['max' => 50, 'window_seconds' => 900]);
    $admin = User::factory()->admin()->create();
    $token = Crypt::encryptString((string) now()->subSeconds(10)->timestamp);

    $basePayload = static fn (string $email, string $nip, string $profile, bool $withDeclaration): array => [
        'form_token' => $token,
        'name' => 'Jan Kowalski',
        'email' => $email,
        'password' => 'TajneHaslo123!',
        'password_confirmation' => 'TajneHaslo123!',
        'profile_type' => $profile,
        'company_name' => 'Firma '.$profile,
        'nip' => $nip,
        'address' => 'ul. Rybna 5, Poznań',
        'phone' => '+48 600 200 300',
        'terms' => '1',
        'privacy' => '1',
        'adult' => '1',
        'shop_terms' => '1',
        ...($withDeclaration ? ['prohibited_species' => '1'] : []),
    ];

    // Sklep bez oświadczenia o gatunkach zakazanych zostaje odrzucony
    $this->post('/rejestracja/sklep', $basePayload('shop-fail@example.test', '5260250274', 'shop', false))
        ->assertSessionHasErrors('prohibited_species');

    // Oba bez oświadczenia o gatunkach zakazanych zostaje odrzucone
    $this->post('/rejestracja/sklep', $basePayload('both-fail@example.test', '7740001454', 'both', false))
        ->assertSessionHasErrors('prohibited_species');

    // Usługodawca bez oświadczenia o gatunkach zakazanych przechodzi poprawnie
    $this->post('/rejestracja/sklep', $basePayload('service@example.test', '1234563218', 'service_provider', false))
        ->assertRedirect(route('register.done'));

    // Sklep i oba z oświadczeniem przechodzą poprawnie
    $this->post('/rejestracja/sklep', $basePayload('shop@example.test', '5260250274', 'shop', true))
        ->assertRedirect(route('register.done'));

    $this->post('/rejestracja/sklep', $basePayload('both@example.test', '7740001454', 'both', true))
        ->assertRedirect(route('register.done'));

    $serviceApp = ShopApplication::query()->where('nip', '1234563218')->firstOrFail();
    $shopApp = ShopApplication::query()->where('nip', '5260250274')->firstOrFail();
    $bothApp = ShopApplication::query()->where('nip', '7740001454')->firstOrFail();

    expect($serviceApp->profile_type)->toBe('service_provider')
        ->and($serviceApp->prohibited_species_declared_at)->toBeNull()
        ->and($shopApp->profile_type)->toBe('shop')
        ->and($shopApp->prohibited_species_declared_at)->not->toBeNull()
        ->and($bothApp->profile_type)->toBe('both')
        ->and($bothApp->prohibited_species_declared_at)->not->toBeNull();

    // Zatwierdzenie przenosi profile do modeli Shop
    $approve = app(ApproveShopApplication::class);
    $approve->handle($admin, $serviceApp);
    $approve->handle($admin, $shopApp);
    $approve->handle($admin, $bothApp);

    $serviceShop = Shop::query()->where('nip', '1234563218')->firstOrFail();
    $regularShop = Shop::query()->where('nip', '5260250274')->firstOrFail();
    $bothShop = Shop::query()->where('nip', '7740001454')->firstOrFail();

    expect($serviceShop->profile_type)->toBe(ShopProfile::ServiceProvider)
        ->and($serviceShop->prohibited_species_declared_at)->toBeNull()
        ->and($regularShop->profile_type)->toBe(ShopProfile::Shop)
        ->and($regularShop->prohibited_species_declared_at)->not->toBeNull()
        ->and($bothShop->profile_type)->toBe(ShopProfile::Both)
        ->and($bothShop->prohibited_species_declared_at)->not->toBeNull();
});

it('activates pure service provider without 50-offer product threshold while keeping threshold for shop and both', function (): void {
    [$serviceShop, $serviceOwner] = openCompanyWithProfile(ShopProfile::ServiceProvider, '1234563218', 'Aqua Serwis', withLocation: false);
    expect($serviceShop->state)->toBe(ShopState::Preparation);

    // Bez czynnej lokalizacji nadal w przygotowaniu
    app(EvaluateShop::class)->handle($serviceShop);
    expect($serviceShop->refresh()->state)->toBe(ShopState::Preparation);

    // Po dodaniu czynnej lokalizacji z ukrytym adresem ulicy aktywuje się od razu (0 ofert produktowych)
    $location = app(SaveLocation::class)->handle(
        $serviceOwner,
        $serviceShop,
        new LocationData('Baza mobilna', 'ul. Polna 3', 'Poznań', hideStreetAddress: true),
    );
    expect($location->hide_street_address)->toBeTrue()
        ->and($serviceShop->refresh()->state)->toBe(ShopState::Active)
        ->and($serviceShop->activated_at)->not->toBeNull();

    // Sklep i profil „oba” nadal podlegają progowi 50 ofert produktowych
    [$shopOnly] = openCompanyWithProfile(ShopProfile::Shop, '5260250274', 'Sklep Zwykły');
    [$bothShop] = openCompanyWithProfile(ShopProfile::Both, '7740001454', 'Sklep i Serwis');

    expect($shopOnly->state)->toBe(ShopState::Preparation)
        ->and($bothShop->state)->toBe(ShopState::Preparation);
});

it('blocks warehouse, product offers, and orders for pure service provider and supports switching profile to both', function (): void {
    [$serviceShop, $serviceOwner, $serviceLocation] = openCompanyWithProfile(ShopProfile::ServiceProvider, '1234563218', 'Tylko Usługi');
    [$productShop, $productOwner] = openCompanyWithProfile(ShopProfile::Shop, '5260250274', 'Tylko Produkty');
    [$bothShop] = openCompanyWithProfile(ShopProfile::Both, '7740001454', 'Produkty i Usługi');

    $access = app(Access::class);
    expect($access->supportsProducts($serviceShop))->toBeFalse()
        ->and($access->supportsServices($serviceShop))->toBeTrue()
        ->and($access->supportsProducts($productShop))->toBeTrue()
        ->and($access->supportsServices($productShop))->toBeFalse()
        ->and($access->supportsProducts($bothShop))->toBeTrue()
        ->and($access->supportsServices($bothShop))->toBeTrue();

    // ResolveAccess odmawia modułu magazynu dla czystego usługodawcy
    $resolve = app(ResolveAccess::class);
    $readDecision = $resolve->handle($serviceOwner, Feature::ShopBackofficeRead, ['shop_id' => $serviceShop->id]);
    $writeDecision = $resolve->handle($serviceOwner, Feature::ShopBackofficeWrite, ['shop_id' => $serviceShop->id]);
    expect($readDecision->allowed)->toBeFalse()
        ->and($readDecision->reason)->toBe('service_provider_only')
        ->and($writeDecision->allowed)->toBeFalse()
        ->and($writeDecision->reason)->toBe('service_provider_only');

    // Akcja domenowa ofert produktowych blokuje czystego usługodawcę
    expect(fn () => app(SaveOffer::class)->handle(
        $serviceOwner,
        $serviceShop,
        offerData($serviceLocation, 'RY0001'),
    ))->toThrow(AuthorizationException::class);

    // W panelu sklepu zasoby produktowe i magazyn są ukryte i zablokowane (403)
    inShopPanel($serviceShop, $serviceOwner);
    expect(OfferResource::canViewAny())->toBeFalse()
        ->and(OrderResource::canViewAny())->toBeFalse()
        ->and(StockItemResource::canViewAny())->toBeFalse()
        ->and(DeliveryResource::canViewAny())->toBeFalse()
        ->and(OfferImport::canAccess())->toBeFalse()
        ->and(LocalDemand::canAccess())->toBeFalse()
        ->and(CatalogPhotos::canAccess())->toBeFalse()
        ->and(ApiIntegrationPage::canAccess())->toBeFalse()
        ->and(ServiceOfferResource::canViewAny())->toBeTrue();

    $this->actingAs($serviceOwner)
        ->get("/panel-sklepu/{$serviceShop->id}/oferty")
        ->assertForbidden();
    $this->actingAs($serviceOwner)
        ->get("/panel-sklepu/{$serviceShop->id}/zamowienia")
        ->assertForbidden();
    $this->actingAs($serviceOwner)
        ->get("/panel-sklepu/{$serviceShop->id}/magazyn")
        ->assertForbidden();
    $this->actingAs($serviceOwner)
        ->get("/panel-sklepu/{$serviceShop->id}/oferty-uslug")
        ->assertOk();

    // Czysty sklep nie widzi ofert usług przed przełączeniem profilu
    inShopPanel($productShop, $productOwner);
    expect(ServiceOfferResource::canViewAny())->toBeFalse();
    $this->actingAs($productOwner)
        ->get("/panel-sklepu/{$productShop->id}/oferty-uslug")
        ->assertForbidden();

    // Przełączenie profilu sklepu na „oba” w ustawieniach (CompanyProfile) odblokowuje usługi bez ponownej weryfikacji NIP
    Livewire::test(CompanyProfile::class)
        ->fillForm([
            'profile_type' => ShopProfile::Both->value,
            'address' => 'ul. Wodna 1, Poznań',
            'contact_email' => $productOwner->email,
            'contact_phone' => '+48 600 100 200',
            'declare_prohibited_species' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $productShop->refresh();
    expect($productShop->profile_type)->toBe(ShopProfile::Both);

    inShopPanel($productShop, $productOwner);
    expect(ServiceOfferResource::canViewAny())->toBeTrue()
        ->and(OfferResource::canViewAny())->toBeTrue();

    // Próba ograniczenia profilu z „oba” z powrotem do „sklep” jest odrzucana
    expect(fn () => app(SaveShopCompanyProfile::class)->handle(
        $productOwner,
        $productShop,
        new ShopCompanyProfileData(
            address: 'ul. Wodna 1, Poznań',
            contactEmail: $productOwner->email,
            contactPhone: '+48 600 100 200',
            declareProhibitedSpecies: true,
            profileType: ShopProfile::Shop,
        ),
    ))->toThrow(ValidationException::class);

    // Rozszerzenie usługodawcy na „oba” wymaga oświadczenia o gatunkach zakazanych
    expect(fn () => app(SaveShopCompanyProfile::class)->handle(
        $serviceOwner,
        $serviceShop,
        new ShopCompanyProfileData(
            address: 'ul. Wodna 1, Poznań',
            contactEmail: $serviceOwner->email,
            contactPhone: '+48 600 100 200',
            declareProhibitedSpecies: false,
            profileType: ShopProfile::Both,
        ),
    ))->toThrow(ValidationException::class);
});

it('validates service offer CRUD, price range, radius, photos, limits, and withdraw flow', function (): void {
    Storage::fake('public');
    [$shop, $owner, $location] = openCompanyWithProfile(ShopProfile::ServiceProvider, '1234563218', 'Aqua Serwis');
    $category = starterServiceCategory();

    shopSetting(SettingKey::ServiceOffers, [
        'moderation_enabled' => false,
        'max_per_shop' => 1,
        'max_radius_km' => 100,
        'min_price_grosze' => 500,
        'max_price_grosze' => 500000,
        'max_photos' => 2,
        'photo_max_mb' => 5,
    ]);
    shopSetting(SettingKey::ShopPhotosRequireApproval, true);

    $save = app(SaveServiceOffer::class);
    $publish = app(PublishServiceOffer::class);
    $withdraw = app(WithdrawServiceOffer::class);

    // Walidacja: cena poniżej minimum
    expect(fn () => $save->handle($owner, $shop, sampleServiceOfferData($location, $category, priceFrom: 100, priceTo: 1000)))
        ->toThrow(ValidationException::class);

    // Walidacja: cena do mniejsza niż cena od
    expect(fn () => $save->handle($owner, $shop, sampleServiceOfferData($location, $category, priceFrom: 20000, priceTo: 15000)))
        ->toThrow(ValidationException::class);

    // Walidacja: brak promienia dla trybu z dojazdem oraz przekroczenie maks. promienia
    expect(fn () => $save->handle($owner, $shop, sampleServiceOfferData($location, $category, mode: ServiceMode::Onsite, radiusKm: null)))
        ->toThrow(ValidationException::class);
    expect(fn () => $save->handle($owner, $shop, sampleServiceOfferData($location, $category, mode: ServiceMode::Both, radiusKm: 120)))
        ->toThrow(ValidationException::class);

    // Walidacja: limit zdjęć (maks. 2)
    expect(fn () => $save->handle($owner, $shop, sampleServiceOfferData(
        $location,
        $category,
        photos: [
            new ServiceOfferPhotoData('photos/services/1.jpg', 'Zdjęcie 1', 0),
            new ServiceOfferPhotoData('photos/services/2.jpg', 'Zdjęcie 2', 1),
            new ServiceOfferPhotoData('photos/services/3.jpg', 'Zdjęcie 3', 2),
        ],
    )))->toThrow(ValidationException::class);

    // Zapis stacjonarny zeruje promień i opłatę za dojazd; zdjęcia dostają status pending
    $first = $save->handle($owner, $shop, sampleServiceOfferData(
        $location,
        $category,
        title: 'Konsultacja w pracowni',
        priceFrom: 10000,
        priceTo: null,
        unit: ServicePriceUnit::Hour,
        mode: ServiceMode::Stationary,
        radiusKm: 40,
        travelFee: 5000,
        photos: [new ServiceOfferPhotoData('photos/services/a.jpg', 'Pracownia', 0)],
    ));

    expect($first->state)->toBe(ServiceOfferState::Draft)
        ->and($first->service_radius_km)->toBeNull()
        ->and($first->travel_fee_grosze)->toBeNull()
        ->and($first->photos)->toHaveCount(1)
        ->and($first->photos[0]->verification_state)->toBe(ServicePhotoVerificationState::Pending);

    // Publikacja przy wyłączonej moderacji publikuje od razu
    $first = $publish->handle($owner, $first);
    expect($first->state)->toBe(ServiceOfferState::Published)
        ->and($first->published_at)->not->toBeNull();

    // Limit max_per_shop = 1 blokuje publikację drugiej oferty
    $second = $save->handle($owner, $shop, sampleServiceOfferData($location, $category, title: 'Serwis dojazdowy'));
    expect(fn () => $publish->handle($owner, $second))
        ->toThrow(ValidationException::class);

    // Wycofanie pierwszej zwalnia limit i pozwala opublikować drugą
    $first = $withdraw->handle($owner, $first);
    expect($first->state)->toBe(ServiceOfferState::Withdrawn);

    $second = $publish->handle($owner, $second);
    expect($second->state)->toBe(ServiceOfferState::Published);

    // CRUD w panelu sklepu Filament (utworzenie ze zdjęciem i edycja)
    inShopPanel($shop, $owner);
    $upload = UploadedFile::fake()->image('serwis.png', 400, 300);

    Livewire::test(CreateServiceOffer::class)
        ->fillForm([
            'title' => 'Zakładanie akwarium roślinnego',
            'category_id' => starterServiceCategory('zakladanie-akwarium')->id,
            'location_id' => $location->id,
            'lead_time_label' => '7 dni',
            'description' => 'Projekt, dobór podłoża, sadzenie roślin oraz pełne uruchomienie filtra i CO2.',
            'price_from' => 500,
            'price_to' => 1200,
            'price_unit' => ServicePriceUnit::Service->value,
            'service_mode' => ServiceMode::Both->value,
            'service_radius_km' => 50,
            'travel_fee' => 0,
            'photos' => [
                [
                    'path' => [$upload],
                    'alt_text' => 'Przykładowa aranżacja zbiornika',
                ],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = ServiceOffer::query()->where('title', 'Zakładanie akwarium roślinnego')->firstOrFail();
    expect($created->price_from_grosze)->toBe(50000)
        ->and($created->price_to_grosze)->toBe(120000)
        ->and($created->travel_fee_grosze)->toBe(0)
        ->and($created->service_radius_km)->toBe(50)
        ->and($created->photos)->toHaveCount(1);
    Storage::disk('public')->assertExists($created->photos[0]->path);

    Livewire::test(ListServiceOffers::class)
        ->assertCanSeeTableRecords([$first, $second, $created]);

    Livewire::test(EditServiceOffer::class, ['record' => $created->getKey()])
        ->fillForm([
            'price_from' => 600,
            'price_to' => 1500,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($created->refresh()->price_from_grosze)->toBe(60000)
        ->and($created->price_to_grosze)->toBe(150000);
});

it('enforces moderation workflow and admin category management with SEO fields and audit', function (): void {
    shopSetting(SettingKey::AdminTwoFactorRequired, false);
    shopSetting(SettingKey::ServiceOffers, [
        'moderation_enabled' => true,
        'max_per_shop' => 50,
        'max_radius_km' => 150,
        'min_price_grosze' => 100,
        'max_price_grosze' => 10000000,
        'max_photos' => 6,
        'photo_max_mb' => 5,
    ]);
    shopSetting(SettingKey::ShopPhotosRequireApproval, true);

    $admin = User::factory()->admin()->create();
    [$shop, $owner, $location] = openCompanyWithProfile(ShopProfile::ServiceProvider, '1234563218', 'Serwis Moderowany');

    // Panel admina: CRUD kategorii z polami SEO i limitem 2 poziomów
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');

    $root = starterServiceCategory('serwis-i-czyszczenie');
    Livewire::test(CreateServiceCategory::class)
        ->fillForm([
            'name' => 'Usuwanie glonów',
            'slug' => 'usuwanie-glonow',
            'parent_id' => $root->id,
            'sort_order' => 15,
            'active' => true,
            'intro' => 'Specjalistyczne oczyszczanie zbiorników.',
            'seo_title' => 'Usuwanie glonów w akwarium | Aikwarium',
            'seo_description' => 'Zamów profesjonalne usuwanie glonów z akwarium słodkowodnego.',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $child = ServiceCategory::query()->where('slug', 'usuwanie-glonow')->firstOrFail();
    expect($child->parent_id)->toBe($root->id)
        ->and($child->seo_title)->toBe('Usuwanie glonów w akwarium | Aikwarium')
        ->and($child->updated_by)->toBe($admin->id);

    // Próba utworzenia 3. poziomu kategorii jest odrzucana
    expect(fn () => app(SaveServiceCategory::class)->handle(
        $admin,
        new ServiceCategoryData(name: 'Trzeci poziom', slug: 'trzeci-poziom', parentId: $child->id),
    ))->toThrow(ValidationException::class);

    Livewire::test(ListServiceCategories::class)
        ->assertCanSeeTableRecords([$root, $child]);

    Livewire::test(EditServiceCategory::class, ['record' => $child->getKey()])
        ->fillForm(['seo_title' => 'Usuwanie glonów z akwarium | Aikwarium'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($child->refresh()->seo_title)->toBe('Usuwanie glonów z akwarium | Aikwarium');

    // Publikacja oferty przy włączonej moderacji trafia do pending_moderation
    $offer = app(SaveServiceOffer::class)->handle(
        $owner,
        $shop,
        sampleServiceOfferData(
            $location,
            $child,
            title: 'Odsysanie glonów',
            photos: [new ServiceOfferPhotoData('photos/services/glony.jpg', 'Przed serwisem', 0)],
        ),
    );
    $offer = app(PublishServiceOffer::class)->handle($owner, $offer);
    expect($offer->state)->toBe(ServiceOfferState::PendingModeration);

    // Admin odrzuca z powodem
    $moderate = app(ModerateServiceOffer::class);
    $offer = $moderate->reject($admin, $offer, 'Uzupełnij dokładny zakres usługi.');
    expect($offer->state)->toBe(ServiceOfferState::Rejected)
        ->and($offer->moderation_reason)->toBe('Uzupełnij dokładny zakres usługi.');

    // Edycja odrzuconej oferty cofa ją do szkicu i czyści powód, ponowna publikacja wysyła do moderacji
    $offer = app(SaveServiceOffer::class)->handle(
        $owner,
        $shop,
        sampleServiceOfferData($location, $child, title: 'Odsysanie glonów i stabilizacja parametrów'),
        $offer,
    );
    expect($offer->state)->toBe(ServiceOfferState::Draft)
        ->and($offer->moderation_reason)->toBeNull();

    $offer = app(PublishServiceOffer::class)->handle($owner, $offer);
    expect($offer->state)->toBe(ServiceOfferState::PendingModeration);

    // Admin zatwierdza ofertę i oczekujące zdjęcia
    $offer = $moderate->approve($admin, $offer);
    $approvedPhotos = $moderate->approvePendingPhotos($admin, $offer);
    expect($offer->state)->toBe(ServiceOfferState::Published)
        ->and($offer->published_at)->not->toBeNull()
        ->and($approvedPhotos)->toBe(1)
        ->and($offer->photos()->firstOrFail()->verification_state)->toBe(ServicePhotoVerificationState::Approved)
        ->and($offer->photos()->firstOrFail()->verified_by)->toBe($admin->id);

    Livewire::test(AdminListServiceOffers::class)
        ->assertCanSeeTableRecords([$offer]);

    // Audyt w activity_log
    $categoryEvents = Activity::query()->where('log_name', 'service_categories')->pluck('event')->all();
    $offerEvents = Activity::query()->where('log_name', 'service_offers')->pluck('event')->all();

    expect($categoryEvents)->toContain('service_category_created', 'service_category_updated')
        ->and($offerEvents)->toContain(
            'service_offer_submitted_for_moderation',
            'service_offer_rejected',
            'service_offer_approved',
            'service_offer_photos_approved',
        );
});

it('enforces ServiceCategoryPolicy and ServiceOfferPolicy across roles and tenants', function (): void {
    shopSetting(SettingKey::AdminTwoFactorRequired, false);

    $admin = User::factory()->admin()->create();
    $regularUser = User::factory()->create();
    [$serviceShopA, $ownerA, $locA] = openCompanyWithProfile(ShopProfile::ServiceProvider, '1234563218', 'Serwis A');
    [$serviceShopB, $ownerB] = openCompanyWithProfile(ShopProfile::ServiceProvider, '7740001454', 'Serwis B');
    [$productShop, $productOwner] = openCompanyWithProfile(ShopProfile::Shop, '5260250274', 'Sklep C');
    $staffA = staffOf($serviceShopA, $ownerA);

    $category = starterServiceCategory();
    $offerA = app(SaveServiceOffer::class)->handle($ownerA, $serviceShopA, sampleServiceOfferData($locA, $category));

    // ServiceCategoryPolicy: tylko admin
    expect(Gate::forUser($admin)->allows('viewAny', ServiceCategory::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('create', ServiceCategory::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('update', $category))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('delete', $category))->toBeFalse()
        ->and(Gate::forUser($ownerA)->allows('viewAny', ServiceCategory::class))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('create', ServiceCategory::class))->toBeFalse();

    // ServiceOfferPolicy: właściciel i pracownik właściwej firmy wspierającej usługi, admin tylko moderacja/odczyt
    expect(Gate::forUser($ownerA)->allows('create', [ServiceOffer::class, $serviceShopA]))->toBeTrue()
        ->and(Gate::forUser($staffA)->allows('update', $offerA))->toBeTrue()
        ->and(Gate::forUser($staffA)->allows('publish', $offerA))->toBeTrue()
        ->and(Gate::forUser($staffA)->allows('withdraw', $offerA))->toBeTrue()
        ->and(Gate::forUser($staffA)->allows('moderate', $offerA))->toBeFalse()
        ->and(Gate::forUser($ownerB)->allows('update', $offerA))->toBeFalse()
        ->and(Gate::forUser($ownerB)->allows('publish', $offerA))->toBeFalse()
        ->and(Gate::forUser($productOwner)->allows('create', [ServiceOffer::class, $productShop]))->toBeFalse()
        ->and(Gate::forUser($regularUser)->allows('view', $offerA))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('moderate', $offerA))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('delete', $offerA))->toBeFalse();

    // Zablokowane żądania HTTP do zasobów admina dla nie-admina
    $this->actingAs($ownerA)->get('/admin/kategorie-uslug')->assertForbidden();
    $this->actingAs($ownerA)->get('/admin/oferty-uslug')->assertForbidden();
    $this->actingAs($admin, 'admin')->get('/admin/kategorie-uslug')->assertOk();
    $this->actingAs($admin, 'admin')->get('/admin/oferty-uslug')->assertOk();

    // Zawieszony właściciel traci dostęp do zapisu ofert usług
    $ownerA->forceFill(['suspended_at' => now()->subMinute()])->save();
    expect(Gate::forUser($ownerA->refresh())->allows('update', $offerA))->toBeFalse();
    expect(fn () => app(SaveServiceOffer::class)->handle(
        $ownerA,
        $serviceShopA,
        sampleServiceOfferData($locA, $category),
        $offerA,
    ))->toThrow(AuthorizationException::class);
});
