<?php

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/** Zwraca bieżącą wartość nagłówka CSP (egzekwującego lub Report-Only). */
function cspHeaderValue(TestResponse $response): string
{
    return (string) ($response->headers->get('Content-Security-Policy')
        ?? $response->headers->get('Content-Security-Policy-Report-Only')
        ?? '');
}

it('denies optional cookies by default and displays the banner on public pages', function () {
    $response = $this->get('/')->assertOk()
        ->assertSee('data-cookie-banner', false)
        ->assertSee('data-needs-banner="1"', false)
        ->assertSee('Akceptuj wszystkie')
        ->assertSee('Tylko niezbędne')
        ->assertSee('Ustawienia')
        ->assertSee('Ustawienia ciasteczek');

    $state = app(ConsentState::class);
    expect($state->allowsPersonalization())->toBeFalse()
        ->and($state->allowsMarketing())->toBeFalse()
        ->and($state->allowsStatistics())->toBeFalse()
        ->and($state->needsBanner())->toBeTrue();

    expect($response->getContent())
        ->toMatch('/<aside[^>]*data-cookie-banner[^>]*data-needs-banner="1"[^>]*>/')
        ->not->toMatch('/<aside[^>]*data-cookie-banner[^>]*\bhidden\b[^>]*>/');
});

it('saves each of the three consent options via POST and hides the banner afterwards', function (array $payload, bool $expectedP, bool $expectedM, bool $expectedS) {
    $save = $this->from('/prywatnosc')
        ->post('/zgoda-ciasteczka', $payload)
        ->assertRedirect('/prywatnosc');

    $expectedValue = json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => $expectedP, 'm' => $expectedM, 's' => $expectedS], JSON_THROW_ON_ERROR);
    $save->assertCookie(ConsentState::COOKIE_NAME, $expectedValue);

    $rawCookie = $save->getCookie(ConsentState::COOKIE_NAME, false);
    expect($rawCookie)->not->toBeNull()
        ->and($rawCookie->isHttpOnly())->toBeTrue()
        ->and($rawCookie->getSameSite())->toBe('lax');

    $next = $this->withUnencryptedCookie(ConsentState::COOKIE_NAME, $rawCookie->getValue())
        ->get('/')
        ->assertOk()
        ->assertSee('data-needs-banner="0"', false);

    $state = app(ConsentState::class);
    expect($state->allowsPersonalization())->toBe($expectedP)
        ->and($state->allowsMarketing())->toBe($expectedM)
        ->and($state->allowsStatistics())->toBe($expectedS)
        ->and($state->needsBanner())->toBeFalse()
        ->and($next->getContent())->toMatch('/<aside[^>]*data-cookie-banner[^>]*data-needs-banner="0"[^>]*\bhidden\b[^>]*>/');
})->with([
    'accept all' => [['action' => 'accept_all'], true, true, true],
    'necessary only' => [['action' => 'necessary'], false, false, false],
    'custom personalization only' => [['action' => 'custom', 'personalization' => '1'], true, false, false],
    'custom marketing only' => [['action' => 'custom', 'marketing' => '1'], false, true, false],
    'custom statistics only' => [['action' => 'custom', 'statistics' => '1'], false, false, true],
]);

it('asks for consent again for the previous cookie format', function () {
    $oldCookie = json_encode(['v' => '1', 'p' => true, 'm' => true], JSON_THROW_ON_ERROR);

    $this->withCookie(ConsentState::COOKIE_NAME, $oldCookie)
        ->get('/')
        ->assertOk()
        ->assertSee('data-needs-banner="1"', false);

    expect(app(ConsentState::class)->allowsStatistics())->toBeFalse();
});

it('saves consent without reload when called with JSON Accept header', function () {
    $response = $this->postJson('/zgoda-ciasteczka', [
        'action' => 'custom',
        'personalization' => true,
        'marketing' => false,
    ])->assertOk()
        ->assertJson([
            'saved' => true,
            'version' => app(ConsentState::class)->currentVersion(),
            'personalization' => true,
            'marketing' => false,
        ]);

    $response->assertCookie(
        ConsentState::COOKIE_NAME,
        json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => true, 'm' => false, 's' => false], JSON_THROW_ON_ERROR),
    );
});

