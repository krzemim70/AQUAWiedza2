<?php

use App\Domain\IdentityAccess\Actions\ApproveShopApplication;
use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\Consent;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\PublishShopTermsVersion;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveShopCompanyProfile;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\PublishShopTermsData;
use App\Domain\Shops\Data\SellerProfileData;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Shop;
use App\Filament\Resources\ShopApplications\Pages\ListShopApplications;
use App\Filament\Shop\Pages\CompanyProfile;
use App\Filament\Shop\Widgets\MissingCompanyCompliance;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

afterEach(fn () => Carbon::setTestNow());

it('rejects invalid NIP when opening a shop or registering a shop account', function (string $badNip) {
    $owner = User::factory()->shop()->create();

    expect(fn () => app(OpenShop::class)->handle($owner, 'Sklep Test', $badNip))
        ->toThrow(ValidationException::class);

    expect(fn () => app(RegisterAccount::class)->handle(new RegisterAccountData(
        type: AccountType::Shop,
        name: 'Jan Kowalski',
        email: 'sklep-bad-nip@example.com',
        password: 'bezpieczne-haslo-123',
        companyName: 'Sklep Test',
        nip: $badNip,
        address: 'ul. Testowa 1, 00-001 Warszawa',
        phone: '600 100 200',
        prohibitedSpeciesDeclared: true,
    )))->toThrow(ValidationException::class);

    expect(Shop::count())->toBe(0);
})->with([
    'invalid checksum' => ['1234567890'],
    'too short' => ['123456'],
    'empty' => [''],
]);

it('requires prohibited species declaration and shop terms on registration and copies legal data upon approval', function () {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $admin = User::factory()->admin()->create();
    app(PublishShopTermsVersion::class)->handle($admin, new PublishShopTermsData(
        version: '1.0',
        title: 'Regulamin dla Sklepów',
        summary: 'Pierwsza wersja regulaminu.',
        body: str_repeat('Treść regulaminu dla sklepów. ', 3),
        effectiveFrom: now(),
    ));

    $this->get(route('register.create', 'sklep'))
        ->assertOk()
        ->assertSee('Oświadczam, że prowadzę działalność gospodarczą pod podanym numerem NIP')
        ->assertSee(route('shops.terms.show'));

    $formToken = Crypt::encryptString((string) now()->subSeconds(10)->timestamp);
    $payload = [
        'form_token' => $formToken,
        'name' => 'Anna Nowak',
        'email' => 'anna@akwasklep.pl',
        'password' => 'bezpieczne-haslo-123',
        'password_confirmation' => 'bezpieczne-haslo-123',
        'company_name' => 'AkwaSklep Sp. z o.o.',
        'nip' => '526-025-02-74',
        'address' => 'ul. Koralowa 15, 61-100 Poznań',
        'phone' => '+48 601 202 303',
        'terms' => '1',
        'privacy' => '1',
        'adult' => '1',
    ];

    $this->from(route('register.create', 'sklep'))
        ->post(route('register.create', 'sklep'), $payload)
        ->assertSessionHasErrors(['prohibited_species', 'shop_terms']);

    expect(ShopApplication::count())->toBe(0);

    $this->post(route('register.create', 'sklep'), [
        ...$payload,
        'prohibited_species' => '1',
        'shop_terms' => '1',
    ])->assertRedirect(route('register.done'));

    $application = ShopApplication::firstOrFail();
    expect($application->nip)->toBe('5260250274')
        ->and($application->prohibited_species_declared_at)->not->toBeNull()
        ->and($application->shop_terms_version)->toBe('1.0');

    expect(Consent::where('user_id', $application->user_id)->where('document', 'shop_terms')->where('document_version', '1.0')->where('granted', true)->exists())
        ->toBeTrue();

    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');
    Livewire::test(ListShopApplications::class)
        ->tap(fn ($c) => showAllTableColumns($c))
        ->assertCanSeeTableRecords([$application])
        ->assertSee('Oświadczenie NIP/IGO');

    app(ApproveShopApplication::class)->handle($admin, $application, 'Zweryfikowano w CEIDG/KRS');

    $shop = Shop::firstOrFail();
    expect($shop->name)->toBe('AkwaSklep Sp. z o.o.')
        ->and($shop->nip)->toBe('5260250274')
        ->and($shop->address)->toBe('ul. Koralowa 15, 61-100 Poznań')
        ->and($shop->contact_phone)->toBe('+48 601 202 303')
        ->and($shop->contact_email)->toBe('anna@akwasklep.pl')
        ->and($shop->prohibited_species_declared_at?->toIso8601String())->toBe($application->prohibited_species_declared_at?->toIso8601String())
        ->and($shop->shop_terms_version)->toBe('1.0')
        ->and($shop->shop_terms_accepted_at)->not->toBeNull();
});

