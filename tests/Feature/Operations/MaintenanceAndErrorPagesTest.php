<?php

use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

it('uses static links and avoids route calls on 500 and 503 error views', function () {
    $originalRoutes = Route::getRoutes();
    Route::setRoutes(new RouteCollection);

    try {
        $html500 = view('errors.500')->render();
        $html503 = view('errors.503')->render();
    } finally {
        Route::setRoutes($originalRoutes);
    }

    expect($html500)
        ->toContain('Wystąpił błąd')
        ->toContain('href="/"')
        ->toContain('Strona główna')
        ->toContain('href="/sklep"')
        ->not->toContain('Kontakt')
        ->not->toContain('header-search');

    expect($html503)
        ->toContain('Trwają prace techniczne')
        ->toContain('Serwis jest chwilowo niedostępny')
        ->toContain('href="/"')
        ->toContain('Strona główna')
        ->toContain('href="/sklep"')
        ->not->toContain('Kontakt')
        ->not->toContain('header-search');
});

it('keeps navigation links on 403, 404, 419 and 429 error views', function (string $view, string $heading) {
    $html = view($view)->render();

    expect($html)
        ->toContain($heading)
        ->toContain('Strona główna')
        ->toContain('Kontakt');
})->with([
    ['errors.403', 'Brak dostępu'],
    ['errors.404', 'Nie znaleziono strony'],
    ['errors.419', 'Sesja wygasła'],
    ['errors.429', 'Zbyt wiele prób'],
]);

it('renders standalone Polish 503 view with static home link during maintenance mode', function () {
    try {
        $this->artisan('down', ['--render' => 'errors::503'])->assertSuccessful();

        $this->get('/')
            ->assertStatus(503)
            ->assertSee('Trwają prace techniczne')
            ->assertSee('Serwis jest chwilowo niedostępny')
            ->assertSee('href="/"', false)
            ->assertSee('Strona główna')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertDontSee('Kontakt')
            ->assertDontSee('header-search');

        $this->get('/up')->assertOk();
    } finally {
        $this->artisan('up');
    }

    $this->get('/')->assertOk();
});

it('ships production env example and Linux deploy script with required steps', function () {
    $envProdPath = base_path('.env.production.example');
    $deployPath = base_path('scripts/deploy.sh');

    expect(is_file($envProdPath))->toBeTrue()
        ->and(is_file($deployPath))->toBeTrue();

    $envProd = (string) file_get_contents($envProdPath);
    expect($envProd)
        ->toContain('APP_ENV=production')
        ->toContain('APP_DEBUG=false')
        ->toContain('LOG_STACK=daily')
        ->toContain('LOG_LEVEL=warning')
        ->toContain('LOG_DAILY_DAYS=14')
        ->toContain('SESSION_SECURE_COOKIE=true')
        ->toContain('TRUSTED_PROXIES=')
        ->toContain('QUEUE_CONNECTION=database')
        ->toContain('MAIL_MAILER=smtp')
        ->toContain('VAPID_PUBLIC_KEY=')
        ->toContain('APP_INDEXABLE=true')
        ->toContain('HEALTH_CHECK_TOKEN=')
        ->toContain('BACKUP_VERIFY_DATABASE=');

    $deploy = (string) file_get_contents($deployPath);
    expect($deploy)
        ->not->toContain("\r\n")
        ->toContain('down')
        ->toContain('errors::503')
        ->toContain('--no-dev')
        ->toContain('NPM_BIN="${NPM_BIN:-npm}"')
        ->toContain('run build')
        ->toContain('migrate --force')
        ->toContain('storage:link')
        ->toContain('optimize')
        ->toContain('queue:restart')
        ->toContain('artisan up');
});

it('honors configured trusted proxies for forwarded HTTPS requests', function () {
    config(['trustedproxy.proxies' => '127.0.0.1']);

    $request = null;
    Route::get('/_test-proxy-check', function (Request $req) use (&$request) {
        $request = $req;

        return response('ok');
    });

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('/_test-proxy-check')
        ->assertOk();

    expect($request)->not->toBeNull()
        ->and($request->isSecure())->toBeTrue();
});
