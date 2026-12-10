<?php

use App\Domain\IdentityAccess\Models\Consent;
use App\Domain\IdentityAccess\Models\SocialAccount;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\SettingVersion;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Spatie\Activitylog\Models\Activity;

const SOCIAL_KID = 'test-key';

/** @return array{0: OpenSSLAsymmetricKey, 1: string} klucz RSA; własny, pusty plik konfiguracji, bo przenośne PHP nie ma openssl.cnf */
function socialRsa(): array
{
    $cnf = sys_get_temp_dir().'/social-openssl.cnf';
    file_put_contents($cnf, '[req]
distinguished_name=dn
[dn]
');
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf]);
    openssl_pkey_export($key, $pem, null, ['config' => $cnf]);

    return [$key, $pem];
}

/** @return array{0: string, 1: array<string, mixed>} klucz prywatny PEM i zestaw JWKS z kluczem publicznym */
function socialKeys(): array
{
    static $cache = null;
    if ($cache === null) {
        [$key, $pem] = socialRsa();
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $cache = [$pem, ['keys' => [['kty' => 'RSA', 'kid' => SOCIAL_KID, 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]]];
    }

    return $cache;
}

/** @param array<string, mixed> $override */
function socialToken(string $provider, array $override = [], ?string $pem = null): string
{
    $claims = [
        'iss' => $provider === 'google' ? 'https://accounts.google.com' : 'https://appleid.apple.com',
        'aud' => 'client-id',
        'sub' => 'sub-123',
        'email' => 'gosc@example.com',
        'email_verified' => true,
        'iat' => time() - 10,
        'exp' => time() + 600,
        ...$override,
    ];

    return JWT::encode($claims, $pem ?? socialKeys()[0], 'RS256', SOCIAL_KID);
}

function socialSetting(SettingKey $key, bool $on): void
{
    SettingVersion::where('key', $key->value)->delete();
    shopSetting($key, $on);
}

beforeEach(function (): void {
    Cache::flush();
    config([
        'services.google.client_id' => 'client-id', 'services.google.client_secret' => 'secret',
        'services.apple.client_id' => 'client-id', 'services.apple.team_id' => 'T', 'services.apple.key_id' => 'K', 'services.apple.private_key' => '/x.p8',
    ]);
    shopSetting(SettingKey::SocialLoginGoogle, true);
    shopSetting(SettingKey::SocialLoginApple, true);
    Http::fake([
        'www.googleapis.com/*' => Http::response(socialKeys()[1]),
        'appleid.apple.com/*' => Http::response(socialKeys()[1]),
    ]);
});

function socialPost(string $provider, string $token, array $extra = [])
{
    return test()->postJson('/api/v1/auth/social', ['provider' => $provider, 'id_token' => $token, 'device_name' => 'Telefon', ...$extra]);
}

it('creates a passwordless verified account and issues an app token without consents', function (): void {
    socialPost('google', socialToken('google', ['name' => 'Jan Test']))
        ->assertOk()
        ->assertJsonPath('data.user.email', 'gosc@example.com')
        ->assertJsonPath('data.user.consents_current', false)
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.device.name', 'Telefon');

    $user = User::where('email', 'gosc@example.com')->firstOrFail();
    expect($user->password)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(Consent::where('user_id', $user->id)->count())->toBe(0)
        ->and(SocialAccount::where('user_id', $user->id)->count())->toBe(1)
        ->and(Activity::where('event', 'social_created')->count())->toBe(1);
});

it('links to an existing account by verified email and logs in again by provider id', function (): void {
    $user = User::factory()->create(['email' => 'gosc@example.com']);

    socialPost('google', socialToken('google'))->assertOk()->assertJsonPath('data.user.id', $user->id);
    // kolejne logowanie z innym adresem po stronie dostawcy nadal trafia na to samo konto
    socialPost('google', socialToken('google', ['email' => 'inny@example.com']))->assertOk()->assertJsonPath('data.user.id', $user->id);

    expect(User::count())->toBe(1)->and($user->fresh()->password)->not->toBeNull()
        ->and(Activity::where('event', 'social_linked')->count())->toBe(1);
});

it('never links on an unverified provider email', function (): void {
    $user = User::factory()->create(['email' => 'gosc@example.com']);

    socialPost('google', socialToken('google', ['email_verified' => false]))->assertStatus(422);
    socialPost('apple', socialToken('apple', ['email_verified' => 'false']))->assertStatus(422);

    expect(SocialAccount::count())->toBe(0)->and(User::count())->toBe(1)->and($user->fresh()->password)->not->toBeNull();
});

it('treats apple string email_verified and private relay addresses as normal', function (): void {
    socialPost('apple', socialToken('apple', ['email' => 'abc@privaterelay.appleid.com', 'email_verified' => 'true']), ['full_name' => 'Ola Apple'])
        ->assertOk()->assertJsonPath('data.user.name', 'Ola Apple');
});

it('resets the password of an unverified account when the provider confirms the address', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'gosc@example.com']);

    socialPost('google', socialToken('google'))->assertOk();

    expect($user->fresh()->password)->toBeNull()->and($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('returns 404 for a disabled or unconfigured provider', function (): void {
    socialSetting(SettingKey::SocialLoginApple, false);
    socialPost('apple', socialToken('apple'))->assertNotFound();

    config(['services.google.client_secret' => '']);
    socialPost('google', socialToken('google'))->assertNotFound();

    $this->get('/logowanie/apple')->assertNotFound();
    $this->get('/logowanie/google')->assertNotFound();
    $this->get('/api/v1/bootstrap')->assertJsonPath('data.social_login', ['google' => false, 'apple' => false]);
});

it('rejects a bad signature, audience, issuer, nonce and an expired token', function (): void {
    [, $otherPem] = socialRsa();

    foreach ([
        socialToken('google', [], $otherPem),
        socialToken('google', ['aud' => 'obcy-klient']),
        socialToken('google', ['iss' => 'https://zly.example.com']),
        socialToken('google', ['exp' => time() - 3600, 'iat' => time() - 7200]),
        'to-nie-jest-jwt',
    ] as $token) {
        socialPost('google', $token)->assertStatus(401);
    }
    socialPost('google', socialToken('google', ['nonce' => 'a']), ['nonce' => 'b'])->assertStatus(401);
    socialPost('google', socialToken('google', ['nonce' => 'a']), ['nonce' => 'a'])->assertOk();

    expect(SocialAccount::count())->toBe(1);
});

it('accepts mobile client ids as audience', function (): void {
    config(['services.google.audiences' => ['android-client']]);

    socialPost('google', socialToken('google', ['aud' => 'android-client']))->assertOk();
});

it('forbids unlinking the only login method of a passwordless account and allows it otherwise', function (): void {
    socialPost('google', socialToken('google'))->assertOk();
    $user = User::where('email', 'gosc@example.com')->firstOrFail();

    $this->actingAs($user)->from('/moje-konto')->delete('/moje-konto/logowanie/google')->assertSessionHasErrors('social');
    expect(SocialAccount::count())->toBe(1);

    $user->forceFill(['password' => 'haslo-123456'])->save();
    $this->actingAs($user)->delete('/moje-konto/logowanie/google')->assertSessionHasNoErrors();

    expect(SocialAccount::count())->toBe(0)->and(Activity::where('event', 'social_unlinked')->count())->toBe(1);
});

it('shows buttons only for enabled providers and signs in through the web callback', function (): void {
    socialSetting(SettingKey::SocialLoginApple, false);
    $this->get('/logowanie')->assertSee('Kontynuuj z Google')->assertDontSee('Zaloguj się przez Apple');

    $remote = (new Laravel\Socialite\Two\User)->setRaw(['email_verified' => true])->map(['id' => 'g-1', 'email' => 'web@example.com', 'name' => 'Web']);
    $provider = Mockery::mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($remote);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->get('/logowanie/google/powrot')->assertRedirect(route('consents'));
    $this->assertAuthenticated();
});
