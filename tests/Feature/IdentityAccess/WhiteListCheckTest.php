<?php

use App\Domain\IdentityAccess\Actions\CheckShopApplicationInWhiteList;
use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Jobs\CheckShopApplicationInWhiteListJob;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\Settings\SettingKey;
use App\Filament\Resources\ShopApplications\Pages\ListShopApplications;
use App\Filament\Resources\ShopApplications\Pages\ViewShopApplication;
use App\Filament\Resources\ShopApplications\ShopApplicationResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

afterEach(function (): void {
    Carbon::setTestNow();
    Auth::shouldUse('web');
});

function whiteListShopApplication(string $companyName = 'Aqua-Świat Sp. z o.o.', string $nip = '5260250274'): ShopApplication
{
    $applicant = User::factory()->shop()->create();

    return ShopApplication::create([
        'user_id' => $applicant->id,
        'company_name' => $companyName,
        'nip' => $nip,
        'address' => 'ul. Akwariowa 10, Warszawa',
        'phone' => '500600700',
    ]);
}

it('marks application as match when company exists with active VAT and matching normalized name', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-09 10:30:00', 'UTC'));
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl', 'services.mf_white_list.timeout' => 10]);

    $application = whiteListShopApplication('Aqua-Świat Sp. z o.o.', '5260250274');

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/5260250274*' => Http::response([
            'result' => [
                'subject' => [
                    'name' => 'AQUA ŚWIAT SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ',
                    'nip' => '5260250274',
                    'statusVat' => 'Czynny',
                    'regon' => '123456789',
                    'krs' => '0000123456',
                    'residenceAddress' => 'ul. Siedziby 1, 00-001 Warszawa',
                    'workingAddress' => 'ul. Działalności 2, 00-002 Warszawa',
                    'accountNumbers' => ['12345678901234567890123456', '98765432109876543210987654'],
                    'registrationLegalDate' => '2020-01-15',
                    'removalDate' => null,
                ],
                'requestId' => 'req-match-1',
                'requestDateTime' => '09-12-2026 11:30:00',
            ],
        ], 200),
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://wl-api.mf.gov.pl/api/search/nip/5260250274?date=2026-12-09'
        && $request->hasHeader('Accept', 'application/json'));

    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_MATCH)
        ->and($application->registry_checked_at)->not->toBeNull()
        ->and($application->registry_data)->toEqual([
            'name' => 'AQUA ŚWIAT SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ',
            'statusVat' => 'Czynny',
            'regon' => '123456789',
            'krs' => '0000123456',
            'address' => 'ul. Działalności 2, 00-002 Warszawa',
            'accountNumbers' => ['12345678901234567890123456', '98765432109876543210987654'],
            'requestId' => 'req-match-1',
        ]);

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity?->getProperty('status'))->toBe(ShopApplication::REGISTRY_MATCH)
        ->and($activity?->getProperty('request_id'))->toBe('req-match-1');
});

it('supports exempt VAT, falls back to residenceAddress, and normalizes legal forms', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);

    $application = whiteListShopApplication('Rybka', '5260250274');

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/5260250274*' => Http::response([
            'result' => [
                'subject' => [
                    'name' => 'RYBKA JAN KOWALSKI',
                    'nip' => '5260250274',
                    'statusVat' => 'Zwolniony',
                    'regon' => '987654321',
                    'krs' => null,
                    'residenceAddress' => 'ul. Domowa 5, 30-001 Kraków',
                    'workingAddress' => null,
                    'accountNumbers' => [],
                ],
                'requestId' => 'req-exempt-1',
            ],
        ], 200),
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);
    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_MATCH)
        ->and($application->registry_data['address'] ?? null)->toBe('ul. Domowa 5, 30-001 Kraków')
        ->and(CheckShopApplicationInWhiteList::namesMatch('Koral S.A.', 'KORAL SPÓŁKA AKCYJNA'))->toBeTrue()
        ->and(CheckShopApplicationInWhiteList::namesMatch('Rafa Sp.j.', 'RAFA SPÓŁKA JAWNA'))->toBeTrue()
        ->and(CheckShopApplicationInWhiteList::namesMatch('Fala Sp.k.', 'FALA SPÓŁKA KOMANDYTOWA'))->toBeTrue()
        ->and(CheckShopApplicationInWhiteList::namesMatch('Kasa S.C.', 'KASA SPÓŁKA CYWILNA'))->toBeTrue()
        ->and(CheckShopApplicationInWhiteList::namesMatch('Sp. z o.o.', 'AQUA SKLEP SP. Z O.O.'))->toBeFalse();
});

