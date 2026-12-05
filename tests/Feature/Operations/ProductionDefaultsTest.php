<?php

use App\Domain\Seo\Models\SeoRedirect;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

it('uses production-safe defaults for 2FA, test photos, shop photo approval and creator toggle', function () {
    expect(SettingKey::AdminTwoFactorRequired->default())->toBeTrue()
        ->and(SettingKey::ShowTestPhotos->default())->toBeFalse()
        ->and(SettingKey::ShopPhotosRequireApproval->default())->toBeTrue()
        ->and(SettingKey::CreatorEnabled->default())->toBeTrue();

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin, 'admin')->get('/admin')->assertRedirect();

    shopSetting(SettingKey::AdminTwoFactorRequired, false);
    $this->actingAs($admin, 'admin')->get('/admin')->assertOk();
});

it('blocks DEV_* credentials outside local and testing environments in config/app.php', function () {
    $keys = ['APP_ENV', 'DEV_ADMIN_EMAIL', 'DEV_ADMIN_PASSWORD', 'DEV_TEST_PASSWORD'];
    $originalEnv = [];
    $originalServer = [];
    $originalGetenv = [];

    foreach ($keys as $key) {
        $originalEnv[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
        $originalServer[$key] = array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null;
        $originalGetenv[$key] = getenv($key);
    }

    $set = static function (string $key, ?string $value): void {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    };

    try {
        $set('APP_ENV', 'production');
        $set('DEV_ADMIN_EMAIL', 'dev-leak@example.test');
        $set('DEV_ADMIN_PASSWORD', 'sekret-dev-haslo');
        $set('DEV_TEST_PASSWORD', 'sekret-test-haslo');

        /** @var array<string, mixed> $prodConfig */
        $prodConfig = require base_path('config/app.php');
        expect($prodConfig['dev_admin_email'])->toBeNull()
            ->and($prodConfig['dev_admin_password'])->toBeNull()
            ->and($prodConfig['dev_test_password'])->toBeNull();

        $set('APP_ENV', 'local');
        /** @var array<string, mixed> $localConfig */
        $localConfig = require base_path('config/app.php');
        expect($localConfig['dev_admin_email'])->toBe('dev-leak@example.test')
            ->and($localConfig['dev_admin_password'])->toBe('sekret-dev-haslo')
            ->and($localConfig['dev_test_password'])->toBe('sekret-test-haslo');
    } finally {
        foreach ($keys as $key) {
            $value = $originalGetenv[$key] === false ? null : (string) $originalGetenv[$key];
            $set($key, $value);
            if ($originalEnv[$key] !== null) {
                $_ENV[$key] = $originalEnv[$key];
            }
            if ($originalServer[$key] !== null) {
                $_SERVER[$key] = $originalServer[$key];
            }
        }
    }
});

it('seeds local dev admin and disables 2FA only in local without overwriting explicit settings', function () {
    $previousEnv = app()->environment();

    try {
        config([
            'app.dev_admin_email' => 'dev-admin@example.test',
            'app.dev_admin_password' => 'sekret-dev-haslo',
        ]);

        app()->instance('env', 'production');
        (new DatabaseSeeder)->run();
        expect(User::where('email', 'dev-admin@example.test')->exists())->toBeFalse();

        app()->instance('env', 'local');
        (new DatabaseSeeder)->run();

        $admin = User::where('email', 'dev-admin@example.test')->first();
        expect($admin)->not->toBeNull()
            ->and($admin?->is_admin)->toBeTrue()
            ->and(app(Settings::class)->get(SettingKey::AdminTwoFactorRequired))->toBeFalse();

        // Advance time so shopSetting() (effective_from = now()->subMinute()) supersedes DatabaseSeeder's now() row.
        $this->travel(2)->minutes();
        shopSetting(SettingKey::AdminTwoFactorRequired, true);
        (new DatabaseSeeder)->run();
        expect(app(Settings::class)->get(SettingKey::AdminTwoFactorRequired))->toBeTrue();
    } finally {
        app()->instance('env', $previousEnv);
    }
});

it('seeds legacy WordPress 301 redirects idempotently', function (string $from, string $to) {
    $response = app(Kernel::class)->handle(Request::create($from));

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toEndWith($to);
})->with([
    ['/wp-login.php', '/logowanie'],
    ['/dashboard', '/moje-akwarium'],
    ['/dashboard/', '/moje-akwarium'],
    ['/redfield', '/moje-akwarium/redfield'],
    ['/redfield/', '/moje-akwarium/redfield'],
    ['/regulamin-platformy-aikwarium', '/regulamin'],
    ['/regulamin-platformy-aikwarium/', '/regulamin'],
    ['/polityka-prywatnosci', '/prywatnosc'],
    ['/polityka-prywatnosci/', '/prywatnosc'],
    ['/polityka-plikow-cookies-eu', '/prywatnosc'],
    ['/polityka-plikow-cookies-eu/', '/prywatnosc'],
    ['/polityka-cookies', '/prywatnosc'],
    ['/polityka-cookies/', '/prywatnosc'],
    ['/wp-sitemap.xml', '/sitemap.xml'],
    ['/wp-sitemap-posts-page-1.xml', '/sitemap.xml'],
]);

it('does not duplicate legacy WordPress redirects when data migration runs again', function () {
    $countBefore = SeoRedirect::query()->count();

    $migration = require database_path('migrations/2026_12_23_000000_seed_legacy_wordpress_seo_redirects.php');
    $migration->up();

    expect(SeoRedirect::query()->count())->toBe($countBefore);
});

it('renders same-tab accessible links to /regulamin and /prywatnosc on registration and consents screens', function () {
    $termsLink = '<a href="'.route('page', 'regulamin').'">Przeczytaj regulamin</a>';
    $privacyLink = '<a href="'.route('page', 'prywatnosc').'">Przeczytaj politykę prywatności</a>';

    foreach ([route('register.create', 'akwarysta'), route('register.create', 'sklep')] as $url) {
        $this->get($url)
            ->assertOk()
            ->assertSeeHtml($termsLink)
            ->assertSeeHtml($privacyLink);
    }

    $user = aquarist();
    shopSetting(SettingKey::ConsentVersion, '2');

    $this->actingAs($user)
        ->get(route('consents'))
        ->assertOk()
        ->assertSeeHtml($termsLink)
        ->assertSeeHtml($privacyLink)
        ->assertDontSeeHtml('target="_blank"');
});
