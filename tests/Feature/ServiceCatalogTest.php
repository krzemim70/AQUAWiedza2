<?php

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Privacy\Data\ConsentChoice;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopState;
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
use App\Domain\Shops\Services\Models\ServiceOfferPhoto;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;

/** @return array{0: Shop, 1: User, 2: Location} */
function createServiceProvider(
    string $nip = '5260250274',
    string $name = 'Aqua Serwis Poznań',
    string $city = 'Poznań',
    string $address = 'Morska 10',
    ?float $latitude = 52.4064,
    ?float $longitude = 16.9252,
    bool $hideStreetAddress = false,
): array {
    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle($owner, $name, $nip, profileType: ShopProfile::ServiceProvider);
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Baza '.$city,
        address: $address,
        city: $city,
        latitude: $latitude,
        longitude: $longitude,
        hideStreetAddress: $hideStreetAddress,
    ));
    $shop->refresh();

    return [$shop, $owner, $location];
}

/** @param list<ServiceOfferPhotoData>|null $photos */
function publishCatalogService(
    User $owner,
    Shop $shop,
    Location $location,
    ServiceCategory $category,
    string $title,
    int $priceFromGrosze = 25000,
    ?int $priceToGrosze = null,
    ServicePriceUnit $priceUnit = ServicePriceUnit::Service,
    ServiceMode $serviceMode = ServiceMode::Onsite,
    ?int $serviceRadiusKm = 30,
    ?int $travelFeeGrosze = 0,
    ?string $leadTimeLabel = '2-3 dni robocze',
    string $description = 'Kompleksowy serwis zbiornika: czyszczenie szyb, podłoża i filtra oraz kontrola parametrów.',
    ?array $photos = null,
): ServiceOffer {
    $draft = app(SaveServiceOffer::class)->handle($owner, $shop, new ServiceOfferData(
        locationId: $location->id,
        categoryId: $category->id,
        title: $title,
        description: $description,
        priceFromGrosze: $priceFromGrosze,
        priceToGrosze: $priceToGrosze,
        priceUnit: $priceUnit,
        serviceMode: $serviceMode,
        serviceRadiusKm: $serviceMode->includesOnsite() ? $serviceRadiusKm : null,
        travelFeeGrosze: $serviceMode->includesOnsite() ? $travelFeeGrosze : null,
        leadTimeLabel: $leadTimeLabel,
        photos: $photos,
    ));

    return app(PublishServiceOffer::class)->handle($owner, $draft);
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('wyświetla katalog usług /sklep/uslugi i /sklep/uslugi/{kategoria}, drzewo w /sklep oraz kafel na stronie głównej', function (): void {
    shopSetting(SettingKey::ShopPhotosRequireApproval, false);

    [$shop, $owner, $location] = createServiceProvider(name: 'Serwis Warta', city: 'Poznań');
    $serwis = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();
    $zakladanie = ServiceCategory::query()->where('slug', 'zakladanie-akwarium')->firstOrFail();

    $admin = User::factory()->admin()->create();
    $subCategory = app(SaveServiceCategory::class)->handle($admin, new ServiceCategoryData(
        name: 'Serwis zbiorników morskich',
        slug: 'serwis-morski',
        parentId: $serwis->id,
        intro: 'Regularna obsługa akwariów rafowych.',
        description: 'Szczegółowy opis obsługi zbiorników morskich.',
        sortOrder: 10,
        active: true,
    ));

    $onsiteOffer = publishCatalogService(
        $owner,
        $shop,
        $location,
        $subCategory,
        title: 'Czyszczenie akwarium rafowego 300 l',
        priceFromGrosze: 35000,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Onsite,
        serviceRadiusKm: 40,
        photos: [new ServiceOfferPhotoData('photos/services/rafa.jpg', 'Akwarium rafowe po serwisie')],
    );

    $stationaryOffer = publishCatalogService(
        $owner,
        $shop,
        $location,
        $zakladanie,
        title: 'Konsultacja i projekt aranżacji',
        priceFromGrosze: 15000,
        priceUnit: ServicePriceUnit::Hour,
        serviceMode: ServiceMode::Stationary,
        serviceRadiusKm: null,
    );

    // Kafel „Usługi” na stronie głównej z liczbą aktywnych usług.
    $this->get('/')
        ->assertOk()
        ->assertSee('href="'.route('services.index').'"', false)
        ->assertSee('Usługi')
        ->assertSee("2\u{00A0}usługi");

    // Dział „Usługi” w drzewie kategorii i pasku działów na /sklep.
    $this->get('/sklep')
        ->assertOk()
        ->assertSee('data-category-department="uslugi"', false)
        ->assertSee('href="'.route('services.index').'"', false)
        ->assertSee('Serwis i czyszczenie');

    // Lista /sklep/uslugi: wspólny kafelek usługi bez przycisku koszyka i bez dostawy produktów.
    $this->get('/sklep/uslugi')
        ->assertOk()
        ->assertSee('<h1>Usługi akwarystyczne</h1>', false)
        ->assertSee('Czyszczenie akwarium rafowego 300 l')
        ->assertSee('Konsultacja i projekt aranżacji')
        ->assertSee('/storage/photos/services/rafa.jpg', false)
        ->assertSee('Dojazd do 40 km')
        ->assertSee('W siedzibie firmy')
        ->assertSee("od 350,00\u{00A0}zł")
        ->assertSee('/ usługę')
        ->assertSee("od 150,00\u{00A0}zł")
        ->assertSee('/ godz.')
        ->assertSee('Zamów usługę')
        ->assertSee(route('services.request.create', $onsiteOffer->id), false)
        ->assertSee(route('services.show', [$onsiteOffer->id, $onsiteOffer->slug]), false)
        ->assertSee(route('services.request.create', $stationaryOffer->id), false)
        ->assertDontSee('Dodaj do koszyka')
        ->assertDontSee('data-cart-add-form', false)
        ->assertDontSee('Tylko odbiór i dowóz')
        ->assertDontSee('Wysyłka');

    // Kategoria nadrzędna obejmuje usługi z własnych podkategorii.
    $this->get('/sklep/uslugi/serwis-i-czyszczenie')
        ->assertOk()
        ->assertSee('Czyszczenie akwarium rafowego 300 l')
        ->assertDontSee('Konsultacja i projekt aranżacji');

    // Podkategoria pokazuje własny wstęp, opis pod paginacją i tylko swoje usługi.
    $this->get('/sklep/uslugi/serwis-morski')
        ->assertOk()
        ->assertSee('<h1>Serwis zbiorników morskich</h1>', false)
        ->assertSee('Regularna obsługa akwariów rafowych.')
        ->assertSee('Szczegółowy opis obsługi zbiorników morskich.')
        ->assertSee('Czyszczenie akwarium rafowego 300 l')
        ->assertDontSee('Konsultacja i projekt aranżacji');

    // Nieistniejąca lub nieaktywna kategoria zwraca 404.
    $this->get('/sklep/uslugi/nieistniejaca-kategoria')->assertNotFound();
    $subCategory->update(['active' => false]);
    $this->get('/sklep/uslugi/serwis-morski')->assertNotFound();
});

it('filtruje usługi po okolicy (stacjonarne, GeoDistance i promień), trybie, cenie, sortowaniu, paginacji oraz koncie i ciasteczku', function (): void {
    [$shopPoznan, $owner1, $locPoznan] = createServiceProvider(
        nip: '5260250274',
        name: 'Serwis Poznań',
        city: 'Poznań',
        latitude: 52.4064,
        longitude: 16.9252,
    );
    [$shopKrakow, $owner2, $locKrakow] = createServiceProvider(
        nip: '5261040828',
        name: 'Serwis Kraków',
        city: 'Kraków',
        latitude: 50.0647,
        longitude: 19.9450,
    );

    // Miejscowość Swarzędz oddalona o ok. 10,3 km od bazy w Poznaniu.
    DeliveryLocality::query()->create([
        'name' => 'Swarzędz',
        'commune' => 'Swarzędz',
        'voivodeship' => 'wielkopolskie',
        'latitude' => 52.4106,
        'longitude' => 17.0772,
    ]);

    $cat = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();

    publishCatalogService(
        $owner1,
        $shopPoznan,
        $locPoznan,
        $cat,
        title: 'Stacjonarny serwis Poznań',
        priceFromGrosze: 10000,
        serviceMode: ServiceMode::Stationary,
        serviceRadiusKm: null,
    );
    publishCatalogService(
        $owner1,
        $shopPoznan,
        $locPoznan,
        $cat,
        title: 'Dojazd 30 km z Poznania',
        priceFromGrosze: 25000,
        serviceMode: ServiceMode::Onsite,
        serviceRadiusKm: 30,
    );
    publishCatalogService(
        $owner1,
        $shopPoznan,
        $locPoznan,
        $cat,
        title: 'Dojazd tylko 5 km z Poznania',
        priceFromGrosze: 18000,
        serviceMode: ServiceMode::Onsite,
        serviceRadiusKm: 5,
    );
    publishCatalogService(
        $owner2,
        $shopKrakow,
        $locKrakow,
        $cat,
        title: 'Usługa w Krakowie',
        priceFromGrosze: 45000,
        serviceMode: ServiceMode::Both,
        serviceRadiusKm: 20,
    );

    // Filtr miasta Swarzędz (domyślny obszar dojazdu): pasuje tylko usługa z dojazdem >= 10,3 km.
    $this->get('/sklep/uslugi?miasto=Swarzędz')
        ->assertOk()
        ->assertSee('Dojazd 30 km z Poznania')
        ->assertDontSee('Stacjonarny serwis Poznań')
        ->assertDontSee('Dojazd tylko 5 km z Poznania')
        ->assertDontSee('Usługa w Krakowie');

    // Filtr Swarzędz z jawnym promieniem 15 km: obejmuje stacjonarną w Poznaniu (10,3 km) i dojazd 30 km, wyklucza dojazd 5 km.
    $this->get('/sklep/uslugi?miasto=Swarzędz&promien=15')
        ->assertOk()
        ->assertSee('Dojazd 30 km z Poznania')
        ->assertSee('Stacjonarny serwis Poznań')
        ->assertDontSee('Dojazd tylko 5 km z Poznania')
        ->assertDontSee('Usługa w Krakowie');

    // Filtr Swarzędz z promieniem 5 km: nic nie mieści się w 5 km.
    $this->get('/sklep/uslugi?miasto=Swarzędz&promien=5')
        ->assertOk()
        ->assertSee('Brak usług dla wybranych filtrów.')
        ->assertDontSee('Dojazd 30 km z Poznania');

    // Filtr miasta Poznań: pasują wszystkie 3 z Poznania, bez Krakowa.
    $this->get('/sklep/uslugi?miasto=Poznań')
        ->assertOk()
        ->assertSee('Stacjonarny serwis Poznań')
        ->assertSee('Dojazd 30 km z Poznania')
        ->assertSee('Dojazd tylko 5 km z Poznania')
        ->assertDontSee('Usługa w Krakowie');

    // Domyślne miasto z konta zalogowanego użytkownika (gdy brak ?miasto w URL).
    $krakowUser = User::factory()->create(['city' => 'Kraków']);
    $this->actingAs($krakowUser)
        ->get('/sklep/uslugi')
        ->assertOk()
        ->assertSee('Usługa w Krakowie')
        ->assertDontSee('Dojazd 30 km z Poznania');

    // Wyłączenie domyślnego miasta przez ?miasto=wszystkie pokazuje całą Polskę.
    $this->actingAs($krakowUser)
        ->get('/sklep/uslugi?miasto=wszystkie')
        ->assertOk()
        ->assertSee('Usługa w Krakowie')
        ->assertSee('Dojazd 30 km z Poznania');

    auth()->logout();

    // Filtr trybu, ceny i sortowanie malejąco.
    $sorted = $this->get('/sklep/uslugi?tryb=onsite&cena_od=200&sortuj=cena_malejaco')
        ->assertOk()
        ->assertSee('Usługa w Krakowie')
        ->assertSee('Dojazd 30 km z Poznania')
        ->assertDontSee('Stacjonarny serwis Poznań')
        ->assertDontSee('Dojazd tylko 5 km z Poznania');
    $html = (string) $sorted->getContent();
    expect(strpos($html, 'Usługa w Krakowie'))->toBeLessThan(strpos($html, 'Dojazd 30 km z Poznania'));

    // Paginacja korzysta z SettingKey::ListingConfig (shop_per_page).
    shopSetting(SettingKey::ListingConfig, ['per_page' => 24, 'shop_per_page' => 2, 'similar_limit' => 4, 'recent_views_limit' => 10]);
    $this->get('/sklep/uslugi')
        ->assertOk()
        ->assertSee('Wyświetlono 1 do 2 z 4');
    $this->get('/sklep/uslugi?page=2')
        ->assertOk()
        ->assertSee('Wyświetlono 3 do 4 z 4');
});

it('stosuje miasto z ciasteczka aikwarium_city w /sklep/uslugi wyłącznie po zgodzie na personalizację', function (): void {
    [$shopPoznan, $owner1, $locPoznan] = createServiceProvider(
        nip: '5260250274',
        name: 'Serwis Poznań',
        city: 'Poznań',
    );
    [$shopKrakow, $owner2, $locKrakow] = createServiceProvider(
        nip: '5261040828',
        name: 'Serwis Kraków',
        city: 'Kraków',
    );
    $cat = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();

    publishCatalogService($owner1, $shopPoznan, $locPoznan, $cat, title: 'Serwis w Poznaniu');
    publishCatalogService($owner2, $shopKrakow, $locKrakow, $cat, title: 'Serwis w Krakowie');

    // Bez zgody na personalizację ciasteczko aikwarium_city jest ignorowane.
    $this->withCookie(ConsentState::CITY_COOKIE, 'Kraków')
        ->get('/sklep/uslugi')
        ->assertOk()
        ->assertSee('Serwis w Poznaniu')
        ->assertSee('Serwis w Krakowie');

    // Po zgodzie na personalizację ciasteczko aikwarium_city zawęża wyniki do Krakowa.
    $consentCookie = (new ConsentChoice(app(ConsentState::class)->currentVersion(), true, false))->toCookieValue();
    $this->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::CITY_COOKIE, 'Kraków')
        ->get('/sklep/uslugi')
        ->assertOk()
        ->assertSee('Serwis w Krakowie')
        ->assertDontSee('Serwis w Poznaniu');
});