it('restricts company profile editing to the owner and hides the compliance warning once completed', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $admin = User::factory()->admin()->create();
    app(PublishShopTermsVersion::class)->handle($admin, new PublishShopTermsData(
        version: '1.0',
        title: 'Regulamin dla Sklepów',
        summary: 'Pierwsza wersja regulaminu.',
        body: str_repeat('Treść regulaminu dla sklepów. ', 3),
        effectiveFrom: now(),
    ));

    [$shop, $owner] = openShop('5260250274', 'Rafa Zoo');
    $staff = staffOf($shop, $owner);

    expect(fn () => app(SaveShopCompanyProfile::class)->handle($staff, $shop, new ShopCompanyProfileData(
        address: 'ul. Nowa 1, 60-001 Poznań',
        contactEmail: 'biuro@rafazoo.pl',
        contactPhone: '600 111 222',
        declareProhibitedSpecies: true,
        acceptShopTerms: true,
    )))->toThrow(AuthorizationException::class);

    inShopPanel($shop, $staff);
    expect(CompanyProfile::canAccess())->toBeFalse();
    $this->get(CompanyProfile::getUrl())->assertForbidden();
    Livewire::test(MissingCompanyCompliance::class)
        ->assertSee('Uzupełnij dane firmy i oświadczenia')
        ->assertSee('Poproś właściciela sklepu o uzupełnienie danych firmy i oświadczeń.');

    inShopPanel($shop, $owner);
    expect(CompanyProfile::canAccess())->toBeTrue();
    Livewire::test(MissingCompanyCompliance::class)
        ->assertSee('Uzupełnij dane firmy i oświadczenia')
        ->assertSee(CompanyProfile::getUrl());

    Livewire::test(CompanyProfile::class)
        ->fillForm([
            'address' => 'ul. Wodna 7, 60-100 Poznań',
            'contact_email' => 'kontakt@rafazoo.pl',
            'contact_phone' => '+48 600 222 333',
            'declare_prohibited_species' => true,
            'accept_shop_terms' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $firstDeclaredAt = $shop->refresh()->prohibited_species_declared_at;
    expect($shop->address)->toBe('ul. Wodna 7, 60-100 Poznań')
        ->and($shop->contact_email)->toBe('kontakt@rafazoo.pl')
        ->and($shop->contact_phone)->toBe('+48 600 222 333')
        ->and($firstDeclaredAt)->not->toBeNull()
        ->and($shop->shop_terms_version)->toBe('1.0')
        ->and($shop->shop_terms_accepted_at)->not->toBeNull();

    $this->assertDatabaseHas('activity_log', [
        'subject_type' => Shop::class,
        'subject_id' => $shop->id,
        'causer_id' => $owner->id,
        'description' => 'shop company profile updated',
    ]);

    Livewire::test(MissingCompanyCompliance::class)
        ->assertDontSee('Uzupełnij dane firmy i oświadczenia');

    // ponowny zapis nie nadpisuje wcześniejszej daty oświadczenia
    Carbon::setTestNow(now()->addHour());
    app(SaveShopCompanyProfile::class)->handle($owner, $shop, new ShopCompanyProfileData(
        address: 'ul. Wodna 8, 60-100 Poznań',
        contactEmail: 'kontakt@rafazoo.pl',
        contactPhone: '+48 600 222 333',
        declareProhibitedSpecies: true,
        acceptShopTerms: true,
    ));

    expect($shop->refresh()->prohibited_species_declared_at?->toIso8601String())
        ->toBe($firstDeclaredAt?->toIso8601String());
});

it('displays full seller omnibus information on the fauna product page and exposes seller profiles via contract', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 20]);

    $owner = User::factory()->shop()->create(['email' => 'wlasciciel@oceanika.pl']);
    $shop = app(OpenShop::class)->handle(
        $owner,
        'Oceanika Aquascaping Sp. z o.o.',
        '7740001454',
        address: 'ul. Morska 10, 80-001 Gdańsk',
        contactPhone: '+48 501 602 703',
        contactEmail: 'sklep@oceanika.pl',
        prohibitedSpeciesDeclaredAt: now(),
        shopTermsVersion: '1.0',
    );
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData('Salon Gdańsk', 'ul. Morska 10', 'Gdańsk', latitude: 54.3520, longitude: 18.6466, postalCode: '80-001'));
    [$faunaId] = faunaIds(1);
    publishedOffer($owner, $shop, $location, $faunaId, 4);

    $this->get(route('catalog.show', [Area::Fauna->value, $faunaId]))
        ->assertOk()
        ->assertSee('Dane sprzedawcy i zasady zakupu')
        ->assertSee('Oceanika Aquascaping Sp. z o.o.')
        ->assertSee('7740001454')
        ->assertSee('ul. Morska 10, 80-001 Gdańsk')
        ->assertSee('+48 501 602 703')
        ->assertSee('sklep@oceanika.pl')
        ->assertSee('Sprzedawca jest przedsiębiorcą')
        ->assertSee('Aikwarium prowadzi konto i przekazuje rezerwację do sklepu.')
        ->assertSee('Stroną umowy sprzedaży jest wybrany sklep');

    $sellers = app(PublicShops::class)->sellersByIds([$shop->id, $shop->id]);
    expect($sellers)->toHaveKey($shop->id)
        ->and($sellers[$shop->id])->toBeInstanceOf(SellerProfileData::class)
        ->and($sellers[$shop->id]->nip)->toBe('7740001454')
        ->and($sellers[$shop->id]->address)->toBe('ul. Morska 10, 80-001 Gdańsk')
        ->and($sellers[$shop->id]->isBusiness)->toBeTrue()
        ->and($sellers[$shop->id]->prohibitedSpeciesDeclared)->toBeTrue();

    // starszy sklep bez adresu siedziby: PublicOffers używa adresu placówki jako fallback
    [$legacyShop, $legacyOwner, $legacyLocation] = openShop('5252248481', 'Stary Sklep');
    publishedOffer($legacyOwner, $legacyShop, $legacyLocation, $faunaId, 2);

    $offers = app(PublicOffers::class)->forRecords(Area::Fauna, [$faunaId])[$faunaId];
    $legacyOffer = collect($offers)->firstWhere('shopId', $legacyShop->id);
    expect($legacyOffer?->shopAddress)->toBe('Rynek 1, Poznań');
});