it('strips the reopen query parameter on redirect back after saving settings without JS', function () {
    $this->from('/prywatnosc?ustawienia-ciasteczek=1')
        ->post('/zgoda-ciasteczka', ['action' => 'necessary'])
        ->assertRedirect('/prywatnosc');
});

it('forgets personalization cookies when personalization consent is revoked', function () {
    $response = $this->withCookie(ConsentState::COOKIE_NAME, json_encode(['v' => '1', 'p' => true, 'm' => true], JSON_THROW_ON_ERROR))
        ->withCookie(ConsentState::RECENT_COOKIE, 'fauna:F001')
        ->withCookie(ConsentState::CITY_COOKIE, 'Poznań')
        ->from('/')
        ->post('/zgoda-ciasteczka', ['action' => 'necessary'])
        ->assertRedirect('/');

    $response->assertCookie(ConsentState::COOKIE_NAME, json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => false, 'm' => false, 's' => false], JSON_THROW_ON_ERROR))
        ->assertCookieExpired(ConsentState::RECENT_COOKIE)
        ->assertCookieExpired(ConsentState::CITY_COOKIE);
});

it('asks for consent again when the configured cookie consent version changes', function () {
    $cookieV1 = json_encode(['v' => '1', 'p' => true, 'm' => true], JSON_THROW_ON_ERROR);
    shopSetting(SettingKey::CookieConsent, ['version' => '2', 'ttl_days' => 90]);

    $this->withCookie(ConsentState::COOKIE_NAME, $cookieV1)
        ->get('/')
        ->assertOk()
        ->assertSee('data-needs-banner="1"', false);

    $state = app(ConsentState::class);
    expect($state->allowsPersonalization())->toBeFalse()
        ->and($state->allowsMarketing())->toBeFalse()
        ->and($state->needsBanner())->toBeTrue();
});

it('keeps CSP unchanged without marketing consent', function () {
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => true,
        'csp_hosts' => [
            'script' => ['https://ads.example.com'],
            'frame' => ['https://frames.example.com'],
            'img' => ['https://img.example.com'],
            'connect' => ['https://connect.example.com'],
        ],
    ]);

    $withoutConsent = cspHeaderValue($this->get('/')->assertOk());
    expect($withoutConsent)
        ->not->toContain('ads.example.com')
        ->not->toContain('frames.example.com')
        ->not->toContain('img.example.com')
        ->not->toContain('connect.example.com')
        ->not->toContain('frame-src');
});

it('keeps CSP unchanged when external ads are disabled even after marketing consent', function () {
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => false,
        'csp_hosts' => [
            'script' => ['https://ads.example.com'],
            'frame' => ['https://frames.example.com'],
            'img' => [],
            'connect' => [],
        ],
    ]);

    $marketingCookie = json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => false, 'm' => true, 's' => false], JSON_THROW_ON_ERROR);
    $disabledExternal = cspHeaderValue($this->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)->get('/')->assertOk());
    expect($disabledExternal)
        ->not->toContain('ads.example.com')
        ->not->toContain('frames.example.com')
        ->not->toContain('frame-src');
});

it('appends configured CSP hosts on public pages after marketing consent', function () {
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => true,
        'csp_hosts' => [
            'script' => ['https://ads.example.com'],
            'frame' => ['https://frames.example.com'],
            'img' => ['https://img.example.com'],
            'connect' => ['https://connect.example.com'],
        ],
    ]);

    $marketingCookie = json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => false, 'm' => true, 's' => false], JSON_THROW_ON_ERROR);
    $csp = cspHeaderValue($this->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)->get('/')->assertOk());

    expect($csp)
        ->toContain("script-src 'self' 'unsafe-inline' 'unsafe-eval' https://ads.example.com")
        ->toContain("img-src 'self' data: blob: https://img.example.com")
        ->toContain("connect-src 'self' https://connect.example.com")
        ->toContain("frame-src 'self' https://frames.example.com");
});

