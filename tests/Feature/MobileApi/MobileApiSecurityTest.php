<?php

use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

afterEach(fn () => Carbon::setTestNow());

it('rate limits password attempts on DELETE /api/v1/me per user with Retry-After', function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'delete_account_max_attempts' => 2,
        'delete_account_window_seconds' => 900,
    ]);

    $userA = aquarist();
    $userB = aquarist();
    $tokenA = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($userA, 'Telefon A'))->plainTextToken;
    $tokenB = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($userB, 'Telefon B'))->plainTextToken;

    $this->withToken($tokenA)
        ->deleteJson('/api/v1/me', ['current_password' => 'zle-1'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    $this->withToken($tokenA)
        ->deleteJson('/api/v1/me', ['current_password' => 'zle-2'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    // Po przekroczeniu limitu także poprawne hasło zwraca 429 z Retry-After i nie usuwa konta.
    $this->withToken($tokenA)
        ->deleteJson('/api/v1/me', ['current_password' => 'password'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-Min-App-Version', '1.0.0')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    expect(User::find($userA->id))->not->toBeNull();

    // Limit jest per użytkownik: inne konto nie zostaje zablokowane.
    $this->withToken($tokenB)
        ->deleteJson('/api/v1/me', ['current_password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(User::find($userB->id))->toBeNull();

    // Po upływie okna limit wygasa i użytkownik A może usunąć konto.
    Carbon::setTestNow('2026-12-10 10:15:01');
    $this->withToken($tokenA)
        ->deleteJson('/api/v1/me', ['current_password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(User::find($userA->id))->toBeNull();
});

it('runs Hash::check on a constant hash when login email does not exist', function (): void {
    Hash::shouldReceive('check')
        ->once()
        ->with(
            'nieznane-haslo',
            Mockery::on(static fn (mixed $hash): bool => is_string($hash) && str_starts_with($hash, '$2y$12$')),
        )
        ->andReturn(false);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'brak-konta@example.com',
        'password' => 'nieznane-haslo',
        'device_name' => 'Telefon',
    ])->assertUnauthorized()
        ->assertJsonPath('error.code', 'invalid_credentials');
});

it('rejects passwords longer than 1024 characters on login, registration and DELETE /api/v1/me', function (): void {
    $user = aquarist();
    $token = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'))->plainTextToken;
    $tooLong = str_repeat('a', 1025);

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => $tooLong,
        'device_name' => 'Telefon',
    ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['password']]]);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Jan Nowak',
        'email' => 'dlugie-haslo@example.com',
        'password' => $tooLong,
        'password_confirmation' => $tooLong,
        'terms' => true,
        'privacy' => true,
        'adult' => true,
    ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['password']]]);

    $this->withToken($token)
        ->deleteJson('/api/v1/me', [
            'current_password' => $tooLong,
        ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['current_password']]]);
});

it('prevents victim account lockout across IPs while enforcing global per-email login limit', function (): void {
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'login_per_email_per_minute' => 2,
        'login_per_email_global_max' => 5,
        'login_per_email_global_window_seconds' => 900,
        'login_per_ip_per_minute' => 20,
    ]);

    $user = aquarist();

    // Atakujący z jednego IP wyczerpuje limit email+IP (2/min).
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Bot'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Bot'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Bot'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Prawdziwy użytkownik z innego IP nadal może się zalogować.
    $this->withServerVariables(['REMOTE_ADDR' => '10.20.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password', 'device_name' => 'Telefon'])
        ->assertOk();

    // Atak rozproszony z wielu IP dobija do globalnego limitu per e-mail (5/15 min).
    $this->withServerVariables(['REMOTE_ADDR' => '10.30.0.1'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Bot'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.30.0.2'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Bot'])
        ->assertUnauthorized();
    $this->withServerVariables(['REMOTE_ADDR' => '10.30.0.3'])
        ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'zle', 'device_name' => 'Bot'])
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');
});