it('obsługuje stronę usługi /usluga/{id}-{slug}: 200, 301 na właściwy slug, 410 dla wycofanych, 404, formularz bez JS i podobne usługi', function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 12:00:00');

    [$shop, $owner, $location] = createServiceProvider(
        name: 'Akwaria Pro',
        address: 'Tajna Ulica 99',
        city: 'Poznań',
        hideStreetAddress: true,
    );
    $catSerwis = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();
    $catOpieka = ServiceCategory::query()->where('slug', 'opieka-wakacyjna')->firstOrFail();

    $main = publishCatalogService(
        $owner,
        $shop,
        $location,
        $catSerwis,
        title: 'Pełny serwis akwarium roślinnego',
        priceFromGrosze: 29000,
        priceToGrosze: 49000,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Both,
        serviceRadiusKm: 35,
        travelFeeGrosze: 4000,
        leadTimeLabel: 'do 3 dni',
        description: "Pierwsza linia opisu.\nDruga linia ze szczegółami prac.",
    );

    // Jedno zdjęcie zatwierdzone, jedno oczekujące (nie może pojawić się publicznie).
    ServiceOfferPhoto::query()->create([
        'service_offer_id' => $main->id,
        'path' => 'photos/services/approved-1.jpg',
        'alt_text' => 'Zatwierdzone zdjęcie główne',
        'sort_order' => 0,
        'verification_state' => ServicePhotoVerificationState::Approved,
        'verified_at' => now(),
    ]);
    ServiceOfferPhoto::query()->create([
        'service_offer_id' => $main->id,
        'path' => 'photos/services/pending-secret.jpg',
        'alt_text' => 'Niezweryfikowane zdjęcie',
        'sort_order' => 1,
        'verification_state' => ServicePhotoVerificationState::Pending,
    ]);

    $similar = publishCatalogService(
        $owner,
        $shop,
        $location,
        $catSerwis,
        title: 'Czyszczenie filtra kubełkowego',
        priceFromGrosze: 12000,
        serviceMode: ServiceMode::Stationary,
    );

    publishCatalogService(
        $owner,
        $shop,
        $location,
        $catOpieka,
        title: 'Opieka nad zbiornikiem w urlopie',
        priceFromGrosze: 9000,
        serviceMode: ServiceMode::Onsite,
        serviceRadiusKm: 20,
    );

    // 200 OK na właściwym slugu: opis, zatwierdzone zdjęcie, obszar, cena od, firma z linkiem, ukryty adres ulicy, formularz, podobne.
    $canonicalUrl = route('services.show', [$main->id, $main->slug]);
    $this->get($canonicalUrl)
        ->assertOk()
        ->assertSee('<h1 class="wrap-break-word">Pełny serwis akwarium roślinnego</h1>', false)
        ->assertSee('Pierwsza linia opisu.')
        ->assertSee('/storage/photos/services/approved-1.jpg', false)
        ->assertDontSee('pending-secret.jpg')
        ->assertSee('Dojazd do 35 km od Poznań')
        ->assertSee("od 290,00\u{00A0}zł")
        ->assertSee("490,00\u{00A0}zł")
        ->assertSee("40,00\u{00A0}zł")
        ->assertSee('do 3 dni')
        ->assertSee('Akwaria Pro')
        ->assertSee(route('shops.reviews.index', $shop->id), false)
        ->assertDontSee('Tajna Ulica 99')
        ->assertSee('action="'.route('services.request.store', $main->id).'"', false)
        ->assertSee('Podobne usługi w kategorii '.$catSerwis->name)
        ->assertSee('Czyszczenie filtra kubełkowego')
        ->assertDontSee('Opieka nad zbiornikiem w urlopie');

    // Wysłanie osadzonego formularza bez JS działa poprawnie przez trasę z USL2.
    $this->post(route('services.request.store', $main->id), [
        'form_token' => Crypt::encryptString((string) now()->subSeconds(10)->timestamp),
        'contact_name' => 'Marek Kaczmarek',
        'contact_email' => 'marek@example.test',
        'city' => 'Poznań',
        'data_consent' => '1',
    ])->assertRedirect(route('services.request.sent'));
    expect(ServiceRequest::query()->where('service_offer_id', $main->id)->count())->toBe(1);

    // 301 przy błędnym slugu -> kanoniczny adres.
    $this->get('/usluga/'.$main->id.'-zly-slug')
        ->assertStatus(301)
        ->assertRedirect($canonicalUrl);

    // 410 dla wycofanej oferty usługi.
    app(WithdrawServiceOffer::class)->handle($owner, $main);
    $this->get($canonicalUrl)->assertStatus(410);
    $this->get('/usluga/'.$main->id.'-zly-slug')->assertStatus(410);

    // 410 dla opublikowanej wcześniej oferty, której firma przestała być aktywna.
    $shop->update(['state' => ShopState::Suspended]);
    $this->get(route('services.show', [$similar->id, $similar->slug]))->assertStatus(410);

    // 404 dla nieistniejącego ID oraz nieopublikowanego szkicu.
    $this->get('/usluga/999999-nie-istnieje')->assertNotFound();

    [$shop2, $owner2, $loc2] = createServiceProvider(nip: '7740001454', name: 'Nowy Serwis');
    $draft = app(SaveServiceOffer::class)->handle($owner2, $shop2, new ServiceOfferData(
        locationId: $loc2->id,
        categoryId: $catSerwis->id,
        title: 'Szkic usługi prywatny',
        description: 'Treść szkicu usługi, który nigdy nie był opublikowany.',
        priceFromGrosze: 10000,
        priceToGrosze: null,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Stationary,
    ));
    $this->get(route('services.show', [$draft->id, $draft->slug]))->assertNotFound();
});

