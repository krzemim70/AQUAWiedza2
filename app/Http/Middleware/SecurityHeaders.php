<?php

namespace App\Http\Middleware;

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    private const CSP_HOST_PATTERN = '/^(https:\/\/)?(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)+$/i';

    public function __construct(
        private ?ConsentState $consentState = null,
        private ?Settings $settings = null,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is('api', 'api/*')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
            $response->headers->set('X-Frame-Options', 'DENY');
            $this->applyHsts($request, $response);

            return $response;
        }

        $cspHeader = (bool) config('security.csp.enforce', false)
            ? 'Content-Security-Policy'
            : 'Content-Security-Policy-Report-Only';

        $response->headers->add([
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=()',
            $cspHeader => $this->cspPolicy($request, $response),
        ]);

        // Serwis nieindeksowany (staging) albo panel: nagłówek obejmuje też zasoby i strony bez układu.
        if (! config('seo.indexable') || $request->is('admin*', 'panel-sklepu*')) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        if ($this->isPrivate($request)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        $this->applyHsts($request, $response);

        return $response;
    }

    private function applyHsts(Request $request, Response $response): void
    {
        if ($request->isSecure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
    }

    private function cspPolicy(Request $request, Response $response): string
    {
        $extras = $this->externalCspHosts($request, $response);

        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
            $this->directive("script-src 'self' 'unsafe-inline' 'unsafe-eval'", $extras['script']),
            "style-src 'self' 'unsafe-inline'",
            $this->directive("img-src 'self' data: blob:", $extras['img']),
            "font-src 'self' data:",
            $this->directive("connect-src 'self'", $extras['connect']),
            "worker-src 'self' blob:",
        ];

        if ($extras['frame'] !== []) {
            $directives[] = $this->directive("frame-src 'self'", $extras['frame']);
        }

        $reportUri = config('security.csp.report_uri');

        if (is_string($reportUri) && trim($reportUri) !== '') {
            $directives[] = 'report-uri '.trim($reportUri);
        }

        return implode('; ', $directives);
    }

    /** @param  list<string>  $hosts */
    private function directive(string $base, array $hosts): string
    {
        return $hosts === [] ? $base : $base.' '.implode(' ', $hosts);
    }

    /** @return array{script: list<string>, frame: list<string>, img: list<string>, connect: list<string>} */
    private function externalCspHosts(Request $request, Response $response): array
    {
        $empty = ['script' => [], 'frame' => [], 'img' => [], 'connect' => []];

        if ($response->getStatusCode() >= 500 || $this->isExternalCspBlocked($request)) {
            return $empty;
        }

        $consentState = $this->consentState ?? app(ConsentState::class);
        if (! $consentState->allowsMarketing($request)) {
            return $empty;
        }

        $settings = $this->settings ?? app(Settings::class);
        $policy = $settings->get(SettingKey::AdSlotsPolicy);
        if (! is_array($policy) || ! ($policy['enabled'] ?? false) || ! ($policy['external_enabled'] ?? false)) {
            return $empty;
        }

        $hosts = $policy['csp_hosts'] ?? null;
        if (! is_array($hosts)) {
            return $empty;
        }

        return [
            'script' => $this->sanitizeHosts($hosts['script'] ?? null),
            'frame' => $this->sanitizeHosts($hosts['frame'] ?? null),
            'img' => $this->sanitizeHosts($hosts['img'] ?? null),
            'connect' => $this->sanitizeHosts($hosts['connect'] ?? null),
        ];
    }

    /** @return list<string> */
    private function sanitizeHosts(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $host = trim($entry);
            if ($host !== '' && preg_match(self::CSP_HOST_PATTERN, $host) === 1) {
                $clean[] = $host;
            }
        }

        return array_values(array_unique($clean));
    }

    private function isExternalCspBlocked(Request $request): bool
    {
        $rawPaths = config('security.csp.no_external_paths', []);
        if (! is_array($rawPaths)) {
            return true;
        }

        $patterns = array_values(array_filter($rawPaths, is_string(...)));

        return $patterns !== [] && $request->is(...$patterns);
    }

    private function isPrivate(Request $request): bool
    {
        if ($request->is('offline')) {
            return false;
        }

        return $request->user() !== null
            || $request->is(
                'moje-konto', 'moje-konto/*',
                'moje-akwarium', 'moje-akwarium/*',
                'koszyk', 'koszyk/*',
                'zamowienia', 'zamowienia/*',
                'zgody', 'zgody/*',
                'admin', 'admin/*',
                'panel-sklepu', 'panel-sklepu/*',
                'doradca/moj-zbiornik', 'doradca/moj-zbiornik/*',
                'doradca/kreator', 'doradca/kreator/*',
            );
    }
}
