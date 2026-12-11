<?php

use App\Exceptions\Handler;
use App\Http\Middleware\EnsureMobileApiToken;
use App\Http\Middleware\EnsureShopApiToken;
use App\Http\Middleware\LimitApiPayloadSize;
use App\Http\Middleware\LimitMobileApiRate;
use App\Http\Middleware\LimitShopApiRate;
use App\Http\Middleware\RedirectLegacyUrls;
use App\Http\Middleware\RequireAccess;
use App\Http\Middleware\RequireActiveSession;
use App\Http\Middleware\RequireApiIdempotency;
use App\Http\Middleware\RequireConsents;
use App\Http\Middleware\RequireShopApiAbility;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrackRecentView;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Adresy zaufanych proxy pochodzą z config/trustedproxy.php (TRUSTED_PROXIES); puste = brak zaufanych proxy.
        $middleware->trustProxies(
            at: null,
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
        $middleware->insertAfter(TrustProxies::class, [
            SecurityHeaders::class,
            RedirectLegacyUrls::class,
        ]);
        $middleware->authenticateSessions();
        $middleware->web(append: [RequireActiveSession::class, TrackRecentView::class]);
        $middleware->alias([
            'access' => RequireAccess::class,
            'consents' => RequireConsents::class,
            'shop.api.token' => EnsureShopApiToken::class,
            'shop.api.ability' => RequireShopApiAbility::class,
            'shop.api.rate' => LimitShopApiRate::class,
            'shop.api.payload' => LimitApiPayloadSize::class,
            'shop.api.idempotency' => RequireApiIdempotency::class,
            'mobile.api.token' => EnsureMobileApiToken::class,
            'mobile.api.rate' => LimitMobileApiRate::class,
            'mobile.api.payload' => LimitApiPayloadSize::class,
        ]);
        // Apple oddaje użytkownika metodą POST z innej domeny; ochronę zapewnia nonce w zaszyfrowanym ciasteczku.
        $middleware->validateCsrfTokens(except: ['webhooki/platnosci/*', 'csp-raport', 'logowanie/apple/powrot']);
        $middleware->encryptCookies(except: ['socialite_apple_nonce']);
        $middleware->redirectUsersTo(fn (Request $request) => $request->user()?->homePath() ?? '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['token', 'form_token', 'data.password']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->withSingletons([ExceptionHandler::class => Handler::class])
    ->create();