it('enforces max_payload_bytes and valid JSON across api_mobile routes', function (): void {
    $user = aquarist();
    $token = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'))->plainTextToken;

    // Domyślny limit 65536 bajtów odrzuca ładunek > 64 KB na trasie publicznej.
    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => str_repeat('x', 66000),
        'device_name' => 'Telefon',
    ])->assertStatus(413)
        ->assertHeader('X-Min-App-Version', '1.0.0')
        ->assertJsonPath('error.code', 'payload_too_large');

    // Limit z ustawienia mobile.api obowiązuje także na trasach chronionych.
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'max_payload_bytes' => 1024,
    ]);

    $this->withToken($token)
        ->postJson('/api/v1/tanks', [
            'name' => 'Salon',
            'type' => 'Ogólne / Towarzyskie',
            'size_band' => 'medium',
            'notes' => str_repeat('a', 1200),
        ])->assertStatus(413)
        ->assertHeader('X-Min-App-Version', '1.0.0')
        ->assertJsonPath('error.code', 'payload_too_large');

    $this->call(
        'POST',
        '/api/v1/auth/login',
        server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        content: '{"email":',
    )->assertStatus(400)
        ->assertHeader('X-Min-App-Version', '1.0.0')
        ->assertJsonPath('error.code', 'malformed_json');
});

it('rate limits invalid mobile API token attempts per IP', function (): void {
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'invalid_auth_per_minute' => 2,
    ]);

    $user = aquarist();
    $validToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'))->plainTextToken;

    $this->withServerVariables(['REMOTE_ADDR' => '10.40.0.1'])
        ->withToken('999|akw_app_niepoprawny')
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    $this->withServerVariables(['REMOTE_ADDR' => '10.40.0.1'])
        ->withToken('999|akw_app_niepoprawny_2')
        ->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    $this->withServerVariables(['REMOTE_ADDR' => '10.40.0.1'])
        ->withToken('999|akw_app_niepoprawny_3')
        ->getJson('/api/v1/me')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-Min-App-Version', '1.0.0')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Inny adres IP z poprawnym tokenem nadal ma dostęp.
    $this->withServerVariables(['REMOTE_ADDR' => '10.40.0.2'])
        ->withToken($validToken)
        ->getJson('/api/v1/me')
        ->assertOk();
});

it('validates measured_at bounds from mobile.api settings with Polish error messages', function (): void {
    Carbon::setTestNow('2026-12-10 12:00:00');

    $user = aquarist();
    $tank = tankFor($user);
    $token = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'))->plainTextToken;

    // Granice domyślne (+1 dzień oraz -365 dni) są akceptowane.
    $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2026-12-11T12:00:00Z',
            'values' => ['ph' => '7.0'],
        ])->assertCreated();

    $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2025-12-10T12:00:00Z',
            'values' => ['ph' => '7.1'],
        ])->assertCreated();

    // Ponad +1 dzień w przyszłość -> 422 z komunikatem po polsku.
    $tooFuture = $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2026-12-11T12:01:00Z',
            'values' => ['ph' => '7.0'],
        ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    expect((string) $tooFuture->json('error.details.measured_at.0'))
        ->toContain('Data pomiaru')
        ->toContain('1 dzień');

    // Ponad 365 dni wstecz -> 422 z komunikatem po polsku.
    $tooOld = $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2025-12-09T12:00:00Z',
            'values' => ['ph' => '7.0'],
        ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    expect((string) $tooOld->json('error.details.measured_at.0'))
        ->toContain('Data pomiaru')
        ->toContain('365 dni');

    // Nadpisanie granic ustawieniem mobile.api.
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'measurement_max_future_days' => 0,
        'measurement_max_past_days' => 7,
    ]);

    $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2026-12-10T13:00:00Z',
            'values' => ['ph' => '7.0'],
        ])->assertUnprocessable()
        ->assertJsonPath('error.details.measured_at.0', 'Data pomiaru nie może być z przyszłości.');

    $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2026-12-02T12:00:00Z',
            'values' => ['ph' => '7.0'],
        ])->assertUnprocessable()
        ->assertJsonPath('error.details.measured_at.0', 'Data pomiaru nie może być wcześniejsza niż 7 dni wstecz.');

    $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2026-12-05T12:00:00Z',
            'values' => ['ph' => '7.0'],
        ])->assertCreated();
});

