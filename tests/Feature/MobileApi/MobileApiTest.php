<?php

use App\Domain\IdentityAccess\Actions\ChangeAccess;
use App\Domain\IdentityAccess\Actions\ExportAccount;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\ChangeAccessData;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Models\AccessChangeKind;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\Consent;
use App\Domain\IdentityAccess\WordPressPassword;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\ShopState;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;

afterEach(fn () => Carbon::setTestNow());

it('returns bootstrap config without authentication and handles api disabled flag', function (): void {
    Carbon::setTestNow('2026-12-01 10:00:00');
    shopSetting(SettingKey::ConsentVersion, '3');
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'enabled' => true,
        'min_app_version' => '1.2.3',
    ]);

    $this->getJson('/api/v1/bootstrap')
        ->assertOk()
        ->assertHeader('X-Min-App-Version', '1.2.3')
        ->assertHeader('X-Request-Id')
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.min_app_version', '1.2.3')
        ->assertJsonPath('data.consents.version', '3')
        ->assertJsonPath('data.plans.free.tier', 'tank')
        ->assertJsonPath('data.plans.free.label', 'Free')
        ->assertJsonPath('data.plans.pro.tier', 'fishroom')
        ->assertJsonPath('data.plans.pro.label', 'Pro');

    $user = aquarist();
    $issued = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'));

    Carbon::setTestNow('2026-12-01 10:05:00');
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'enabled' => false,
        'min_app_version' => '1.2.3',
    ]);

    $this->getJson('/api/v1/bootstrap')
        ->assertOk()
        ->assertJsonPath('data.enabled', false);

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'Telefon',
    ])->assertStatus(503)->assertJsonPath('error.code', 'api_disabled');

    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertStatus(503)
        ->assertJsonPath('error.code', 'api_disabled');
});

it('logs in aquarist with Free and Pro plans, logs activity and migrates WordPress password hashes', function (): void {
    $freeUser = aquarist(fishroom: false);
    $proUser = aquarist(fishroom: true);

    $freeResponse = $this->postJson('/api/v1/auth/login', [
        'email' => $freeUser->email,
        'password' => 'password',
        'device_name' => 'Pixel 9',
    ]);

    $freeResponse->assertOk()
        ->assertHeader('X-Request-Id')
        ->assertHeader('X-Min-App-Version', '1.0.0')
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.device.name', 'Pixel 9')
        ->assertJsonPath('data.device.is_current', true)
        ->assertJsonPath('data.user.tier', 'tank')
        ->assertJsonPath('data.user.plan', 'Free');

    expect(Activity::where('log_name', 'mobile_api')->where('event', 'mobile_login')->where('causer_id', $freeUser->id)->exists())
        ->toBeTrue();

    $proResponse = $this->postJson('/api/v1/auth/login', [
        'email' => $proUser->email,
        'password' => 'password',
        'device_name' => 'iPhone 16',
    ]);

    $proResponse->assertOk()
        ->assertJsonPath('data.user.tier', 'fishroom')
        ->assertJsonPath('data.user.plan', 'Pro');

    // Migracja skrótu hasła WordPressa 6.8+ ($wp$2y$...) do zwykłego bcrypt przy logowaniu mobilnym.
    $legacyUser = aquarist();
    $wpHash = '$wp'.password_hash(base64_encode(hash_hmac('sha384', 'StareHaslo123', 'wp-sha384', true)), PASSWORD_BCRYPT);
    DB::table('users')->where('id', $legacyUser->id)->update(['password' => $wpHash]);
    $legacyUser->refresh();
    expect(WordPressPassword::isLegacy($legacyUser->password))->toBeTrue();

    $this->postJson('/api/v1/auth/login', [
        'email' => $legacyUser->email,
        'password' => 'StareHaslo123',
        'device_name' => 'Samsung S24',
    ])->assertOk();

    $legacyUser->refresh();
    expect(WordPressPassword::isLegacy($legacyUser->password))->toBeFalse()
        ->and(Hash::check('StareHaslo123', $legacyUser->password))->toBeTrue();
});

