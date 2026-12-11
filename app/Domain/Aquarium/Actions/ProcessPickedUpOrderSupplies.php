<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Calculators\SupplyForecast;
use App\Domain\Aquarium\Models\RestockProposalStatus;
use App\Domain\Aquarium\Models\SupplyEventSource;
use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\Aquarium\SupplyPackageResolver;
use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Data\PickedUpOrderItem;
use App\Domain\Shops\Events\OrderPickedUp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Przetwarza odebrane pozycje zamówienia z obszaru pielęgnacji:
 * - gdy produkt, jednostka, wielkość opakowania i docelowy zbiornik są jednoznaczne, automatycznie
 *   zwiększa istniejący zapas (lub tworzy nowy przy jednym zbiorniku) i zapisuje zdarzenie w historii;
 * - gdy brakuje danych, jednostka jest niezgodna albo użytkownik ma kilka zbiorników, zapisuje propozycję
 *   do potwierdzenia w „Zapasach”.
 * Całość jest idempotentna po `order_item_id`.
 */
class ProcessPickedUpOrderSupplies
{
    public function __construct(
        private Access $access,
        private Accounts $accounts,
        private Catalog $catalog,
        private StructuredSpecs $structuredSpecs,
    ) {}

    public function handle(OrderPickedUp $event): int
    {
        $careItems = array_values(array_filter(
            $event->items,
            static fn (PickedUpOrderItem $item): bool => $item->area === Area::Care && $item->qty > 0,
        ));
        if ($careItems === []) {
            return 0;
        }

        $user = $this->accounts->forIds([$event->userId])->get($event->userId);
        if ($user === null || $user->isSuspended() || ! $this->access->allows($user, Feature::TankSupplies)) {
            return 0;
        }

        /** @var list<string> $catalogIds */
        $catalogIds = array_values(array_unique(array_map(
            static fn (PickedUpOrderItem $item): string => trim($item->legacyId),
            $careItems,
        )));

        $labels = $this->catalog->labels(Area::Care, $catalogIds);
        $specs = $this->structuredSpecs->forRecords(Area::Care, $catalogIds);

        $processed = 0;
        foreach ($careItems as $item) {
            $didProcess = $this->processItem(
                $event,
                $item,
                isset($labels[$item->legacyId]) ? $item->legacyId : null,
                $specs[$item->legacyId] ?? null,
            );
            if ($didProcess) {
                $processed++;
            }
        }

        return $processed;
    }