it('enforces tank write authorization on PATCH and DELETE matching /moje-akwarium', function (): void {
    $owner = aquarist(fishroom: true);
    $tank1 = tankFor($owner, 'Pierwszy');
    $tank2 = tankFor($owner, 'Drugi');
    $owner->forceFill(['fishroom_ends_at' => now()->subDay()])->save();
    $ownerToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($owner, 'Telefon właściciela'))->plainTextToken;

    $other = aquarist();
    $otherToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($other, 'Telefon innego'))->plainTextToken;

    $suspended = aquarist();
    $suspendedTank = tankFor($suspended, 'Zawieszony');
    $suspendedToken = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($suspended, 'Telefon zawieszonego'))->plainTextToken;
    $suspended->forceFill(['suspended_at' => now()])->save();

    // Gość bez tokenu -> 401
    $this->patchJson("/api/v1/tanks/{$tank1->id}", ['name' => 'Gość'])->assertUnauthorized();
    $this->deleteJson("/api/v1/tanks/{$tank1->id}")->assertUnauthorized();

    // Obcy użytkownik -> 404 (bez ujawniania istnienia cudzego zbiornika)
    $this->withToken($otherToken)->patchJson("/api/v1/tanks/{$tank1->id}", ['name' => 'Obcy'])->assertNotFound();
    $this->withToken($otherToken)->deleteJson("/api/v1/tanks/{$tank1->id}")->assertNotFound();

    // Zawieszone konto -> 403
    $this->withToken($suspendedToken)
        ->patchJson("/api/v1/tanks/{$suspendedTank->id}", ['name' => 'Nowa'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'account_suspended');
    $this->withToken($suspendedToken)
        ->deleteJson("/api/v1/tanks/{$suspendedTank->id}")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'account_suspended');

    // Właściciel w planie Free ponad limitem zbiorników nie doda kolejnego, ale jak w /moje-akwarium może edytować i usuwać własne.
    $this->withToken($ownerToken)
        ->postJson('/api/v1/tanks', [
            'name' => 'Trzeci',
            'type' => 'Ogólne / Towarzyskie',
            'size_band' => 'medium',
        ])->assertForbidden()
        ->assertJsonPath('error.code', 'tank_limit');

    $this->withToken($ownerToken)
        ->patchJson("/api/v1/tanks/{$tank1->id}", ['name' => 'Zmieniony'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Zmieniony');

    $this->withToken($ownerToken)
        ->deleteJson("/api/v1/tanks/{$tank2->id}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    // Nieaktualne zgody blokują zarówno edycję, jak i usunięcie.
    shopSetting(SettingKey::ConsentVersion, '2');

    $this->withToken($ownerToken)
        ->patchJson("/api/v1/tanks/{$tank1->id}", ['name' => 'Zablokowany'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'consents_required');
    $this->withToken($ownerToken)
        ->deleteJson("/api/v1/tanks/{$tank1->id}")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'consents_required');

    expect($tank1->refresh()->name)->toBe('Zmieniony');
});

it('uses akw_app_ prefix for User mobile tokens while keeping akw_shop_ for Shop tokens', function (): void {
    $user = aquarist();

    $login = $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'password',
        'device_name' => 'Pixel 9',
    ])->assertOk();

    $mobilePlainText = (string) $login->json('data.token');
    [, $mobileSecret] = explode('|', $mobilePlainText, 2);

    expect($mobileSecret)->toStartWith('akw_app_');

    $this->withToken($mobilePlainText)
        ->getJson('/api/v1/me')
        ->assertOk();

    [$shop, $shopOwner] = openShop();
    $shopToken = app(CreateShopApiToken::class)->handle($shopOwner, $shop, 'ERP sklepu', ShopApiAbility::values());
    [, $shopSecret] = explode('|', $shopToken->plainTextToken, 2);

    expect($shopSecret)->toStartWith('akw_shop_');
});