it('never appends external CSP hosts on cart, orders, auth, private pages or Filament panels', function () {
    shopSetting(SettingKey::AdSlotsPolicy, [
        'enabled' => true,
        'external_enabled' => true,
        'csp_hosts' => [
            'script' => ['https://ads.example.com'],
            'frame' => ['https://frames.example.com'],
            'img' => ['https://img.example.com'],
            'connect' => ['https://connect.example.com'],
        ],
    ]);

    $marketingCookie = json_encode(['v' => app(ConsentState::class)->currentVersion(), 'p' => true, 'm' => true, 's' => false], JSON_THROW_ON_ERROR);

    $loginResponse = $this->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get('/logowanie')
        ->assertOk();
    expect(cspHeaderValue($loginResponse))->not->toContain('ads.example.com');

    $adminPanelResponse = $this->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get('/admin/login')
        ->assertOk();
    expect(cspHeaderValue($adminPanelResponse))->not->toContain('ads.example.com');

    $shopPanelResponse = $this->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get('/panel-sklepu/login')
        ->assertOk();
    expect(cspHeaderValue($shopPanelResponse))->not->toContain('ads.example.com');

    $user = aquarist();

    $cartResponse = $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get('/koszyk')
        ->assertOk();
    expect(cspHeaderValue($cartResponse))
        ->not->toContain('ads.example.com')
        ->not->toContain('frames.example.com');

    $ordersResponse = $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $marketingCookie)
        ->get('/zamowienia')
        ->assertOk();
    expect(cspHeaderValue($ordersResponse))->not->toContain('ads.example.com');
});

it('never renders the cookie banner inside Filament panels', function () {
    $this->get('/admin/login')
        ->assertOk()
        ->assertDontSee('data-cookie-banner', false)
        ->assertDontSee('Akceptuj wszystkie');

    $this->get('/panel-sklepu/login')
        ->assertOk()
        ->assertDontSee('data-cookie-banner', false)
        ->assertDontSee('Akceptuj wszystkie');

    shopSetting(SettingKey::AdminTwoFactorRequired, false);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'admin')
        ->get('/admin')
        ->assertOk()
        ->assertDontSee('data-cookie-banner', false)
        ->assertDontSee('Akceptuj wszystkie');
});

it('documents the new consent and personalization cookies on /prywatnosc', function () {
    shopSetting(SettingKey::CookieConsent, ['version' => '1', 'ttl_days' => 120]);

    $this->get('/prywatnosc')
        ->assertOk()
        ->assertSee(ConsentState::COOKIE_NAME)
        ->assertSee(ConsentState::RECENT_COOKIE)
        ->assertSee(ConsentState::CITY_COOKIE)
        ->assertSee('Personalizacja')
        ->assertSee('Do 120 dni');
});

it('validates CookieConsent and AdSlotsPolicy settings and blocks unsafe CSP hosts', function () {
    Gate::define('manage-settings', fn () => true);
    $actor = User::factory()->admin()->create();
    $changer = app(ChangeSetting::class);

    $changer->handle(new ChangeSettingData(
        $actor,
        SettingKey::AdSlotsPolicy,
        [
            'enabled' => true,
            'external_enabled' => true,
            'csp_hosts' => [
                'script' => ['https://pagead2.googlesyndication.com'],
                'frame' => ['https://*.doubleclick.net'],
                'img' => [],
                'connect' => [],
            ],
        ],
        'konfiguracja testowa',
    ));

    expect(fn () => $changer->handle(new ChangeSettingData(
        $actor,
        SettingKey::AdSlotsPolicy,
        [
            'enabled' => true,
            'external_enabled' => true,
            'csp_hosts' => [
                'script' => ['https://ads.example.com; default-src *'],
                'frame' => [],
                'img' => [],
                'connect' => [],
            ],
        ],
        'próba wstrzyknięcia CSP',
    )))->toThrow(ValidationException::class);

    expect(fn () => $changer->handle(new ChangeSettingData(
        $actor,
        SettingKey::AdSlotsPolicy,
        [
            'enabled' => true,
            'external_enabled' => true,
            'csp_hosts' => [
                'script' => ['http://insecure.example.com'],
                'frame' => [],
                'img' => [],
                'connect' => [],
            ],
        ],
        'niebezpieczny schemat',
    )))->toThrow(ValidationException::class);
});
