<?php

namespace App\Http\Middleware;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\ShopApiIdempotencyKey;
use App\Http\Api\ApiError;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Egzekwuje nagłówek `Idempotency-Key` (8..64 drukowalnych znaków ASCII) na mutacjach `POST` API sklepu:
 * - brak/błędny nagłówek → HTTP 400 (`missing_idempotency_key`),
 * - powtórzenie z tym samym ciałem → zwrot zapisanej odpowiedzi z nagłówkiem `Idempotency-Replayed: true`,
 * - powtórzenie z innym ciałem → HTTP 409 (`idempotency_key_payload_mismatch`),
 * - równoległe przetwarzanie → HTTP 409 (`idempotency_key_in_progress`),
 * - wyjątek/5xx zwalnia rezerwację `processing`, umożliwiając bezpieczne ponowienie.
 */
class RequireApiIdempotency
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || preg_match('/^[\x21-\x7E]{8,64}$/', $key) !== 1) {
            throw new ShopApiException(
                400,
                'missing_idempotency_key',
                'Wymagany jest poprawny nagłówek Idempotency-Key (od 8 do 64 drukowalnych znaków ASCII).',
            );
        }

        $shop = ShopApiContext::shop($request);
        $endpoint = mb_substr($request->method().' /'.ltrim($request->path(), '/'), 0, 120);
        $requestHash = hash('sha256', $endpoint."\n".$request->getContent());

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ShopIntegrationApi);
        $ttlHours = max(1, (int) ($config['idempotency_ttl_hours'] ?? 24));

        $record = $this->reserveKey($shop->id, $endpoint, $key, $requestHash, $ttlHours);
        if ($record instanceof JsonResponse) {
            return $record;
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            if ($e instanceof ShopApiException && $e->status < 500) {
                $rendered = ApiError::response($request, $e->status, $e->errorCode, $e->getMessage(), $e->details, $e->headers);
                $this->complete($record, $rendered);

                return $rendered;
            }

            ShopApiIdempotencyKey::whereKey($record->id)
                ->where('state', ShopApiIdempotencyKey::STATE_PROCESSING)
                ->delete();

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            ShopApiIdempotencyKey::whereKey($record->id)
                ->where('state', ShopApiIdempotencyKey::STATE_PROCESSING)
                ->delete();

            return $response;
        }

        $this->complete($record, $response);

        return $response;
    }

    private function reserveKey(
        int $shopId,
        string $endpoint,
        string $key,
        string $requestHash,
        int $ttlHours,
    ): ShopApiIdempotencyKey|JsonResponse {
        $now = now();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return ShopApiIdempotencyKey::create([
                    'shop_id' => $shopId,
                    'endpoint' => $endpoint,
                    'idempotency_key' => $key,
                    'request_hash' => $requestHash,
                    'state' => ShopApiIdempotencyKey::STATE_PROCESSING,
                    'created_at' => $now,
                    'expires_at' => $now->copy()->addHours($ttlHours),
                ]);
            } catch (QueryException) {
                $existing = ShopApiIdempotencyKey::query()
                    ->where('shop_id', $shopId)
                    ->where('endpoint', $endpoint)
                    ->where('idempotency_key', $key)
                    ->first();

                if ($existing === null) {
                    continue;
                }

                if ($existing->expires_at->isPast()) {
                    ShopApiIdempotencyKey::whereKey($existing->id)->delete();

                    continue;
                }

                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new ShopApiException(
                        409,
                        'idempotency_key_payload_mismatch',
                        'Ten klucz Idempotency-Key został już użyty dla innego ładunku żądania.',
                    );
                }

                if ($existing->state === ShopApiIdempotencyKey::STATE_PROCESSING) {
                    throw new ShopApiException(
                        409,
                        'idempotency_key_in_progress',
                        'Żądanie z tym kluczem Idempotency-Key jest obecnie przetwarzane.',
                    );
                }

                return new JsonResponse(
                    $existing->response_body ?? [],
                    $existing->response_status ?? 200,
                    ['Idempotency-Replayed' => 'true'],
                );
            }
        }

        throw new ShopApiException(
            409,
            'idempotency_key_in_progress',
            'Nie udało się zarezerwować klucza Idempotency-Key. Spróbuj ponownie.',
        );
    }

    private function complete(ShopApiIdempotencyKey $record, Response $response): void
    {
        $content = $response->getContent();
        $decoded = is_string($content) && $content !== '' ? json_decode($content, true) : null;

        $record->forceFill([
            'state' => ShopApiIdempotencyKey::STATE_COMPLETED,
            'response_status' => $response->getStatusCode(),
            'response_body' => is_array($decoded) ? $decoded : null,
        ])->save();
    }
}