    private function processItem(
        OrderPickedUp $event,
        PickedUpOrderItem $item,
        ?string $knownCatalogId,
        ?StructuredSpec $spec,
    ): bool {
        return DB::transaction(function () use ($event, $item, $knownCatalogId, $spec): bool {
            $user = $this->accounts->lock($event->userId);
            if ($user === null || $user->isSuspended() || ! $this->access->allows($user, Feature::TankSupplies)) {
                return false;
            }

            $existingProposal = TankSupplyRestockProposal::query()
                ->where('order_item_id', $item->orderItemId)
                ->lockForUpdate()
                ->first();
            if ($existingProposal !== null) {
                return false;
            }

            $resolved = SupplyPackageResolver::resolve($spec, $item->ean, $item->variant);
            $unit = $resolved['unit'];
            $packageAmount = $resolved['package_amount'];

            /** @var list<string> $missingFields */
            $missingFields = [];
            if ($knownCatalogId === null) {
                $missingFields[] = 'catalog_id';
            }
            if ($unit === null) {
                $missingFields[] = 'unit';
            }
            if ($packageAmount === null) {
                $missingFields[] = 'package_amount';
            }

            $tanks = Tank::ownedBy($user)->orderBy('id')->get();
            $matchingSupplies = $knownCatalogId !== null
                ? TankSupply::query()
                    ->active()
                    ->where('catalog_id', $knownCatalogId)
                    ->whereHas('tank', static fn ($q) => $q->ownedBy($user))
                    ->with('tank')
                    ->orderBy('id')
                    ->get()
                : collect();

            $targetTank = null;
            $targetSupply = null;

            if ($matchingSupplies->count() === 1) {
                /** @var TankSupply $onlySupply */
                $onlySupply = $matchingSupplies->first();
                $targetSupply = $onlySupply;
                $targetTank = $onlySupply->tank;

                if ($unit !== null && $onlySupply->unit !== $unit) {
                    $missingFields[] = 'unit_mismatch';
                }
                if (! Gate::forUser($user)->allows('update', $onlySupply)) {
                    $missingFields[] = 'supply_read_only';
                }
            } elseif ($matchingSupplies->count() > 1) {
                $missingFields[] = 'tank';
            } elseif ($tanks->count() === 1) {
                /** @var Tank $onlyTank */
                $onlyTank = $tanks->first();
                $targetTank = $onlyTank;

                if (! Gate::forUser($user)->allows('update', $onlyTank)) {
                    $missingFields[] = 'tank_read_only';
                } else {
                    $limit = $this->access->supplyLimit($user);
                    if (! $user->is_admin && $limit !== null && $onlyTank->supplies()->active()->count() >= $limit) {
                        $missingFields[] = 'supply_limit';
                    }
                }
            } else {
                $missingFields[] = 'tank';
            }

            $missingFields = array_values(array_unique($missingFields));
            $pickedUpAt = CarbonImmutable::instance($event->pickedUpAt)->utc();

            if ($missingFields === [] && $knownCatalogId !== null && $unit !== null && $packageAmount !== null && $targetTank !== null) {
                $addedAmount = min(999999.0, round($packageAmount * $item->qty, 2));
                $idempotencyKey = 'order-item:'.$item->orderItemId;

                if ($targetSupply !== null) {
                    [$supply, $supplyEvent] = $this->restockExistingSupply(
                        $targetSupply->id,
                        $addedAmount,
                        $pickedUpAt,
                        $idempotencyKey,
                    );
                } else {
                    [$supply, $supplyEvent] = $this->createSupplyFromOrder(
                        $targetTank,
                        $knownCatalogId,
                        $unit,
                        $packageAmount,
                        $addedAmount,
                        $pickedUpAt,
                        $idempotencyKey,
                        $spec,
                    );
                }

                TankSupplyRestockProposal::create([
                    'user_id' => $user->id,
                    'order_id' => $event->orderId,
                    'order_item_id' => $item->orderItemId,
                    'offer_id' => $item->offerId,
                    'shop_id' => $event->shopId,
                    'shop_name' => $event->shopName,
                    'catalog_id' => $knownCatalogId,
                    'product_name' => $item->name,
                    'variant' => $item->variant,
                    'purchased_qty' => $item->qty,
                    'unit' => $unit,
                    'package_amount' => number_format($packageAmount, 2, '.', ''),
                    'tank_id' => $supply->tank_id,
                    'supply_id' => $supply->id,
                    'supply_event_id' => $supplyEvent->id,
                    'status' => RestockProposalStatus::Applied,
                    'missing_fields' => [],
                    'purchased_at' => $pickedUpAt,
                    'resolved_at' => now()->utc(),
                ]);

                return true;
            }

            TankSupplyRestockProposal::create([
                'user_id' => $user->id,
                'order_id' => $event->orderId,
                'order_item_id' => $item->orderItemId,
                'offer_id' => $item->offerId,
                'shop_id' => $event->shopId,
                'shop_name' => $event->shopName,
                'catalog_id' => $knownCatalogId,
                'product_name' => $item->name,
                'variant' => $item->variant,
                'purchased_qty' => $item->qty,
                'unit' => $unit,
                'package_amount' => $packageAmount !== null ? number_format($packageAmount, 2, '.', '') : null,
                'tank_id' => $targetTank?->id,
                'supply_id' => $targetSupply?->id,
                'supply_event_id' => null,
                'status' => RestockProposalStatus::Pending,
                'missing_fields' => $missingFields,
                'purchased_at' => $pickedUpAt,
                'resolved_at' => null,
            ]);

            return true;
        }, attempts: 3);
    }

