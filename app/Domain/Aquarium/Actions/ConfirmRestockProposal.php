<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Calculators\SupplyForecast;
use App\Domain\Aquarium\Data\ConfirmedRestockResult;
use App\Domain\Aquarium\Data\ConfirmRestockProposalData;
use App\Domain\Aquarium\Models\RestockProposalStatus;
use App\Domain\Aquarium\Models\SupplyEventSource;
use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\Aquarium\Validation;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Models\Area;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Potwierdza propozycję uzupełnienia zapasu z odebranego zamówienia po uzupełnieniu brakujących pól
 * lub wyborze zbiornika. Zapisuje zdarzenie w historii zapasu idempotentnie po `order_item_id`.
 */
class ConfirmRestockProposal
{
    public function __construct(
        private Access $access,
        private Catalog $catalog,
        private StructuredSpecs $structuredSpecs,
    ) {}

    public function handle(User $actor, int $proposalId, ConfirmRestockProposalData $data): ConfirmedRestockResult
    {
        return DB::transaction(function () use ($actor, $proposalId, $data): ConfirmedRestockResult {
            $proposal = TankSupplyRestockProposal::ownedBy($actor)
                ->lockForUpdate()
                ->findOrFail($proposalId);

            Gate::forUser($actor)->authorize('manage', $proposal);

            if ($proposal->status === RestockProposalStatus::Confirmed || $proposal->status === RestockProposalStatus::Applied) {
                $existingSupply = $proposal->supply()->with('tank')->first();
                $existingEvent = $proposal->supplyEvent()->first();
                if ($existingSupply instanceof TankSupply && $existingEvent instanceof TankSupplyEvent) {
                    return new ConfirmedRestockResult($proposal, $existingSupply, $existingEvent, wasAlreadyConfirmed: true);
                }

                throw ValidationException::withMessages(['proposal' => 'Ta propozycja została już rozliczona.']);
            }

            if ($proposal->status === RestockProposalStatus::Dismissed) {
                throw ValidationException::withMessages(['proposal' => 'Ta propozycja została już odrzucona.']);
            }

            $tankId = $data->tankId ?? $proposal->tank_id;
            $catalogId = $data->catalogId !== null && trim($data->catalogId) !== ''
                ? trim($data->catalogId)
                : ($proposal->catalog_id ?? '');
            $unitValue = $data->unit !== null && trim($data->unit) !== ''
                ? trim($data->unit)
                : ($proposal->unit->value ?? '');
            $packageAmountInput = $data->packageAmount !== null && trim($data->packageAmount) !== ''
                ? str_replace(',', '.', trim($data->packageAmount))
                : ($proposal->package_amount !== null ? (string) $proposal->package_amount : '');
            $purchasedQty = $data->purchasedQty ?? $proposal->purchased_qty;

            $validated = Validation::validate([
                'tank_id' => $tankId,
                'catalog_id' => $catalogId,
                'unit' => $unitValue,
                'package_amount' => $packageAmountInput,
                'purchased_qty' => $purchasedQty,
            ], [
                'tank_id' => ['required', 'integer', 'min:1'],
                'catalog_id' => ['required', 'string', 'max:64'],
                'unit' => ['required', 'in:'.implode(',', array_column(SupplyUnit::cases(), 'value'))],
                'package_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999'],
                'purchased_qty' => ['required', 'integer', 'min:1', 'max:1000'],
            ], [
                'tank_id' => 'zbiornik',
                'catalog_id' => 'preparat lub karma',
                'unit' => 'jednostka',
                'package_amount' => 'wielkość opakowania',
                'purchased_qty' => 'kupiona liczba opakowań',
            ]);

            $resolvedCatalogId = (string) $validated['catalog_id'];
            if ($this->catalog->labels(Area::Care, [$resolvedCatalogId]) === []) {
                throw ValidationException::withMessages(['catalog_id' => 'Wybierz preparat lub karmę z katalogu pielęgnacji.']);
            }

            $tank = $this->access->editableTank($actor, (int) $validated['tank_id'], Feature::TankSupplies, forUpdate: true);
            $unit = SupplyUnit::from((string) $validated['unit']);
            $packageAmount = round((float) $validated['package_amount'], 2);
            $qty = (int) $validated['purchased_qty'];
            $addedAmount = min(999999.0, round($packageAmount * $qty, 2));
            $idempotencyKey = 'order-item:'.$proposal->order_item_id;

            $existingSupply = TankSupply::query()
                ->where('tank_id', $tank->id)
                ->where('catalog_id', $resolvedCatalogId)
                ->active()
                ->lockForUpdate()
                ->with('events')
                ->first();

            if ($existingSupply !== null) {
                if ($existingSupply->unit !== $unit) {
                    throw ValidationException::withMessages([
                        'unit' => "Jednostka musi być zgodna z istniejącym zapasem w tym zbiorniku ({$existingSupply->unit->label()}).",
                    ]);
                }

                Gate::forUser($actor)->authorize('update', $existingSupply);

                $supplyEvent = TankSupplyEvent::query()
                    ->where('supply_id', $existingSupply->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($supplyEvent === null) {
                    $occurredAt = $proposal->purchased_at->lt($existingSupply->balance_at)
                        ? Carbon::now('UTC')
                        : $proposal->purchased_at->copy()->utc();

                    $events = $existingSupply->events->map(static fn (TankSupplyEvent $e): array => [
                        'occurred_at' => $e->occurred_at,
                        'delta_amount' => (float) $e->delta_amount,
                    ])->all();

                    $current = SupplyForecast::calculate(
                        remainingAmount: (float) $existingSupply->remaining_amount,
                        balanceAt: $existingSupply->balance_at,
                        doseAmount: $existingSupply->dose_amount !== null ? (float) $existingSupply->dose_amount : null,
                        dosePerLiters: $existingSupply->dose_per_liters !== null ? (float) $existingSupply->dose_per_liters : null,
                        tankVolumeLiters: $tank->volume_liters,
                        intervalDays: $existingSupply->interval_days,
                        events: $events,
                        now: $occurredAt,
                    )->remainingAmount;

                    $existingSupply->remaining_amount = number_format(min(999999.0, round($current + $addedAmount, 2)), 2, '.', '');
                    $existingSupply->balance_at = $occurredAt;
                    $existingSupply->low_stock_notified_at = null;
                    $existingSupply->save();

                    $supplyEvent = TankSupplyEvent::create([
                        'supply_id' => $existingSupply->id,
                        'occurred_at' => $occurredAt,
                        'delta_amount' => number_format($addedAmount, 2, '.', ''),
                        'source' => SupplyEventSource::Order,
                        'device_sensor_id' => null,
                        'idempotency_key' => $idempotencyKey,
                    ]);
                }

                $supply = $existingSupply;
            } else {
                $limit = $this->access->supplyLimit($actor);
                if (! $actor->is_admin && $limit !== null && $tank->supplies()->active()->count() >= $limit) {
                    throw ValidationException::withMessages([
                        'supply' => "Limit aktywnych pozycji zapasów w zbiorniku na koncie Free wynosi {$limit}. Zarchiwizuj starszą pozycję albo włącz plan Pro.",
                    ]);
                }

                $spec = $this->structuredSpecs->find(Area::Care, $resolvedCatalogId);
                $dosage = ProcessPickedUpOrderSupplies::verifiedDosageForUnit($spec, $unit);
                $occurredAt = $proposal->purchased_at->copy()->utc();

                /** @var TankSupply $supply */
                $supply = $tank->supplies()->create([
                    'catalog_id' => $resolvedCatalogId,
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
            }

            $proposal->forceFill([
                'catalog_id' => $resolvedCatalogId,
                'unit' => $unit,
                'package_amount' => number_format($packageAmount, 2, '.', ''),
                'purchased_qty' => $qty,
                'tank_id' => $supply->tank_id,
                'supply_id' => $supply->id,
                'supply_event_id' => $supplyEvent->id,
                'status' => RestockProposalStatus::Confirmed,
                'missing_fields' => [],
                'resolved_at' => now()->utc(),
            ])->save();

            $supply->loadMissing('tank');

            return new ConfirmedRestockResult($proposal->refresh(), $supply, $supplyEvent, wasAlreadyConfirmed: false);
        }, attempts: 3);
    }
}
