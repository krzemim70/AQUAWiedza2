<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\BuildPlanReport;
use App\Domain\Aquarium\Actions\BuildShoppingList;
use App\Domain\Aquarium\Actions\ChangePlanItem;
use App\Domain\Aquarium\Actions\ConvertPlanToTank;
use App\Domain\Aquarium\Actions\CreatePlan;
use App\Domain\Aquarium\Actions\DeletePlan;
use App\Domain\Aquarium\Actions\SimulatePlanStock;
use App\Domain\Aquarium\Actions\UpdatePlan;
use App\Domain\Aquarium\Data\PlanData;
use App\Domain\Aquarium\Exceptions\CreatorPlanConflict;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobilePlanPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanApiController
{
    public function index(
        Request $request,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $aquariumAccess->authorize($user, Feature::TankPlan);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        $plans = TankPlan::ownedBy($user)->withCount('items')->orderBy('id')->get();
        /** @var array<string, int|null> $limits */
        $limits = $settings->get(SettingKey::PlanLimit);
        $draftCount = $plans->where('state', TankPlan::DRAFT)->count();
        $planLimit = $limits[$user->tier()->value] ?? null;

        return new JsonResponse([
            'data' => $plans
                ->map(static fn (TankPlan $plan): array => MobilePlanPayload::planSummary($plan))
                ->values()
                ->all(),
            'meta' => [
                'draft_count' => $draftCount,
                'plan_limit' => $planLimit,
                'can_create' => $planLimit === null || $draftCount < $planLimit,
            ],
        ]);
    }

    public function store(
        Request $request,
        CreatePlan $createPlan,
        BuildPlanReport $buildReport,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $payload = $request->all();
        $rawLiters = array_key_exists('liters', $payload)
            ? $payload['liters']
            : ($payload['volume_liters'] ?? null);

        $data = new PlanData(
            name: $this->stringInput($payload['name'] ?? null),
            type: $this->stringInput($payload['type'] ?? null),
            sizeBand: $this->stringInput($payload['size_band'] ?? null),
            liters: $this->nullableScalarInput($rawLiters),
            tempBand: $this->nullableStringInput($payload['temp_band'] ?? null),
            phBand: $this->nullableStringInput($payload['ph_band'] ?? null),
        );

        try {
            $plan = $createPlan->handle($user, $data);
        } catch (AuthorizationException $e) {
            $decision = $resolveAccess->handle($user, Feature::TankPlan);
            if (! $decision->allowed) {
                return MobileAquariumPayload::denyAccess(
                    $request,
                    $resolveAccess,
                    $user,
                    Feature::TankPlan,
                    fallbackMessage: $e->getMessage(),
                );
            }

            return ApiError::response($request, 403, 'plan_limit', $e->getMessage());
        }

        $report = $buildReport->handle($user, (int) $plan->id);

        return new JsonResponse([
            'data' => MobilePlanPayload::planDetail($plan, $report),
        ], 201);
    }

    public function show(
        Request $request,
        int $plan,
        Access $aquariumAccess,
        BuildPlanReport $buildReport,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $categoryRaw = $request->query('category');
        $category = is_string($categoryRaw) && trim($categoryRaw) !== '' ? trim($categoryRaw) : null;

        try {
            $model = $aquariumAccess->plan($user, $plan);
            $report = $buildReport->handle($user, $plan, $category);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => MobilePlanPayload::planDetail($model, $report),
        ]);
    }

    public function update(
        Request $request,
        int $plan,
        Access $aquariumAccess,
        UpdatePlan $updatePlan,
        BuildPlanReport $buildReport,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $existing = $aquariumAccess->plan($user, $plan);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        $payload = $request->all();
        $hasLiters = array_key_exists('liters', $payload) || array_key_exists('volume_liters', $payload);
        $rawLiters = array_key_exists('liters', $payload)
            ? $payload['liters']
            : ($payload['volume_liters'] ?? null);
        $litersInput = $hasLiters
            ? $this->nullableScalarInput($rawLiters)
            : ($existing->liters === null ? null : (string) $existing->liters);
        $hasNonEmptyLiters = $litersInput !== null && trim($litersInput) !== '';

        $sizeBand = match (true) {
            array_key_exists('size_band', $payload) => $this->stringInput($payload['size_band']),
            $hasLiters && $hasNonEmptyLiters => '',
            default => $existing->size_band->value,
        };

        $data = new PlanData(
            name: array_key_exists('name', $payload) ? $this->stringInput($payload['name']) : $existing->name,
            type: array_key_exists('type', $payload) ? $this->stringInput($payload['type']) : $existing->type->value,
            sizeBand: $sizeBand,
            liters: $litersInput,
            tempBand: array_key_exists('temp_band', $payload)
                ? $this->nullableStringInput($payload['temp_band'])
                : $existing->temp_band?->value,
            phBand: array_key_exists('ph_band', $payload)
                ? $this->nullableStringInput($payload['ph_band'])
                : $existing->ph_band?->value,
        );

        $expectedRevision = isset($payload['revision']) && is_string($payload['revision']) && trim($payload['revision']) !== ''
            ? trim($payload['revision'])
            : null;

        try {
            $updated = $updatePlan->handle($user, $plan, $data, $expectedRevision);
        } catch (CreatorPlanConflict) {
            return ApiError::response(
                $request,
                409,
                'conflict',
                'Plan został zmieniony w innym miejscu. Odśwież dane i spróbuj ponownie.',
            );
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        $report = $buildReport->handle($user, $plan);

        return new JsonResponse([
            'data' => MobilePlanPayload::planDetail($updated, $report),
        ]);
    }

    public function destroy(
        Request $request,
        int $plan,
        DeletePlan $deletePlan,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $deletePlan->handle($user, $plan);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    public function changeItem(
        Request $request,
        int $plan,
        ChangePlanItem $changePlanItem,
        Access $aquariumAccess,
        BuildPlanReport $buildReport,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{area: string, catalog_id: string, quantity: int|string} $validated */
        $validated = $request->validate([
            'area' => ['required', 'string', Rule::in([Area::Fauna->value, Area::Flora->value])],
            'catalog_id' => ['required', 'string', 'max:64'],
            'quantity' => ['required', 'integer', 'min:0'],
        ], [
            'area.required' => 'Wybierz obszar katalogu (fauna lub flora).',
            'area.in' => 'Dozwolone obszary pozycji planu to fauna i flora.',
            'catalog_id.required' => 'Podaj identyfikator gatunku z katalogu.',
            'quantity.required' => 'Podaj ilość sztuk (0 usuwa pozycję).',
        ]);

        try {
            $changePlanItem->handle(
                $user,
                $plan,
                Area::from($validated['area']),
                trim($validated['catalog_id']),
                (int) $validated['quantity'],
            );
            $model = $aquariumAccess->plan($user, $plan);
            $report = $buildReport->handle($user, $plan);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => MobilePlanPayload::planDetail($model, $report),
        ]);
    }

    public function simulate(
        Request $request,
        int $plan,
        SimulatePlanStock $simulatePlanStock,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $payload = $request->all();

        /** @var array{
         *     changes?: list<array{area: string, catalog_id: string, quantity: int|string}>|null,
         *     items?: list<array{area: string, catalog_id: string, quantity: int|string}>|null,
         *     type?: string|null,
         *     size_band?: string|null,
         *     liters?: int|string|null,
         *     temp_band?: string|null,
         *     ph_band?: string|null,
         *     co2_dosing?: bool|null,
         * } $validated
         */
        $validated = $request->validate([
            'changes' => ['nullable', 'array', 'max:50'],
            'changes.*.area' => ['required', 'string', Rule::in([Area::Fauna->value, Area::Flora->value])],
            'changes.*.catalog_id' => ['required', 'string', 'max:64'],
            'changes.*.quantity' => ['required', 'integer', 'min:0'],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.area' => ['required', 'string', Rule::in([Area::Fauna->value, Area::Flora->value])],
            'items.*.catalog_id' => ['required', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:0'],
            'type' => ['nullable', 'string', Rule::enum(TankType::class)],
            'size_band' => ['nullable', 'string', Rule::enum(TankBand::class)],
            'liters' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'temp_band' => ['nullable', 'string', Rule::enum(TemperatureBand::class)],
            'ph_band' => ['nullable', 'string', Rule::enum(PhBand::class)],
            'co2_dosing' => ['nullable', 'boolean'],
        ]);

        $changes = [];
        foreach ($validated['changes'] ?? [] as $row) {
            $changes[] = [
                'area' => Area::from($row['area']),
                'catalog_id' => trim($row['catalog_id']),
                'quantity' => (int) $row['quantity'],
            ];
        }

        $rawReplaceItems = $validated['items'] ?? null;
        $replaceItems = null;
        if (array_key_exists('items', $payload) && is_array($rawReplaceItems)) {
            $replaceItems = [];
            foreach ($rawReplaceItems as $row) {
                $replaceItems[] = [
                    'area' => Area::from($row['area']),
                    'catalog_id' => trim($row['catalog_id']),
                    'quantity' => (int) $row['quantity'],
                ];
            }
        }

        try {
            $report = $simulatePlanStock->handle(
                actor: $user,
                planId: $plan,
                changes: $changes,
                replaceItems: $replaceItems,
                type: isset($validated['type']) && $validated['type'] !== '' ? TankType::from($validated['type']) : null,
                sizeBand: isset($validated['size_band']) && $validated['size_band'] !== '' ? TankBand::from($validated['size_band']) : null,
                liters: isset($validated['liters']) ? (int) $validated['liters'] : null,
                hasTempBand: array_key_exists('temp_band', $payload),
                tempBand: isset($validated['temp_band']) && $validated['temp_band'] !== '' ? TemperatureBand::from($validated['temp_band']) : null,
                hasPhBand: array_key_exists('ph_band', $payload),
                phBand: isset($validated['ph_band']) && $validated['ph_band'] !== '' ? PhBand::from($validated['ph_band']) : null,
                co2Dosing: isset($validated['co2_dosing']) ? (bool) $validated['co2_dosing'] : null,
            );
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankPlan,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => MobilePlanPayload::simulation($report),
        ]);
    }

    public function shoppingList(
        Request $request,
        int $plan,
        BuildShoppingList $buildShoppingList,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $shopping = $buildShoppingList->handle($user, $plan);
        } catch (AuthorizationException $e) {
            $planDecision = $resolveAccess->handle($user, Feature::TankPlan);
            $feature = $planDecision->allowed ? Feature::PublicOffers : Feature::TankPlan;

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                $feature,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => MobilePlanPayload::shoppingList($shopping),
        ]);
    }

    public function convert(
        Request $request,
        int $plan,
        ConvertPlanToTank $convertPlan,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $tank = $convertPlan->handle($user, $plan);
        } catch (AuthorizationException $e) {
            $planDecision = $resolveAccess->handle($user, Feature::TankPlan);
            if (! $planDecision->allowed) {
                return MobileAquariumPayload::denyAccess(
                    $request,
                    $resolveAccess,
                    $user,
                    Feature::TankPlan,
                    fallbackMessage: $e->getMessage(),
                );
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankAdd,
                ['tank_count' => Tank::ownedBy($user)->count()],
                $e->getMessage(),
            );
        }

        $tank->load(['latestMeasurement', 'livestock', 'equipment']);
        $status = $tank->wasRecentlyCreated ? 201 : 200;

        return new JsonResponse([
            'data' => [
                'plan_id' => $plan,
                'tank' => MobileAquariumPayload::tankDetail($tank, $catalog),
            ],
        ], $status);
    }

    private function stringInput(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    private function nullableStringInput(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        return '__invalid__';
    }

    private function nullableScalarInput(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value) || is_string($value)) {
            return (string) $value;
        }

        return '__invalid__';
    }
}