it('marks application as mismatch when company name differs', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);

    $application = whiteListShopApplication('Aqua Sklep Sp. z o.o.', '5260250274');

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/5260250274*' => Http::response([
            'result' => [
                'subject' => [
                    'name' => 'ZUPEŁNIE INNA FIRMA SP. Z O.O.',
                    'nip' => '5260250274',
                    'statusVat' => 'Czynny',
                    'regon' => '111222333',
                    'krs' => '0000999888',
                    'workingAddress' => 'ul. Inna 7, Gdańsk',
                    'accountNumbers' => [],
                ],
                'requestId' => 'req-mismatch-1',
            ],
        ], 200),
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);
    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_MISMATCH)
        ->and($application->registry_data['name'] ?? null)->toBe('ZUPEŁNIE INNA FIRMA SP. Z O.O.');

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->first();

    expect($activity?->getProperty('status'))->toBe(ShopApplication::REGISTRY_MISMATCH);
});

it('marks application as not_found when subject is null', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);

    $application = whiteListShopApplication('Brak W Wykazie Sp. z o.o.', '5260250274');

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/5260250274*' => Http::response([
            'result' => [
                'subject' => null,
                'requestId' => 'req-not-found-1',
                'requestDateTime' => '09-12-2026 11:30:00',
            ],
        ], 200),
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);
    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_NOT_FOUND)
        ->and($application->registry_data['name'] ?? null)->toBeNull()
        ->and($application->registry_data['requestId'] ?? null)->toBe('req-not-found-1');

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->first();

    expect($activity?->getProperty('status'))->toBe(ShopApplication::REGISTRY_NOT_FOUND);
});

it('marks application as inactive when VAT status is neither Czynny nor Zwolniony', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);

    $application = whiteListShopApplication('Aqua Sklep Sp. z o.o.', '5260250274');

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/5260250274*' => Http::response([
            'result' => [
                'subject' => [
                    'name' => 'AQUA SKLEP SP. Z O.O.',
                    'nip' => '5260250274',
                    'statusVat' => 'Niezarejestrowany',
                    'regon' => '111222333',
                    'krs' => null,
                    'workingAddress' => 'ul. Rybna 1, Poznań',
                    'accountNumbers' => [],
                ],
                'requestId' => 'req-inactive-1',
            ],
        ], 200),
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);
    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_INACTIVE)
        ->and($application->registry_data['statusVat'] ?? null)->toBe('Niezarejestrowany');

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->first();

    expect($activity?->getProperty('status'))->toBe(ShopApplication::REGISTRY_INACTIVE);
});

