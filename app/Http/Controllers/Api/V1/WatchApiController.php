<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\ListRecordWatches;
use App\Domain\Shops\Actions\UnwatchRecord;
use App\Domain\Shops\Actions\WatchRecord;
use App\Domain\Shops\Models\RecordWatch;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobileShopPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WatchApiController
{
    public function index(
        Request $request,
        ListRecordWatches $listWatches,
        ResolveAccess $resolveAccess,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::RecordWatch)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::RecordWatch);
        }

        $page = 1;
        $rawPage = $request->query('page');
        if ($rawPage !== null && $rawPage !== '') {
            /** @var array{page: int|string} $validated */
            $validated = $request->validate([
                'page' => ['integer', 'min:1'],
            ], [
                'page.integer' => 'Parametr „page” musi być liczbą całkowitą.',
                'page.min' => 'Parametr „page” musi być liczbą dodatnią.',
            ]);
            $page = (int) $validated['page'];
        }

        $paginator = $listWatches->handle($user->id, $page);
        $items = [];
        foreach ($paginator->items() as $row) {
            $items[] = MobileShopPayload::watch($row['watch'], $row['name']);
        }

        /** @var array<string, mixed> $watchConfig */
        $watchConfig = (array) $settings->get(SettingKey::ShopWatch);
        $limit = (int) ($watchConfig[$user->tier()->value] ?? 0);
        $pendingCount = RecordWatch::where('user_id', $user->id)->pending()->count();

        return new JsonResponse([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'pending_count' => $pendingCount,
                'limit' => $limit,
                'can_add' => $pendingCount < $limit,
            ],
        ]);
    }

    public function store(
        Request $request,
        WatchRecord $watchRecord,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{area: string, legacy_id?: string|null, catalog_id?: string|null, id?: string|null} $validated */
        $validated = $request->validate([
            'area' => ['required', 'string', Rule::enum(Area::class)],
            'legacy_id' => ['required_without_all:catalog_id,id', 'nullable', 'string', 'max:64'],
            'catalog_id' => ['nullable', 'string', 'max:64'],
            'id' => ['nullable', 'string', 'max:64'],
        ], [
            'area.required' => 'Wybierz obszar katalogu.',
            'area.enum' => 'Wybierz poprawny obszar katalogu.',
            'legacy_id.required_without_all' => 'Podaj identyfikator rekordu katalogu.',
        ]);

        $area = Area::from($validated['area']);
        $legacyId = trim((string) ($validated['legacy_id'] ?? $validated['catalog_id'] ?? $validated['id'] ?? ''));
        $existedBefore = RecordWatch::where('user_id', $user->id)
            ->where('area', $area)
            ->where('legacy_id', $legacyId)
            ->pending()
            ->exists();

        try {
            $watchRecord->handle($user, $area, $legacyId);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::RecordWatch,
                fallbackMessage: $e->getMessage(),
            );
        }

        $watch = RecordWatch::where('user_id', $user->id)
            ->where('area', $area)
            ->where('legacy_id', $legacyId)
            ->firstOrFail();
        $name = $catalog->labels($area, [$legacyId])[$legacyId] ?? null;

        return new JsonResponse([
            'data' => MobileShopPayload::watch($watch, $name),
        ], $existedBefore ? 200 : 201);
    }

    public function destroy(
        Request $request,
        int $watch,
        UnwatchRecord $unwatchRecord,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::RecordWatch)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::RecordWatch);
        }

        if (! $unwatchRecord->handle($watch, $user->id)) {
            return ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanej obserwacji.');
        }

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    public function destroyByRecord(
        Request $request,
        string $area,
        string $id,
        UnwatchRecord $unwatchRecord,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::RecordWatch)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::RecordWatch);
        }

        $areaEnum = Area::tryFrom($area);
        if ($areaEnum === null || ! $unwatchRecord->byRecord($user->id, $areaEnum, $id)) {
            return ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanej obserwacji.');
        }

        return new JsonResponse(['data' => ['deleted' => true]]);
    }
}
