<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\ArchiveSupply;
use App\Domain\Aquarium\Actions\ConfirmRestockProposal;
use App\Domain\Aquarium\Actions\DismissRestockProposal;
use App\Domain\Aquarium\Actions\RecordSupplyEvent;
use App\Domain\Aquarium\Actions\SaveSupply;
use App\Domain\Aquarium\Actions\UpdateSupply;
use App\Domain\Aquarium\Data\ConfirmRestockProposalData;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Data\SupplyEventData;
use App\Domain\Aquarium\Data\UpdateSupplyData;
use App\Domain\Aquarium\Exceptions\SupplyEventIdempotencyConflict;
use App\Domain\Aquarium\Models\SupplyEventKind;
use App\Domain\Aquarium\Models\SupplyEventSource;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\CustomerPurchases;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\EanNumber;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobileSupplyPayload;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplyApiController
{
    public function index(
        Request $request,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        PublicOffers $publicOffers,
        CustomerPurchases $customerPurchases,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $tankIdParam = $request->query('tank_id');
        $filterTankId = null;

        try {
            if ($tankIdParam !== null && $tankIdParam !== '') {
                /** @var array{tank_id: int|string} $validated */
                $validated = $request->validate([
                    'tank_id' => ['integer', 'min:1'],
                ], [
                    'tank_id.integer' => 'Parametr „tank_id” musi być liczbą całkowitą.',
                    'tank_id.min' => 'Parametr „tank_id” musi być liczbą dodatnią.',
                ]);
                $tank = $aquariumAccess->tank($user, (int) $validated['tank_id'], Feature::TankSupplies);
                $filterTankId = $tank->id;
                $supplies = $tank->supplies()->active()->with(['tank', 'events'])->orderBy('id')->get();
            } else {
                $aquariumAccess->authorize($user, Feature::TankSupplies);
                $supplies = TankSupply::query()
                    ->active()
                    ->whereHas('tank', static fn ($query) => $query->ownedBy($user))
                    ->with(['tank', 'events'])
                    ->orderBy('tank_id')
                    ->orderBy('id')
                    ->get();
            }
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankSupplies)) {
                return ApiError::response($request, 403, 'tank_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        /** @var list<string> $catalogIds */
        $catalogIds = $supplies->pluck('catalog_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

        $names = $catalog->labels(Area::Care, $catalogIds);
        $specs = $structuredSpecs->forRecords(Area::Care, $catalogIds);
        $batchId = $catalog->activeBatchId();
        $canOffers = $aquariumAccess->allows($user, Feature::PublicOffers);
        $offersByRecord = $canOffers ? $publicOffers->forRecords(Area::Care, $catalogIds) : [];
        $lastPurchases = $customerPurchases->lastPurchasedForUser($user->id, Area::Care, $catalogIds);
        $suppliesConfig = (array) $settings->get(SettingKey::Supplies);
        $defaultConfig = (array) SettingKey::Supplies->default();
        $leadDays = (int) ($suppliesConfig['low_stock_lead_days'] ?? $defaultConfig['low_stock_lead_days'] ?? 7);
        $limitPerTank = $aquariumAccess->supplyLimit($user);
        $now = now()->utc();

        $items = [];
        foreach ($supplies as $row) {
            $tank = $row->tank;
            if (! $tank instanceof Tank) {
                continue;
            }
            $name = $names[$row->catalog_id] ?? null;
            $rawRecordOffers = $offersByRecord[$row->catalog_id] ?? [];
            $lastPurchase = $lastPurchases[$row->catalog_id] ?? null;
            $reorderOffers = MobileSupplyPayload::deliveryOffers(
                $rawRecordOffers,
                $user->city,
                $name,
                lastPurchase: $lastPurchase,
            );
            $updateResponse = Gate::forUser($user)->inspect('update', $row);
            $items[] = MobileSupplyPayload::supply(
                supply: $row,
                tank: $tank,
                name: $name,
                spec: $specs[$row->catalog_id] ?? null,
                batchId: $batchId,
                reorderOffers: $reorderOffers,
                lowStockLeadDays: $leadDays,
                now: $now,
                readOnly: ! $updateResponse->allowed(),
                readOnlyMessage: $updateResponse->message(),
                lastPurchase: $lastPurchase,
                recordOffers: $rawRecordOffers,
            );
        }

        $proposalsQuery = TankSupplyRestockProposal::ownedBy($user)->pending()->orderBy('id');
        if ($filterTankId !== null) {
            $proposalsQuery->where(static function ($query) use ($filterTankId): void {
                $query->whereNull('tank_id')->orWhere('tank_id', $filterTankId);
            });
        }
        $proposals = $proposalsQuery->get();

        /** @var array<int, string> $tankNames */
        $tankNames = $proposals->isEmpty()
            ? []
            : Tank::ownedBy($user)->pluck('name', 'id')->all();

        $formattedProposals = $proposals
            ->map(static fn (TankSupplyRestockProposal $proposal): array => MobileSupplyPayload::restockProposal($proposal, $tankNames))
            ->values()
            ->all();

        return new JsonResponse([
            'data' => $items,
            'restock_proposals' => $formattedProposals,
            'meta' => [
                'limit_per_tank' => $limitPerTank,
                'low_stock_lead_days' => $leadDays,
                'pending_proposals_count' => count($formattedProposals),
            ],
        ]);
    }

    public function store(
        Request $request,
        SaveSupply $saveSupply,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        PublicOffers $publicOffers,
        CustomerPurchases $customerPurchases,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{tank_id: int|string, catalog_id?: string|null, ean?: string|null, unit?: string|null, package_amount?: int|float|string|null, remaining_amount?: int|float|string|null, opened_at?: string|null, interval_days?: int|string|null, manual_reminder_on?: string|null, preferred_shop_id?: int|string|null} $validated */
        $validated = $request->validate([
            'tank_id' => ['required', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'string', 'max:64'],
            'ean' => ['nullable', 'string', 'max:20'],
            'unit' => ['nullable', 'string', 'max:16'],
            'package_amount' => ['nullable', 'numeric', 'gt:0'],
            'remaining_amount' => ['nullable', 'numeric', 'min:0'],
            'opened_at' => ['nullable', 'date', 'after:2000-01-01', 'before:'.now()->addDay()->toDateString()],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'manual_reminder_on' => ['nullable', 'date_format:Y-m-d'],
            'preferred_shop_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'tank_id.required' => 'Wybierz zbiornik.',
            'tank_id.integer' => 'Identyfikator zbiornika musi być liczbą całkowitą.',
            'opened_at.date' => 'Pole „Data otwarcia” musi być poprawną datą.',
            'manual_reminder_on.date_format' => 'Pole „Ręczny termin przypomnienia” musi mieć format RRRR-MM-DD.',
        ]);

        $catalogId = isset($validated['catalog_id']) ? trim($validated['catalog_id']) : '';
        $unit = isset($validated['unit']) ? trim($validated['unit']) : '';
        $packageAmount = isset($validated['package_amount']) ? (string) $validated['package_amount'] : '';

        if (isset($validated['ean']) && trim($validated['ean']) !== '') {
            $ean = trim($validated['ean']);
            if (! EanNumber::isValidEan13($ean) && ! EanNumber::isValidUpcA($ean)) {
                throw ValidationException::withMessages([
                    'ean' => ['Podaj poprawny kod kreskowy EAN-13 (13 cyfr) lub UPC-A (12 cyfr) z prawidłową cyfrą kontrolną.'],
                ]);
            }

            $matchedSpec = null;
            foreach ($structuredSpecs->findByEan($ean) as $candidateSpec) {
                if ($candidateSpec->area === Area::Care) {
                    $matchedSpec = $candidateSpec;
                    break;
                }
            }

            if ($matchedSpec === null && $catalogId === '') {
                throw ValidationException::withMessages([
                    'ean' => ['Nie znamy tego kodu w katalogu pielęgnacji. Wybierz produkt ręcznie.'],
                ]);
            }

            if ($matchedSpec !== null) {
                if ($catalogId === '') {
                    $catalogId = $matchedSpec->id;
                }
                $matchedPackage = MobileSupplyPayload::matchedPackage($matchedSpec, $ean);
                if ($matchedPackage !== null) {
                    if ($packageAmount === '') {
                        $packageAmount = (string) $matchedPackage['package_amount'];
                    }
                    if ($unit === '') {
                        $unit = $matchedPackage['unit'];
                    }
                }
            }
        }

        $openedAt = isset($validated['opened_at']) && $validated['opened_at'] !== ''
            ? Carbon::parse($validated['opened_at'])->utc()
            : null;

        try {
            $supply = $saveSupply->handle($user, (int) $validated['tank_id'], new SupplyData(
                catalogId: $catalogId,
                unit: $unit,
                packageAmount: $packageAmount,
                doseAmount: null,
                remainingAmount: isset($validated['remaining_amount']) ? (string) $validated['remaining_amount'] : null,
                dosePerLiters: null,
                intervalDays: isset($validated['interval_days']) ? (int) $validated['interval_days'] : null,
                preferredShopId: isset($validated['preferred_shop_id']) ? (int) $validated['preferred_shop_id'] : null,
                openedAt: $openedAt,
                manualReminderOn: $validated['manual_reminder_on'] ?? null,
                useVerifiedDosage: true,
            ));
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankSupplies)) {
                return ApiError::response($request, 403, 'tank_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => $this->formatSingleSupply($user, $supply, $aquariumAccess, $catalog, $structuredSpecs, $publicOffers, $customerPurchases, $settings),
        ], 201);
    }

    public function update(
        Request $request,
        int $supply,
        UpdateSupply $updateSupply,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        PublicOffers $publicOffers,
        CustomerPurchases $customerPurchases,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $payload = $request->all();

        /** @var array{package_amount?: int|float|string|null, remaining_amount?: int|float|string|null, opened_at?: string|null, interval_days?: int|string|null, manual_reminder_on?: string|null, preferred_shop_id?: int|string|null} $validated */
        $validated = $request->validate([
            'package_amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'remaining_amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'opened_at' => ['sometimes', 'required', 'date', 'after:2000-01-01', 'before:'.now()->addDay()->toDateString()],
            'interval_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'manual_reminder_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'preferred_shop_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ], [
            'opened_at.date' => 'Pole „Data otwarcia” musi być poprawną datą.',
            'manual_reminder_on.date_format' => 'Pole „Ręczny termin przypomnienia” musi mieć format RRRR-MM-DD.',
        ]);

        $hasOpenedAt = array_key_exists('opened_at', $payload);
        $openedAt = $hasOpenedAt && isset($validated['opened_at']) && $validated['opened_at'] !== ''
            ? Carbon::parse($validated['opened_at'])->utc()
            : null;

        try {
            $updated = $updateSupply->handle($user, $supply, new UpdateSupplyData(
                hasPackageAmount: array_key_exists('package_amount', $payload),
                packageAmount: isset($validated['package_amount']) ? (string) $validated['package_amount'] : null,
                hasRemainingAmount: array_key_exists('remaining_amount', $payload),
                remainingAmount: isset($validated['remaining_amount']) ? (string) $validated['remaining_amount'] : null,
                hasOpenedAt: $hasOpenedAt,
                openedAt: $openedAt,
                hasIntervalDays: array_key_exists('interval_days', $payload),
                intervalDays: isset($validated['interval_days']) ? (int) $validated['interval_days'] : null,
                hasManualReminderOn: array_key_exists('manual_reminder_on', $payload),
                manualReminderOn: $validated['manual_reminder_on'] ?? null,
                hasPreferredShopId: array_key_exists('preferred_shop_id', $payload),
                preferredShopId: isset($validated['preferred_shop_id']) ? (int) $validated['preferred_shop_id'] : null,
            ));
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankSupplies)) {
                return ApiError::response($request, 403, 'supply_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => $this->formatSingleSupply($user, $updated, $aquariumAccess, $catalog, $structuredSpecs, $publicOffers, $customerPurchases, $settings),
        ]);
    }

    public function destroy(
        Request $request,
        int $supply,
        ArchiveSupply $archiveSupply,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $archived = $archiveSupply->handle($user, $supply);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => [
                'id' => (int) $archived->id,
                'archived' => true,
                'archived_at' => MobileAquariumPayload::isoUtc($archived->archived_at),
            ],
        ]);
    }

    public function recordEvent(
        Request $request,
        int $supply,
        RecordSupplyEvent $recordSupplyEvent,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        PublicOffers $publicOffers,
        CustomerPurchases $customerPurchases,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{kind: string, idempotency_key?: string|null, occurred_at?: string|null, source?: string|null, device_sensor_id?: string|null} $validated */
        $validated = $request->validate([
            'kind' => ['required', Rule::enum(SupplyEventKind::class)],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'occurred_at' => ['nullable', 'date', 'after:2000-01-01', 'before:'.now()->addDay()->toDateString()],
            'source' => ['nullable', Rule::in([SupplyEventSource::Manual->value, SupplyEventSource::Device->value])],
            'device_sensor_id' => ['nullable', 'string', 'max:64'],
        ], [
            'kind.required' => 'Wybierz rodzaj zdarzenia (use lub restock).',
            'kind.enum' => 'Wybierz poprawny rodzaj zdarzenia (use lub restock).',
            'occurred_at.date' => 'Pole „Czas zdarzenia” musi być poprawną datą.',
            'source.in' => 'Wybierz poprawne źródło zdarzenia.',
        ]);

        $headerKey = $request->header('Idempotency-Key');
        $idempotencyKey = isset($validated['idempotency_key']) && trim($validated['idempotency_key']) !== ''
            ? trim($validated['idempotency_key'])
            : (is_string($headerKey) && trim($headerKey) !== '' ? trim($headerKey) : '');

        $occurredAt = isset($validated['occurred_at']) && $validated['occurred_at'] !== ''
            ? Carbon::parse($validated['occurred_at'])->utc()
            : null;
        $source = isset($validated['source']) && $validated['source'] !== ''
            ? SupplyEventSource::from($validated['source'])
            : SupplyEventSource::Manual;

        try {
            $event = $recordSupplyEvent->handle($user, $supply, new SupplyEventData(
                kind: SupplyEventKind::from($validated['kind']),
                idempotencyKey: $idempotencyKey,
                source: $source,
                deviceSensorId: $validated['device_sensor_id'] ?? null,
                occurredAt: $occurredAt,
            ));
        } catch (SupplyEventIdempotencyConflict $e) {
            return ApiError::response($request, 409, 'idempotency_conflict', $e->getMessage());
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankSupplies)) {
                return ApiError::response($request, 403, 'supply_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        $status = $event->wasRecentlyCreated ? 201 : 200;
        /** @var TankSupply $supplyModel */
        $supplyModel = $event->supply()->with(['tank', 'events'])->firstOrFail();

        return new JsonResponse([
            'data' => [
                'event' => MobileSupplyPayload::supplyEvent($event),
                'supply' => $this->formatSingleSupply($user, $supplyModel, $aquariumAccess, $catalog, $structuredSpecs, $publicOffers, $customerPurchases, $settings),
            ],
        ], $status);
    }

    public function confirmProposal(
        Request $request,
        int $proposal,
        ConfirmRestockProposal $confirm,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        PublicOffers $publicOffers,
        CustomerPurchases $customerPurchases,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{tank_id?: int|string|null, catalog_id?: string|null, unit?: string|null, package_amount?: int|float|string|null, purchased_qty?: int|string|null} $validated */
        $validated = $request->validate([
            'tank_id' => ['nullable', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'string', 'max:64'],
            'unit' => ['nullable', 'string', 'max:16'],
            'package_amount' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'purchased_qty' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ], [
            'tank_id.integer' => 'Identyfikator zbiornika musi być liczbą całkowitą.',
            'package_amount.numeric' => 'Wielkość opakowania musi być liczbą.',
            'package_amount.gt' => 'Wielkość opakowania musi być większa od zera.',
        ]);

        try {
            $result = $confirm->handle($user, $proposal, new ConfirmRestockProposalData(
                tankId: isset($validated['tank_id']) ? (int) $validated['tank_id'] : null,
                catalogId: isset($validated['catalog_id']) ? (string) $validated['catalog_id'] : null,
                unit: isset($validated['unit']) ? (string) $validated['unit'] : null,
                packageAmount: isset($validated['package_amount']) ? (string) $validated['package_amount'] : null,
                purchasedQty: isset($validated['purchased_qty']) ? (int) $validated['purchased_qty'] : null,
            ));
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankSupplies)) {
                return ApiError::response($request, 403, 'supply_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        /** @var array<int, string> $tankNames */
        $tankNames = Tank::ownedBy($user)->pluck('name', 'id')->all();

        return new JsonResponse([
            'data' => [
                'proposal' => MobileSupplyPayload::restockProposal($result->proposal, $tankNames),
                'event' => MobileSupplyPayload::supplyEvent($result->event),
                'supply' => $this->formatSingleSupply($user, $result->supply, $aquariumAccess, $catalog, $structuredSpecs, $publicOffers, $customerPurchases, $settings),
            ],
        ], $result->wasAlreadyConfirmed ? 200 : 201);
    }

    public function dismissProposal(
        Request $request,
        int $proposal,
        DismissRestockProposal $dismiss,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $dismissed = $dismiss->handle($user, $proposal);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankSupplies,
                fallbackMessage: $e->getMessage(),
            );
        }

        /** @var array<int, string> $tankNames */
        $tankNames = Tank::ownedBy($user)->pluck('name', 'id')->all();

        return new JsonResponse([
            'data' => [
                'proposal' => MobileSupplyPayload::restockProposal($dismissed, $tankNames),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function formatSingleSupply(
        User $user,
        TankSupply $supply,
        Access $aquariumAccess,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        PublicOffers $publicOffers,
        CustomerPurchases $customerPurchases,
        Settings $settings,
    ): array {
        $supply->loadMissing(['tank', 'events']);
        /** @var Tank $tank */
        $tank = $supply->tank;

        $names = $catalog->labels(Area::Care, [$supply->catalog_id]);
        $name = $names[$supply->catalog_id] ?? null;
        $spec = $structuredSpecs->find(Area::Care, $supply->catalog_id);
        $batchId = $catalog->activeBatchId();
        $rawOffers = $aquariumAccess->allows($user, Feature::PublicOffers)
            ? ($publicOffers->forRecords(Area::Care, [$supply->catalog_id])[$supply->catalog_id] ?? [])
            : [];
        $lastPurchase = $customerPurchases->lastPurchasedForUser($user->id, Area::Care, [$supply->catalog_id])[$supply->catalog_id] ?? null;
        $reorderOffers = MobileSupplyPayload::deliveryOffers($rawOffers, $user->city, $name, lastPurchase: $lastPurchase);
        $suppliesConfig = (array) $settings->get(SettingKey::Supplies);
        $defaultConfig = (array) SettingKey::Supplies->default();
        $leadDays = (int) ($suppliesConfig['low_stock_lead_days'] ?? $defaultConfig['low_stock_lead_days'] ?? 7);

        $updateResponse = Gate::forUser($user)->inspect('update', $supply);

        return MobileSupplyPayload::supply(
            supply: $supply,
            tank: $tank,
            name: $name,
            spec: $spec,
            batchId: $batchId,
            reorderOffers: $reorderOffers,
            lowStockLeadDays: $leadDays,
            now: now()->utc(),
            readOnly: ! $updateResponse->allowed(),
            readOnlyMessage: $updateResponse->message(),
            lastPurchase: $lastPurchase,
            recordOffers: $rawOffers,
        );
    }
}
