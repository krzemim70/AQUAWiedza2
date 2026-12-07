<?php

use App\Domain\Settings\SettingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;

function assertSafeErrorPage(TestResponse $response, int $status, string $heading, string $homeHref): void
{
    $response->assertStatus($status)
        ->assertSee('<h1>'.$heading.'</h1>', false)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('href="'.$homeHref.'"', false)
        ->assertSee('Strona główna')
        ->assertSee('Sklep')
        ->assertSee('Kod błędu: '.$status)
        ->assertDontSee('Stack trace')
        ->assertDontSee('NotFoundHttpException')
        ->assertDontSee('AccessDeniedHttpException')
        ->assertDontSee('MethodNotAllowedHttpException')
        ->assertDontSee('TokenMismatchException')
        ->assertDontSee('TooManyRequestsHttpException')
        ->assertDontSee('RuntimeException')
        ->assertDontSee('Illuminate\\')
        ->assertDontSee('Symfony\\')
        ->assertDontSee('vendor/laravel');
}

it('renders public 4xx error pages with Polish headings, navigation, noindex and no technical details', function () {
    config()->set('app.debug', false);

    $response404 = $this->get('/nieistniejaca-strona-err1');
    assertSafeErrorPage($response404, 404, 'Nie znaleziono strony', route('home'));
    $response404->assertSee('class="site-header"', false)
        ->assertSee('class="site-footer"', false)
        ->assertSee('action="'.route('catalog.search').'"', false)
        ->assertSee('name="q"', false)
        ->assertSee('href="'.route('shop.index').'"', false);

    $response405 = $this->delete('/doradca', [], ['Referer' => url('/sklep')]);
    assertSafeErrorPage($response405, 405, 'Nie można wykonać tej akcji', route('home'));
    $response405->assertSee('class="site-header"', false)
        ->assertSee('class="site-footer"', false)
        ->assertSee('href="/sklep"', false)
        ->assertSee('Wróć');

    $foreignReferer = $this->delete('/doradca', [], ['Referer' => 'https://evil.example/atak']);
    $foreignReferer->assertStatus(405)
        ->assertDontSee('evil.example');

    Route::get('/_test-error-410', fn () => abort(410))->middleware('web');
    $response410 = $this->get('/_test-error-410');
    assertSafeErrorPage($response410, 410, 'Ta oferta nie jest już dostępna', route('home'));
    $response410->assertSee('class="site-header"', false)
        ->assertSee('class="site-footer"', false)
        ->assertSee('href="'.route('shop.index').'"', false)
        ->assertSee('Oferta została zakończona lub wycofana przez sklep.');

    Route::get('/_test-error-429', fn () => abort(429))->middleware('web');
    $response429 = $this->get('/_test-error-429');
    assertSafeErrorPage($response429, 429, 'Zbyt wiele prób', route('home'));
    $response429->assertSee('Odczekaj chwilę i spróbuj ponownie.')
        ->assertSee('class="site-header"', false)
        ->assertSee('class="site-footer"', false);

    $previousEnv = app()->environment();
    app()->detectEnvironment(fn () => 'staging');
    try {
        $response419 = $this->post('/logowanie', [
            'email' => 'uzytkownik@example.test',
            'password' => 'sekret',
        ]);
    } finally {
        app()->detectEnvironment(fn () => $previousEnv);
    }
    assertSafeErrorPage($response419, 419, 'Sesja wygasła', route('home'));
    $response419->assertSee('odśwież stronę i spróbuj ponownie.')
        ->assertSee('class="site-header"', false)
        ->assertSee('class="site-footer"', false)
        ->assertSee('href="'.route('shop.index').'"', false);

    $verification = $this->get('/weryfikacja/1/niepoprawny-hash');
    assertSafeErrorPage($verification, 403, 'Link do weryfikacji jest nieważny', route('home'));
    $verification->assertSee('Poproś o nowy link')
        ->assertSee('href="'.route('verification.notice').'"', false)
        ->assertDontSee('InvalidSignatureException');

    shopSetting(SettingKey::GuidedAdvisorForTank, false);
    $response403 = $this->actingAs(aquarist())->get('/doradca/kreator');
    assertSafeErrorPage($response403, 403, 'Brak dostępu', route('home'));
    $response403->assertSee('class="site-header"', false)
        ->assertSee('class="site-footer"', false)
        ->assertSee('href="'.route('shop.index').'"', false)
        ->assertSee('href="'.route('page', 'kontakt').'"', false);
});

it('renders standalone 500 and 503 error pages without database queries, stack trace or required Vite manifest', function () {
    config()->set('app.debug', false);

    $tracking = false;
    $queriesDuringError = 0;

    DB::listen(function () use (&$tracking, &$queriesDuringError): void {
        if ($tracking) {
            $queriesDuringError++;
        }
    });

    Route::get('/_test-error-500', function () use (&$tracking): never {
        $tracking = true;

        throw new RuntimeException('Sekretny komunikat awarii bazy');
    })->middleware('web');

    $response500 = $this->get('/_test-error-500');
    $tracking = false;

    assertSafeErrorPage($response500, 500, 'Wystąpił błąd', '/');
    $response500->assertSee('href="/sklep"', false)
        ->assertSee('Spróbuj ponownie')
        ->assertDontSee('Sekretny komunikat awarii bazy')
        ->assertDontSee('header-search');

    expect($queriesDuringError)->toBe(0);

    Route::get('/_test-error-503', function () use (&$tracking): never {
        $tracking = true;

        abort(503);
    })->middleware('web');

    Vite::useHotFile(storage_path('framework/testing/missing-hot-err1'));
    Vite::useBuildDirectory('missing-vite-build-err1');

    try {
        $response503 = $this->get('/_test-error-503');
    } finally {
        $tracking = false;
        Vite::useHotFile(public_path('/hot'));
        Vite::useBuildDirectory('build');
    }

    assertSafeErrorPage($response503, 503, 'Trwają prace techniczne', '/');
    $response503->assertSee('href="/sklep"', false)
        ->assertSee('Serwis jest chwilowo niedostępny z powodu prac technicznych.')
        ->assertSee('<style>', false)
        ->assertDontSee('header-search');

    expect($queriesDuringError)->toBe(0);
});
