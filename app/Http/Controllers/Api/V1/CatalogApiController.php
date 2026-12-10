<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileSupplyPayload;
use App\View\CatalogDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Odczyt rekordu katalogu w API v1: wyłącznie publiczne zdjęcia (z licencją) i zweryfikowane specyfikacje. */
class CatalogApiController
{
    public function show(
        Request $request,
        string $area,
        string $id,
        Settings $settings,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
    ): JsonResponse {
        $config = MobileApiContext::config($settings);
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');
        $baseHeaders = ['X-Min-App-Version' => $minAppVersion];

        if (! (bool) ($config['enabled'] ?? true)) {
            return ApiError::response(
                $request,
                503,
                'api_disabled',
                'API aplikacji mobilnej jest chwilowo wyłączone.',
                headers: $baseHeaders,
            );
        }

        $limit = max(1, (int) ($config['requests_per_minute'] ?? 120));
        $rateKey = 'mobile-api:catalog:ip:'.hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));

        if (RateLimiter::tooManyAttempts($rateKey, $limit)) {
            $retryAfter = max(1, RateLimiter::availableIn($rateKey));

            return ApiError::response(
                $request,
                429,
                'rate_limit_exceeded',
                'Przekroczono limit zapytań API. Spróbuj ponownie później.',
                headers: [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $limit,
                    'X-RateLimit-Remaining' => '0',
                    'X-Min-App-Version' => $minAppVersion,
                ],
            );
        }

        RateLimiter::hit($rateKey, 60);
        $remaining = RateLimiter::remaining($rateKey, $limit);
        $responseHeaders = MobileApiContext::headers($request, $minAppVersion, [
            'X-RateLimit-Limit' => (string) $limit,
            'X-RateLimit-Remaining' => (string) $remaining,
        ]);

        $areaEnum = Area::tryFrom($area);
        $entry = $areaEnum !== null ? $catalog->find($areaEnum, $id) : null;
        if ($areaEnum === null || $entry === null) {
            return ApiError::response(
                $request,
                404,
                'not_found',
                'Nie znaleziono rekordu katalogu.',
                headers: $responseHeaders,
            );
        }

        $batchId = $catalog->activeBatchId();
        $spec = $structuredSpecs->find($areaEnum, $entry->id);

        return new JsonResponse([
            'data' => [
                'area' => $entry->area->value,
                'catalog_id' => $entry->id,
                'name' => $entry->name,
                'name_latin' => $entry->nameLatin,
                'photos' => $entry->photos,
                'specs' => self::formatSpecs($areaEnum, $spec, $batchId),
            ],
        ], 200, $responseHeaders);
    }

    /** @return array<string, mixed> */
    private static function formatSpecs(Area $area, ?StructuredSpec $spec, ?int $batchId): array
    {
        if ($area === Area::Fauna) {
            return [
                'verified' => $spec !== null,
                'litraz_min' => $spec?->minLiters(),
                'wielkosc_cm' => $spec?->adultSizeCm(),
                'grupa_min' => $spec?->minGroup(),
                'dieta' => $spec?->diet(),
                'dieta_label' => $spec?->dietLabel() ?? 'brak danych',
                'display' => [
                    'litraz_min' => CatalogDetails::formatLiters($spec?->minLiters()),
                    'wielkosc_cm' => CatalogDetails::formatCentimeters($spec?->adultSizeCm()),
                    'grupa_min' => CatalogDetails::formatGroup($spec?->minGroup()),
                    'dieta' => $spec?->dietLabel() ?? 'brak danych',
                ],
                'ranges' => [
                    'ph' => $spec?->range('ph'),
                    'temp_c' => $spec?->range('temp_c'),
                    'kh' => $spec?->range('kh'),
                    'gh' => $spec?->range('gh'),
                    'no3' => $spec?->range('no3'),
                    'po4' => $spec?->range('po4'),
                ],
                'evidence' => $spec !== null ? MobileSupplyPayload::specEvidence($spec, $batchId) : null,
            ];
        }

        return [
            'verified' => $spec !== null,
            'ean' => $spec?->ean,
            'attributes' => $spec !== null ? $spec->attributes : [],
            'evidence' => $spec !== null ? MobileSupplyPayload::specEvidence($spec, $batchId) : null,
        ];
    }
}