it('returns identical error for unknown email and wrong password without enumerating accounts', function (): void {
    $active = aquarist();
    $unverified = User::factory()->unverified()->create();
    $suspended = User::factory()->create(['suspended_at' => now()]);

    $unknownRes = $this->postJson('/api/v1/auth/login', [
        'email' => 'nie-istnieje@example.com',
        'password' => 'bledne-haslo',
        'device_name' => 'Telefon',
    ])->assertUnauthorized();

    $wrongPassRes = $this->postJson('/api/v1/auth/login', [
        'email' => $active->email,
        'password' => 'bledne-haslo',
        'device_name' => 'Telefon',
    ])->assertUnauthorized();

    $unverifiedWrongPassRes = $this->postJson('/api/v1/auth/login', [
        'email' => $unverified->email,
        'password' => 'bledne-haslo',
        'device_name' => 'Telefon',
    ])->assertUnauthorized();

    $suspendedWrongPassRes = $this->postJson('/api/v1/auth/login', [
        'email' => $suspended->email,
        'password' => 'bledne-haslo',
        'device_name' => 'Telefon',
    ])->assertUnauthorized();

    expect($wrongPassRes->json('error.code'))->toBe($unknownRes->json('error.code'))
        ->and($wrongPassRes->json('error.message'))->toBe($unknownRes->json('error.message'))
        ->and($unverifiedWrongPassRes->json('error.code'))->toBe($unknownRes->json('error.code'))
        ->and($unverifiedWrongPassRes->json('error.message'))->toBe($unknownRes->json('error.message'))
        ->and($suspendedWrongPassRes->json('error.code'))->toBe($unknownRes->json('error.code'))
        ->and($suspendedWrongPassRes->json('error.message'))->toBe($unknownRes->json('error.message'));
});

it('enforces login rate limits per email and per IP as well as general rate limit per token', function (): void {
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'login_per_email_per_minute' => 2,
        'login_per_email_global_max' => 4,
        'login_per_ip_per_minute' => 3,
        'requests_per_minute' => 2,
    ]);

    $user = aquarist();

    // Limit per e-mail + IP (ta sama para e-mail i IP)
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Globalny limit per e-mail (różne IP)
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.2'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.3'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.4'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Limit per IP (różne adresy e-mail)
    for ($i = 1; $i <= 3; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
            ->postJson('/api/v1/auth/login', ['email' => "brak{$i}@example.com", 'password' => 'zle', 'device_name' => 'Tel'])
            ->assertUnauthorized();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => 'brak4@example.com', 'password' => 'zle', 'device_name' => 'Tel'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Ogólny limit per token
    $issued = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'));
    $this->withToken($issued->plainTextToken)->getJson('/api/v1/me')->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    $this->withToken($issued->plainTextToken)->getJson('/api/v1/me')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');
});

it('evicts the least recently used device token when max_devices_per_user is exceeded', function (): void {
    Carbon::setTestNow('2026-12-01 10:00:00');
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'max_devices_per_user' => 2,
    ]);

    $user = aquarist();

    $first = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'Urządzenie 1',
    ])->assertOk();
    $firstToken = (string) $first->json('data.token');

    Carbon::setTestNow('2026-12-01 10:05:00');
    $second = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'Urządzenie 2',
    ])->assertOk();
    $secondToken = (string) $second->json('data.token');

    // Użycie urządzenia 1 czyni urządzenie 2 najdawniej używanym.
    Carbon::setTestNow('2026-12-01 10:10:00');
    $this->withToken($firstToken)->getJson('/api/v1/me')->assertOk();

    Carbon::setTestNow('2026-12-01 10:15:00');
    $third = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'Urządzenie 3',
    ])->assertOk();
    $thirdToken = (string) $third->json('data.token');

    expect($user->tokens()->count())->toBe(2);

    $this->withToken($secondToken)->getJson('/api/v1/me')->assertUnauthorized();
    $this->withToken($firstToken)->getJson('/api/v1/me')->assertOk();
    $this->withToken($thirdToken)->getJson('/api/v1/me')->assertOk();
});