it('marks application as error on HTTP 400 API error', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);

    $application = whiteListShopApplication();

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/*' => Http::response([
            'code' => 'WL-115',
            'message' => 'Pole NIP ma nieprawidłową długość.',
        ], 400),
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);
    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_ERROR)
        ->and($application->registry_data)->toEqual([
            'code' => 'WL-115',
            'message' => 'Pole NIP ma nieprawidłową długość.',
        ]);

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->first();

    expect($activity?->getProperty('status'))->toBe(ShopApplication::REGISTRY_ERROR)
        ->and($activity?->getProperty('error_code'))->toBe('WL-115');
});

it('marks application as error on connection exception', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);

    $application = whiteListShopApplication();

    Http::fake([
        'https://wl-api.mf.gov.pl/*' => static function (): never {
            throw new ConnectionException('Connection timed out');
        },
    ]);

    app(CheckShopApplicationInWhiteList::class)->handle($application);
    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_ERROR)
        ->and($application->registry_data['code'] ?? null)->toBe('connection_error')
        ->and($application->registry_data['message'] ?? null)->toBe('Connection timed out');

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->first();

    expect($activity?->getProperty('status'))->toBe(ShopApplication::REGISTRY_ERROR);
});

it('dispatches white list job on shop registration when url is configured', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);
    Queue::fake();

    $user = app(RegisterAccount::class)->handle(new RegisterAccountData(
        type: AccountType::Shop,
        name: 'Jan Kowalski',
        email: 'sklep-bl@example.com',
        password: 'Password123!',
        companyName: 'Aqua Sklep Sp. z o.o.',
        nip: '5260250274',
        address: 'ul. Wodna 1, Warszawa',
        phone: '500600700',
        prohibitedSpeciesDeclared: true,
    ));

    $application = $user?->shopApplication;

    expect($application)->not->toBeNull();

    Queue::assertPushed(
        CheckShopApplicationInWhiteListJob::class,
        fn (CheckShopApplicationInWhiteListJob $job): bool => $job->shopApplicationId === $application?->id
            && $job->afterCommit === true,
    );
});

it('does not dispatch job or call API when white list url is empty', function (): void {
    config(['services.mf_white_list.url' => '']);
    Queue::fake();
    Http::fake();

    $user = app(RegisterAccount::class)->handle(new RegisterAccountData(
        type: AccountType::Shop,
        name: 'Anna Nowak',
        email: 'sklep-pusty-url@example.com',
        password: 'Password123!',
        companyName: 'Aqua Sklep Sp. z o.o.',
        nip: '5260250274',
        address: 'ul. Wodna 2, Warszawa',
        phone: '500600701',
        prohibitedSpeciesDeclared: true,
    ));

    $application = $user?->shopApplication;

    expect($application)->not->toBeNull();
    Queue::assertNotPushed(CheckShopApplicationInWhiteListJob::class);

    if ($application !== null) {
        app(CheckShopApplicationInWhiteList::class)->handle($application);
        $application->refresh();

        expect($application->registry_status)->toBeNull()
            ->and($application->registry_checked_at)->toBeNull();
    }

    Http::assertNothingSent();
});

it('allows admin to recheck white list in Filament and shows warning before approving non-match', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);
    shopSetting(SettingKey::AdminTwoFactorRequired, false);

    $admin = User::factory()->admin()->create();
    $application = whiteListShopApplication('Aqua Sklep Sp. z o.o.', '5260250274');

    Http::fake([
        'https://wl-api.mf.gov.pl/api/search/nip/5260250274*' => Http::response([
            'result' => [
                'subject' => [
                    'name' => 'INNA FIRMA SP. Z O.O.',
                    'nip' => '5260250274',
                    'statusVat' => 'Czynny',
                    'regon' => '123456789',
                    'krs' => '0000123456',
                    'workingAddress' => 'ul. Portowa 3, Gdynia',
                    'accountNumbers' => ['11223344556677889900112233'],
                ],
                'requestId' => 'req-admin-1',
            ],
        ], 200),
    ]);

    Filament::setCurrentPanel('admin');
    Filament::bootCurrentPanel();
    $this->actingAs($admin, 'admin');
    Auth::shouldUse('admin');

    Livewire::test(ViewShopApplication::class, ['record' => $application->getRouteKey()])
        ->assertOk()
        ->assertSee('Dane z Białej listy VAT')
        ->assertSee('Nie sprawdzono')
        ->callAction('checkWhiteList')
        ->assertHasNoActionErrors()
        ->assertSee('Nazwa się różni')
        ->assertSee('INNA FIRMA SP. Z O.O.')
        ->assertSee('123456789')
        ->assertSee('0000123456')
        ->assertSee('req-admin-1')
        ->mountAction('approve')
        ->assertMountedActionModalSee('Brak pełnej zgodności na Białej liście VAT')
        ->assertMountedActionModalSee('Nazwa się różni')
        ->fillForm(['reason' => 'Potwierdzone ręcznie w KRS'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $application->refresh();

    expect($application->registry_status)->toBe(ShopApplication::REGISTRY_MISMATCH)
        ->and($application->status)->toBe(ShopApplication::APPROVED);

    $activity = Activity::query()
        ->inLog('shop_applications')
        ->forSubject($application)
        ->forEvent('registry_checked')
        ->first();

    expect($activity?->causer_id)->toBe($admin->id);

    Livewire::test(ListShopApplications::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$application])
        ->assertSee('Nazwa się różni');
});

it('denies white list recheck and shop applications view to non-admin users', function (): void {
    config(['services.mf_white_list.url' => 'https://wl-api.mf.gov.pl']);
    Http::fake();

    $user = User::factory()->create();
    $application = whiteListShopApplication();

    expect(fn () => app(CheckShopApplicationInWhiteList::class)->handle($application, $user))
        ->toThrow(AuthorizationException::class);

    Http::assertNothingSent();

    $this->actingAs($user, 'admin');
    Auth::shouldUse('admin');

    expect(ShopApplicationResource::canViewAny())->toBeFalse()
        ->and(ShopApplicationResource::canView($application))->toBeFalse();

    Auth::guard('admin')->logout();
    Auth::shouldUse('web');

    $this->actingAs($user, 'web')
        ->get('/admin/zgloszenia-sklepow/'.$application->id)
        ->assertForbidden();
});