it('emituje metadane SEO (title, description, canonical) i noindex na filtrach bez JSON-LD', function (): void {
    config()->set('seo.indexable', true);

    [$shop, $owner, $location] = createServiceProvider();
    $admin = User::factory()->admin()->create();
    $cat = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();

    app(SaveServiceCategory::class)->handle($admin, new ServiceCategoryData(
        name: $cat->name,
        slug: $cat->slug,
        parentId: null,
        intro: 'Regularny serwis i czyszczenie akwariów.',
        description: null,
        seoTitle: 'Serwis akwarium w Twoim mieście | Aikwarium',
        seoDescription: 'Znajdź sprawdzoną firmę do czyszczenia i serwisu akwarium.',
        sortOrder: $cat->sort_order,
        active: true,
    ), $cat);

    $offer = publishCatalogService(
        $owner,
        $shop,
        $location,
        $cat,
        title: 'Serwis miesięczny zbiornika',
        priceFromGrosze: 20000,
    );

    // /sklep/uslugi: title, description, canonical, bez JSON-LD.
    $indexUrl = route('services.index');
    $this->get('/sklep/uslugi')
        ->assertOk()
        ->assertSee('<title>Usługi akwarystyczne | Sklep | Aikwarium</title>', false)
        ->assertSee('<meta name="description" content="', false)
        ->assertSee('<link rel="canonical" href="'.$indexUrl.'">', false)
        ->assertDontSee('noindex', false)
        ->assertDontSee('application/ld+json', false);

    // /sklep/uslugi/{kategoria}: własne pola SEO i canonical.
    $catUrl = route('services.category', $cat->slug);
    $this->get('/sklep/uslugi/serwis-i-czyszczenie')
        ->assertOk()
        ->assertSee('<title>Serwis akwarium w Twoim mieście | Aikwarium</title>', false)
        ->assertSee('<meta name="description" content="Znajdź sprawdzoną firmę do czyszczenia i serwisu akwarium.">', false)
        ->assertSee('<link rel="canonical" href="'.$catUrl.'">', false)
        ->assertDontSee('noindex', false);

    // Paginacja bez filtrów ma self-canonical z ?page=2.
    $this->get('/sklep/uslugi/serwis-i-czyszczenie?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="'.$catUrl.'?page=2">', false)
        ->assertDontSee('noindex', false);

    // Filtry i sortowanie: noindex,follow i brak linku canonical.
    $this->get('/sklep/uslugi?miasto=Poznań')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertDontSee('<link rel="canonical"', false);

    $this->get('/sklep/uslugi?sortuj=cena_rosnaco')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex,follow">', false)
        ->assertDontSee('<link rel="canonical"', false);

    // Strona usługi /usluga/{id}-{slug}: title, description, canonical, z JSON-LD Service.
    $showUrl = route('services.show', [$offer->id, $offer->slug]);
    $this->get($showUrl)
        ->assertOk()
        ->assertSee('<title>Serwis miesięczny zbiornika | Usługi | Aikwarium</title>', false)
        ->assertSee('<meta name="description" content="', false)
        ->assertSee('<link rel="canonical" href="'.$showUrl.'">', false)
        ->assertDontSee('noindex', false)
        ->assertSee('"@type":"Service"', false);
});