    /** @return array{0: TankSupply, 1: TankSupplyEvent} */
    private function restockExistingSupply(
        int $supplyId,
        float $addedAmount,
        CarbonImmutable $pickedUpAt,
        string $idempotencyKey,
    ): array {
        /** @var TankSupply $supply */
        $supply = TankSupply::query()
            ->whereKey($supplyId)
            ->lockForUpdate()
            ->with(['tank', 'events'])
            ->firstOrFail();

        $existingEvent = TankSupplyEvent::query()
            ->where('supply_id', $supply->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existingEvent !== null) {
            return [$supply, $existingEvent];
        }

        $tank = $supply->tank;
        $occurredAt = $pickedUpAt->lt($supply->balance_at)
            ? Carbon::now('UTC')
            : Carbon::instance($pickedUpAt)->utc();

        $events = $supply->events->map(static fn (TankSupplyEvent $e): array => [
            'occurred_at' => $e->occurred_at,
            'delta_amount' => (float) $e->delta_amount,
        ])->all();

        $current = SupplyForecast::calculate(
            remainingAmount: (float) $supply->remaining_amount,
            balanceAt: $supply->balance_at,
            doseAmount: $supply->dose_amount !== null ? (float) $supply->dose_amount : null,
            dosePerLiters: $supply->dose_per_liters !== null ? (float) $supply->dose_per_liters : null,
            tankVolumeLiters: $tank?->volume_liters,
            intervalDays: $supply->interval_days,
            events: $events,
            now: $occurredAt,
        )->remainingAmount;

        $newRemaining = min(999999.0, round($current + $addedAmount, 2));
        $supply->remaining_amount = number_format($newRemaining, 2, '.', '');
        $supply->balance_at = $occurredAt;
        $supply->low_stock_notified_at = null;
        $supply->save();

        $supplyEvent = TankSupplyEvent::create([
            'supply_id' => $supply->id,
            'occurred_at' => $occurredAt,
            'delta_amount' => number_format($addedAmount, 2, '.', ''),
            'source' => SupplyEventSource::Order,
            'device_sensor_id' => null,
            'idempotency_key' => $idempotencyKey,
        ]);

        return [$supply, $supplyEvent];
    }

    /** @return array{0: TankSupply, 1: TankSupplyEvent} */
    private function createSupplyFromOrder(
        Tank $tank,
        string $catalogId,
        SupplyUnit $unit,
        float $packageAmount,
        float $addedAmount,
        CarbonImmutable $pickedUpAt,
        string $idempotencyKey,
        ?StructuredSpec $spec,
    ): array {
        $occurredAt = Carbon::instance($pickedUpAt)->utc();
        $dosage = self::verifiedDosageForUnit($spec, $unit);

        /** @var TankSupply $supply */
        $supply = $tank->supplies()->create([
            'catalog_id' => $catalogId,
            'unit' => $unit,
            'package_amount' => number_format($packageAmount, 2, '.', ''),
            'remaining_amount' => number_format($addedAmount, 2, '.', ''),
            'balance_at' => $occurredAt,
            'opened_at' => $occurredAt,
            'dose_amount' => $dosage['dose_amount'],
            'dose_per_liters' => $dosage['dose_per_liters'],
            'interval_days' => $dosage['interval_days'],
            'manual_reminder_on' => null,
            'preferred_shop_id' => null,
        ]);

        $supplyEvent = TankSupplyEvent::create([
            'supply_id' => $supply->id,
            'occurred_at' => $occurredAt,
            'delta_amount' => number_format($addedAmount, 2, '.', ''),
            'source' => SupplyEventSource::Order,
            'device_sensor_id' => null,
            'idempotency_key' => $idempotencyKey,
        ]);

        return [$supply, $supplyEvent];
    }

    /**
     * Pobiera wyłącznie zweryfikowane dawkowanie producenta w tej samej jednostce; w przeciwnym razie null.
     *
     * @return array{dose_amount: string|null, dose_per_liters: string|null, interval_days: int|null}
     */
    public static function verifiedDosageForUnit(?StructuredSpec $spec, SupplyUnit $unit): array
    {
        if (
            $spec === null
            || ! isset($spec->attributes['dose_amount'], $spec->attributes['unit'])
            || ! is_numeric($spec->attributes['dose_amount'])
            || (float) $spec->attributes['dose_amount'] <= 0.0
            || $spec->attributes['unit'] !== $unit->value
        ) {
            return ['dose_amount' => null, 'dose_per_liters' => null, 'interval_days' => null];
        }

        $doseAmount = number_format((float) $spec->attributes['dose_amount'], 2, '.', '');
        $dosePerLiters = isset($spec->attributes['dose_per_liters']) && is_numeric($spec->attributes['dose_per_liters'])
            ? number_format((float) $spec->attributes['dose_per_liters'], 2, '.', '')
            : null;
        $intervalDays = isset($spec->attributes['interval_days']) && is_int($spec->attributes['interval_days'])
            ? $spec->attributes['interval_days']
            : null;

        return [
            'dose_amount' => $doseAmount,
            'dose_per_liters' => $dosePerLiters,
            'interval_days' => $intervalDays,
        ];
    }
}
