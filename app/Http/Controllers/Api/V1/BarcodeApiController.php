<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Contracts\Compatibility;
use App\Domain\Advisor\Engine\Compatibility\StockLine;
use App\Domain\Advisor\Engine\GuideArea;
use App\Domain\Advisor\Engine\WaterHints\ContraindicationGuard;
use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Livestock;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\EanNumber;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobileSupplyPayload;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

class BarcodeApiController
{
    public function show(
        Request $request,
        string $code,
        Settings $settings,
        ResolveAccess $resolveAccess,
        StructuredSpecs $structuredSpecs,
        Catalog $catalog,
        PublicOffers $publicOffers,
        Access $aquariumAccess,
        Compatibility $compatibility,
        ContraindicationGuard $contraindications,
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

        $auth = $this->resolveOptionalAuth($request, $config, $resolveAccess, $baseHeaders);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        [$user, $token] = $auth;

        $limit = max(1, (int) ($config['requests_per_minute'] ?? 120));
        $rateKey = $token instanceof PersonalAccessToken
            ? 'mobile-api:token:'.(int) $token->getKey()
            : 'mobile-api:barcode:ip:'.hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));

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

        $offerDecision = $resolveAccess->handle($user, Feature::PublicOffers);
        if (! $offerDecision->allowed) {
            return ApiError::response(
                $request,
                403,
                $offerDecision->reason,
                $offerDecision->message ?? 'Brak uprawnień do odczytu produktów.',
                headers: $responseHeaders,
            );
        }

        $clean = trim($code);
        $isEan13 = EanNumber::isValidEan13($clean);
        $isUpcA = ! $isEan13 && EanNumber::isValidUpcA($clean);

        if (! $isEan13 && ! $isUpcA) {
            $message = 'Podaj poprawny kod kreskowy EAN-13 (13 cyfr) lub UPC-A (12 cyfr) z prawidłową cyfrą kontrolną.';

            return ApiError::response(
                $request,
                422,
                'validation_failed',
                $message,
                details: ['code' => [$message]],
                headers: $responseHeaders,
            );
        }

        $format = $isEan13 ? 'EAN-13' : 'UPC-A';
        $matched = $this->findVerifiedRecord($clean, $structuredSpecs, $catalog);

        if ($matched === null) {
            return ApiError::response(
                $request,
                404,
                'barcode_not_found',
                'Nie znamy tego kodu.',
                details: [
                    'code' => $clean,
                    'format' => $format,
                    'manual_entry_allowed' => true,
                ],
                headers: $responseHeaders,
            );
        }

        [$spec, $entry] = $matched;
        $batchId = $catalog->activeBatchId();

        $contraindicationWarning = null;
        $tankIdRaw = $request->query('tank_id');
        if ($user instanceof User && $tankIdRaw !== null && $tankIdRaw !== '') {
            /** @var array{tank_id: int|string} $validatedTank */
            $validatedTank = $request->validate([
                'tank_id' => ['integer', 'min:1'],
            ], [
                'tank_id.integer' => 'Parametr „tank_id” musi być liczbą całkowitą.',
                'tank_id.min' => 'Parametr „tank_id” musi być liczbą dodatnią.',
            ]);

            try {
                $tank = $aquariumAccess->tank($user, (int) $validatedTank['tank_id'], Feature::TankView);
            } catch (AuthorizationException $e) {
                return MobileAquariumPayload::denyAccess(
                    $request,
                    $resolveAccess,
                    $user,
                    Feature::TankView,
                    fallbackMessage: $e->getMessage(),
                );
            }

            $contraindicationWarning = $this->contraindicationWarningForTank(
                $tank,
                $spec,
                $batchId,
                $catalog,
                $compatibility,
                $contraindications,
            );
        }

        $cityQuery = $request->query('city');
        $city = is_string($cityQuery) && trim($cityQuery) !== ''
            ? trim($cityQuery)
            : $user?->city;

        $rawOffers = $this->offersForBarcode($clean, $entry, $publicOffers);
        $deliveryOffers = MobileSupplyPayload::deliveryOffers($rawOffers, $city, $entry->name);
        $thumbnails = $catalog->thumbnails($entry->area, [$entry->id], $batchId);
        $canSaveSupply = $user instanceof User
            && $entry->area === Area::Care
            && $resolveAccess->handle($user, Feature::TankSupplies)->allowed;

        return new JsonResponse([
            'data' => MobileSupplyPayload::barcode(
                code: $clean,
                format: $format,
                entry: $entry,
                spec: $spec,
                batchId: $batchId,
                thumbnailUrl: $thumbnails[$entry->id] ?? null,
                offers: $deliveryOffers,
                canSaveSupply: $canSaveSupply,
                contraindicationWarning: $contraindicationWarning,
            ),
        ], 200, $responseHeaders);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string|int>  $baseHeaders
     * @return array{User|null, PersonalAccessToken|null}|JsonResponse
     */
    private function resolveOptionalAuth(
        Request $request,
        array $config,
        ResolveAccess $resolveAccess,
        array $baseHeaders,
    ): array|JsonResponse {
        $bearer = $request->bearerToken();
        if (! is_string($bearer) || trim($bearer) === '') {
            return [null, null];
        }

        $token = PersonalAccessToken::findToken(trim($bearer));
        $user = $token instanceof PersonalAccessToken ? $token->tokenable : null;

        if (
            ! $token instanceof PersonalAccessToken
            || ! $user instanceof User
            || ! MobileTokenPolicy::isMobileToken($token)
        ) {
            return ApiError::response(
                $request,
                401,
                'unauthenticated',
                'Wymagany jest ważny token aplikacji mobilnej.',
                headers: $baseHeaders,
            );
        }

        $now = now();
        if (MobileTokenPolicy::isExpired($token, $config, $now)) {
            $token->delete();

            return ApiError::response(
                $request,
                401,
                'token_expired',
                'Sesja urządzenia wygasła. Zaloguj się ponownie.',
                headers: $baseHeaders,
            );
        }

        $loginDecision = $resolveAccess->handle($user, Feature::Login);
        if (! $loginDecision->allowed) {
            return ApiError::response(
                $request,
                403,
                'account_suspended',
                $loginDecision->message ?? 'Konto jest zawieszone. Skontaktuj się z administratorem.',
                headers: $baseHeaders,
            );
        }

        $lastUsedAt = $token->last_used_at instanceof DateTimeInterface
            ? Carbon::instance($token->last_used_at)
            : null;
        if ($lastUsedAt === null || $lastUsedAt->lte($now->copy()->subSeconds(60))) {
            $token->forceFill(['last_used_at' => $now])->save();
        }

        return [$user, $token];
    }

    /** @return array{StructuredSpec, CatalogEntry}|null */
    private function findVerifiedRecord(
        string $code,
        StructuredSpecs $structuredSpecs,
        Catalog $catalog,
    ): ?array {
        foreach ($structuredSpecs->findByEan($code) as $spec) {
            $entry = $catalog->find($spec->area, $spec->id);
            if ($entry instanceof CatalogEntry) {
                return [$spec, $entry];
            }
        }

        return null;
    }

    /** @return list<PublicOffer> */
    private function offersForBarcode(string $code, CatalogEntry $entry, PublicOffers $publicOffers): array
    {
        /** @var array<int, PublicOffer> $byId */
        $byId = [];
        foreach (MobileSupplyPayload::eanCandidates($code) as $candidate) {
            foreach ($publicOffers->forEan($candidate) as $offer) {
                $byId[$offer->id] = $offer;
            }
        }

        if ($byId !== []) {
            return array_values($byId);
        }

        return $publicOffers->forRecords($entry->area, [$entry->id])[$entry->id] ?? [];
    }

    private function contraindicationWarningForTank(
        Tank $tank,
        StructuredSpec $spec,
        ?int $batchId,
        Catalog $catalog,
        Compatibility $compatibility,
        ContraindicationGuard $contraindications,
    ): ?string {
        $items = $spec->contraindications();
        if ($items === []) {
            return null;
        }

        $livestock = $tank->livestock()->orderBy('id')->get();
        /** @var list<StockLine> $stock */
        $stock = $livestock
            ->filter(static fn (Livestock $row): bool => $row->area === Area::Fauna)
            ->map(static fn (Livestock $row): StockLine => new StockLine(GuideArea::Fauna, $row->catalog_id, $row->quantity))
            ->values()
            ->all();
        /** @var list<string> $floraIds */
        $floraIds = $livestock
            ->filter(static fn (Livestock $row): bool => $row->area === Area::Flora)
            ->map(static fn (Livestock $row): string => $row->catalog_id)
            ->values()
            ->all();

        [$fauna, $unknownFauna] = $compatibility->waterRequirements($stock, $batchId);
        $hasFlora = $floraIds !== [];
        $knownFlora = $batchId !== null && $hasFlora ? $catalog->labels(Area::Flora, $floraIds) : [];
        $unknownFlora = count(array_filter($floraIds, static fn (string $id): bool => ! isset($knownFlora[$id])));

        return $contraindications->blockReason($items, $fauna, $unknownFauna, $hasFlora, $unknownFlora);
    }
}