it('mutually rejects shop tokens on mobile API and user tokens on shop API', function (): void {
    [$shop, $owner] = openShop();
    $shop->forceFill(['state' => ShopState::Active, 'activated_at' => now()])->save();

    $shopToken = app(CreateShopApiToken::class)->handle($owner, $shop, 'ERP sklepu', ShopApiAbility::values());
    $user = aquarist();
    $userToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon akwarysty'));

    // Token sklepu nie wejdzie do /api/v1/* akwarysty
    $this->withToken($shopToken->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    // Token użytkownika nie wejdzie do /api/v1/shop/*
    $this->withToken($userToken->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    // Token użytkownika bez zdolności mobile:app również jest odrzucany
    $otherUserToken = $user->createToken('Inny', ['other:ability']);
    $this->withToken($otherUserToken->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');
});

it('rejects suspended accounts and unverified emails on login and token requests', function (): void {
    $suspended = User::factory()->create(['suspended_at' => now()]);
    $unverified = User::factory()->unverified()->create();

    $this->postJson('/api/v1/auth/login', [
        'email' => $suspended->email,
        'password' => 'password',
        'device_name' => 'Telefon',
    ])->assertForbidden()->assertJsonPath('error.code', 'account_suspended');

    $this->postJson('/api/v1/auth/login', [
        'email' => $unverified->email,
        'password' => 'password',
        'device_name' => 'Telefon',
    ])->assertForbidden()->assertJsonPath('error.code', 'email_unverified');

    $suspendedToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($suspended, 'Telefon'));
    $this->withToken($suspendedToken->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'account_suspended');

    $unverifiedToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($unverified, 'Telefon'));
    $this->withToken($unverifiedToken->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'email_unverified');
});

it('requires current consents on protected endpoints and allows accepting them via POST /api/v1/consents', function (): void {
    $user = aquarist();
    $issued = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'));

    shopSetting(SettingKey::ConsentVersion, '2');

    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'consents_required')
        ->assertJsonPath('error.details.required_version', '2');

    $this->withToken($issued->plainTextToken)
        ->patchJson('/api/v1/me', ['name' => 'Nowa Nazwa'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'consents_required');

    $this->withToken($issued->plainTextToken)
        ->postJson('/api/v1/consents', [
            'terms' => true,
            'privacy' => true,
            'adult' => true,
            'newsletter' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.version', '2')
        ->assertJsonPath('data.consents_current', true);

    $this->withToken($issued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.consents_current', true);
});

it('enforces idle_days and max_age_days expiration, deletes expired tokens and throttles last_used_at updates', function (): void {
    $user = aquarist();

    // Test odświeżania last_used_at (maks. co 60 s) oraz idle_days (60 dni)
    Carbon::setTestNow('2026-01-01 10:00:00');
    $idleIssued = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon idle'));
    $idleId = (int) $idleIssued->token->getKey();

    $this->withToken($idleIssued->plainTextToken)->getJson('/api/v1/me')->assertOk();
    $firstTouch = PersonalAccessToken::find($idleId)?->last_used_at?->toIso8601String();
    expect($firstTouch)->not->toBeNull();

    Carbon::setTestNow('2026-01-01 10:00:30');
    $this->withToken($idleIssued->plainTextToken)->getJson('/api/v1/me')->assertOk();
    expect(PersonalAccessToken::find($idleId)?->last_used_at?->toIso8601String())->toBe($firstTouch);

    Carbon::setTestNow('2026-01-01 10:01:05');
    $this->withToken($idleIssued->plainTextToken)->getJson('/api/v1/me')->assertOk();
    $secondTouch = PersonalAccessToken::find($idleId)?->last_used_at?->toIso8601String();
    expect($secondTouch)->not->toBe($firstTouch);

    // 60 dni bez użycia -> wygasa, zostaje usunięty i zwraca 401
    Carbon::setTestNow('2026-03-02 10:01:05');
    $this->withToken($idleIssued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'token_expired');
    expect(PersonalAccessToken::find($idleId))->toBeNull();

    // Test max_age_days (365 dni od utworzenia mimo regularnego używania)
    Carbon::setTestNow('2026-01-01 12:00:00');
    $ageIssued = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon max age'));
    $ageId = (int) $ageIssued->token->getKey();

    foreach ([50, 100, 150, 200, 250, 300, 350] as $days) {
        Carbon::setTestNow(Carbon::parse('2026-01-01 12:00:00')->addDays($days));
        $this->withToken($ageIssued->plainTextToken)->getJson('/api/v1/me')->assertOk();
    }

    Carbon::setTestNow(Carbon::parse('2026-01-01 12:00:00')->addDays(365));
    $this->withToken($ageIssued->plainTextToken)
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'token_expired');
    expect(PersonalAccessToken::find($ageId))->toBeNull();
});

it('registers aquarist account via RegisterAccount without issuing a token before email verification', function (): void {
    Notification::fake();

    $payload = [
        'name' => 'Anna Nowak',
        'email' => 'anna.nowak@example.com',
        'password' => 'BezpieczneHaslo123',
        'password_confirmation' => 'BezpieczneHaslo123',
        'terms' => true,
        'privacy' => true,
        'adult' => true,
        'newsletter' => false,
    ];

    $res = $this->postJson('/api/v1/auth/register', $payload);
    $res->assertCreated()
        ->assertJsonPath('data.status', 'verification_required')
        ->assertJsonMissingPath('data.token');

    $user = User::where('email', 'anna.nowak@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->type)->toBe(AccountType::Aquarist)
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and(Consent::forUser($user)->where('granted', true)->count())->toBe(3)
        ->and(PersonalAccessToken::count())->toBe(0);

    // Ponowna rejestracja tym samym adresem zwraca identyczny stan bez enumeracji
    $this->postJson('/api/v1/auth/register', $payload)
        ->assertCreated()
        ->assertJsonPath('data.status', 'verification_required');
});

it('manages devices, logout, profile updates and account deletion via API', function (): void {
    $user = aquarist();
    $otherUser = aquarist();

    $d1 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon 1'));
    $d2 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Tablet 2'));
    $d3 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon 3'));
    $otherDevice = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($otherUser, 'Obcy telefon'));

    $list = $this->withToken($d1->plainTextToken)
        ->getJson('/api/v1/auth/devices')
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $currentItems = array_values(array_filter(
        $list->json('data'),
        static fn (array $item): bool => $item['is_current'] === true,
    ));
    expect($currentItems)->toHaveCount(1)
        ->and($currentItems[0]['id'])->toBe((int) $d1->token->getKey());

    // Cudze urządzenie -> 404
    $this->withToken($d1->plainTextToken)
        ->deleteJson('/api/v1/auth/devices/'.(int) $otherDevice->token->getKey())
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    // Odwołanie jednego własnego urządzenia
    $this->withToken($d1->plainTextToken)
        ->deleteJson('/api/v1/auth/devices/'.(int) $d2->token->getKey())
        ->assertOk()
        ->assertJsonPath('data.revoked', true);
    $this->withToken($d2->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();

    // Wyloguj wszędzie oprócz bieżącego
    $this->withToken($d1->plainTextToken)
        ->deleteJson('/api/v1/auth/devices')
        ->assertOk()
        ->assertJsonPath('data.revoked_count', 1);
    $this->withToken($d3->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    $this->withToken($d1->plainTextToken)->getJson('/api/v1/me')->assertOk();

    // Edycja profilu (PATCH /me)
    $this->withToken($d1->plainTextToken)
        ->patchJson('/api/v1/me', ['name' => 'Marek Akwarysta', 'city' => 'Gdańsk'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Marek Akwarysta')
        ->assertJsonPath('data.city', 'Gdańsk');

    $this->withToken($d1->plainTextToken)
        ->patchJson('/api/v1/me', ['city' => ''])
        ->assertOk()
        ->assertJsonPath('data.city', null);

    // Wylogowanie bieżącego tokenu
    $this->withToken($d1->plainTextToken)
        ->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertJsonPath('data.logged_out', true);
    $this->withToken($d1->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();

    // DELETE /me: wymaga poprawnego hasła, usuwa konto i wszystkie tokeny
    $fresh = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Ostatni telefon'));
    $this->withToken($fresh->plainTextToken)
        ->deleteJson('/api/v1/me', ['current_password' => 'zle-haslo'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    $this->withToken($fresh->plainTextToken)
        ->deleteJson('/api/v1/me', ['current_password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(User::find($user->id))->toBeNull()
        ->and(PersonalAccessToken::where('tokenable_id', $user->id)->where('tokenable_type', User::class)->count())->toBe(0);

    // Administrator nie może usunąć własnego konta przez DELETE /me
    $admin = User::factory()->admin()->create();
    $adminToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($admin, 'Telefon admina'));
    $this->withToken($adminToken->plainTextToken)
        ->deleteJson('/api/v1/me', ['current_password' => 'password'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'forbidden');
});

it('revokes all user tokens on password change, password reset and account suspension', function (): void {
    // 1. Zmiana hasła w webie
    $user1 = aquarist();
    $t1 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user1, 'Telefon 1'));
    $this->actingAs($user1)
        ->post(route('account.password'), [
            'current_password' => 'password',
            'password' => 'NoweHaslo123!',
            'password_confirmation' => 'NoweHaslo123!',
        ])
        ->assertRedirect();

    $this->withToken($t1->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    expect($user1->tokens()->count())->toBe(0);

    // 2. Reset hasła (trasa wymaga gościa, więc wylogowujemy sesję webową z kroku 1)
    Auth::logout();
    $this->actingAsGuest();
    $user2 = aquarist();
    $t2 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user2, 'Telefon 2'));
    $resetToken = Password::broker()->createToken($user2);
    $this->post(route('password.update'), [
        'token' => $resetToken,
        'email' => $user2->email,
        'password' => 'ResetHaslo123!',
        'password_confirmation' => 'ResetHaslo123!',
    ])->assertRedirect(route('login'));

    $this->withToken($t2->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    expect($user2->tokens()->count())->toBe(0);

    // 3. Zawieszenie konta przez ChangeAccess
    $admin = User::factory()->admin()->create();
    $user3 = aquarist();
    $t3 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user3, 'Telefon 3'));

    app(ChangeAccess::class)->handle(new ChangeAccessData(
        actor: $admin,
        user: $user3,
        kind: AccessChangeKind::Suspended,
        reason: 'Naruszenie regulaminu',
    ));

    expect($user3->tokens()->count())->toBe(0);
    $this->withToken($t3->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
});

it('shows and revokes mobile devices on web account page and includes them in account export', function (): void {
    $user = aquarist();
    $otherUser = aquarist();

    $device1 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'iPhone Domowy'));
    $device2 = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'iPad Salon'));
    $otherDevice = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($otherUser, 'Obcy Android'));

    // Eksport danych konta zawiera urządzenia bez skrótu tokenu
    $exported = app(ExportAccount::class)->handle($user);
    expect($exported['mobile_devices'])->toHaveCount(2)
        ->and($exported['mobile_devices'][0]['name'])->toBe('iPhone Domowy')
        ->and($exported['mobile_devices'][0])->not->toHaveKey('token');

    // Strona /moje-konto pokazuje sekcję „Zalogowane urządzenia”
    $this->actingAs($user)
        ->get(route('account'))
        ->assertOk()
        ->assertSee('Zalogowane urządzenia')
        ->assertSee('iPhone Domowy')
        ->assertSee('iPad Salon')
        ->assertSee('Wyloguj wszędzie');

    // Cudze urządzenie -> 404
    $this->actingAs($user)
        ->delete(route('account.devices.destroy', (int) $otherDevice->token->getKey()))
        ->assertNotFound();

    // Odwołanie jednego urządzenia
    $this->actingAs($user)
        ->delete(route('account.devices.destroy', (int) $device1->token->getKey()))
        ->assertRedirect();
    $this->withToken($device1->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    $this->withToken($device2->plainTextToken)->getJson('/api/v1/me')->assertOk();

    // Wyloguj wszędzie
    $this->actingAs($user)
        ->post(route('account.devices.destroy-all'))
        ->assertRedirect();
    $this->withToken($device2->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    expect($user->tokens()->count())->toBe(0);
});
