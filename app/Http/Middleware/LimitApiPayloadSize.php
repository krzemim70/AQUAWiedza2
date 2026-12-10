<?php

namespace App\Http\Middleware;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ShopApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Egzekwuje maksymalny rozmiar ładunku (`max_payload_bytes`) i poprawność składniową JSON dla mutacji API. */
class LimitApiPayloadSize
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next, string $scope = 'shop'): Response
    {
        if ($scope === 'mobile') {
            /** @var array<string, mixed> $config */
            $config = $this->settings->get(SettingKey::MobileApi);
            $maxBytes = max(1024, (int) ($config['max_payload_bytes'] ?? 65536));
            $headers = ['X-Min-App-Version' => (string) ($config['min_app_version'] ?? '1.0.0')];
        } else {
            /** @var array<string, mixed> $config */
            $config = $this->settings->get(SettingKey::ShopIntegrationApi);
            $maxBytes = max(16384, (int) ($config['max_payload_bytes'] ?? 1048576));
            $headers = [];
        }

        $contentLength = $request->header('Content-Length');
        if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
            throw new ShopApiException(
                413,
                'payload_too_large',
                "Rozmiar ciała żądania przekracza maksymalny limit {$maxBytes} bajtów.",
                headers: $headers,
            );
        }

        $rawBody = $request->getContent();
        if (strlen($rawBody) > $maxBytes) {
            throw new ShopApiException(
                413,
                'payload_too_large',
                "Rozmiar ciała żądania przekracza maksymalny limit {$maxBytes} bajtów.",
                headers: $headers,
            );
        }

        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) && trim($rawBody) !== '') {
            json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new ShopApiException(
                    400,
                    'malformed_json',
                    'Treść żądania nie jest poprawnym obiektem JSON.',
                    headers: $headers,
                );
            }
        }

        return $next($request);
    }
}
