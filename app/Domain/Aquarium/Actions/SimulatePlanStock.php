<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Advisor\Contracts\Compatibility;
use App\Domain\Advisor\Engine\Compatibility\Finding;
use App\Domain\Advisor\Engine\Compatibility\StockLine;
use App\Domain\Advisor\Engine\Compatibility\TankContext;
use App\Domain\Advisor\Engine\GuideArea;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Data\LivestockData;
use App\Domain\Aquarium\Data\PlanSimulationReport;
use App\Domain\Aquarium\Models\TankPlanItem;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Symulacja zmian obsady i parametrów na kopii istniejącego planu w pamięci (bez zapisu do bazy).
 * Porównuje stan bazowy z wariantem po zmianach przez ten sam kontrakt Compatibility co raport planu.
 */
class SimulatePlanStock
{
    public function __construct(
        private Access $access,
        private Compatibility $compatibility,
        private Catalog $catalog,
    ) {}

    /**
     * @param  list<array{area: Area, catalog_id: string, quantity: int}>  $changes
     * @param  list<array{area: Area, catalog_id: string, quantity: int}>|null  $replaceItems
     */
    public function handle(
        User $actor,
        int $planId,
        array $changes = [],
        ?array $replaceItems = null,
        ?TankType $type = null,
        ?TankBand $sizeBand = null,
        ?int $liters = null,
        bool $hasTempBand = false,
        ?TemperatureBand $tempBand = null,
        bool $hasPhBand = false,
        ?PhBand $phBand = null,
        ?bool $co2Dosing = null,
    ): PlanSimulationReport {
        $plan = $this->access->plan($actor, $planId);
        $storedItems = $plan->items()->orderBy('id')->get();

        /** @var list<string> $equipmentIds */
        $equipmentIds = $storedItems
            ->where('area', Area::Equipment)
            ->pluck('catalog_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
        $equipmentEntries = $equipmentIds === [] ? [] : $this->catalog->snapshot(Area::Equipment, ids: $equipmentIds);
        $baselineCo2 = false;
        foreach ($equipmentEntries as $entry) {
            if (($entry->fields['kategoria_glowna'] ?? null) === 'Dozowanie CO2') {
                $baselineCo2 = true;
                break;
            }
        }

        $baselineStock = $storedItems
            ->filter(static fn (TankPlanItem $i): bool => in_array($i->area, [Area::Fauna, Area::Flora], true))
            ->map(static fn (TankPlanItem $i): StockLine => new StockLine(GuideArea::from($i->area->value), $i->catalog_id, (int) $i->quantity))
            ->values()
            ->all();

        $baselineContext = new TankContext(
            $plan->size_band,
            $plan->type->value,
            $plan->temp_band,
            $plan->ph_band,
            $baselineCo2,
        );
        $baselineReport = $this->compatibility->check($baselineContext, $baselineStock);

        /** @var array<string, array{area: Area, catalog_id: string, quantity: int}> $working */
        $working = [];
        if ($replaceItems === null) {
            foreach ($storedItems as $item) {
                if (! in_array($item->area, [Area::Fauna, Area::Flora], true)) {
                    continue;
                }
                $working[$item->area->value.':'.$item->catalog_id] = [
                    'area' => $item->area,
                    'catalog_id' => $item->catalog_id,
                    'quantity' => (int) $item->quantity,
                ];
            }
        } else {
            foreach ($replaceItems as $index => $row) {
                $this->assertValidStockRow($row['area'], $row['catalog_id'], $row['quantity'], "items.{$index}");
                if ($row['quantity'] === 0) {
                    continue;
                }
                $working[$row['area']->value.':'.$row['catalog_id']] = $row;
            }
        }

        foreach ($changes as $index => $change) {
            $this->assertValidStockRow($change['area'], $change['catalog_id'], $change['quantity'], "changes.{$index}");
            $key = $change['area']->value.':'.$change['catalog_id'];
            if ($change['quantity'] === 0) {
                unset($working[$key]);
            } else {
                $working[$key] = $change;
            }
        }

        $effectiveLiters = $liters ?? $plan->liters;
        $effectiveSizeBand = $sizeBand ?? ($liters !== null ? TankBand::forLiters($liters) : $plan->size_band);
        $effectiveType = ($type ?? $plan->type)->value;
        $effectiveTempBand = $hasTempBand ? $tempBand : $plan->temp_band;
        $effectivePhBand = $hasPhBand ? $phBand : $plan->ph_band;
        $effectiveCo2 = $co2Dosing ?? $baselineCo2;

        $simulatedStock = [];
        $faunaIds = [];
        $floraIds = [];
        foreach ($working as $row) {
            $simulatedStock[] = new StockLine(GuideArea::from($row['area']->value), $row['catalog_id'], $row['quantity']);
            if ($row['area'] === Area::Fauna) {
                $faunaIds[] = $row['catalog_id'];
            } else {
                $floraIds[] = $row['catalog_id'];
            }
        }

        $faunaLabels = $faunaIds === [] ? [] : $this->catalog->labels(Area::Fauna, $faunaIds);
        $floraLabels = $floraIds === [] ? [] : $this->catalog->labels(Area::Flora, $floraIds);

        $simulatedLines = [];
        foreach ($working as $row) {
            $name = $row['area'] === Area::Fauna
                ? ($faunaLabels[$row['catalog_id']] ?? null)
                : ($floraLabels[$row['catalog_id']] ?? null);
            $simulatedLines[] = [
                'area' => $row['area'],
                'catalog_id' => $row['catalog_id'],
                'name' => $name,
                'quantity' => $row['quantity'],
            ];
        }

        $simulatedContext = new TankContext(
            $effectiveSizeBand,
            $effectiveType,
            $effectiveTempBand,
            $effectivePhBand,
            $effectiveCo2,
        );
        $simulatedReport = $this->compatibility->check($simulatedContext, $simulatedStock);

        /** @var array<string, Finding> $baselineByKey */
        $baselineByKey = [];
        foreach ($baselineReport->findings as $finding) {
            $baselineByKey[$finding->key()] = $finding;
        }

        /** @var array<string, Finding> $simulatedByKey */
        $simulatedByKey = [];
        foreach ($simulatedReport->findings as $finding) {
            $simulatedByKey[$finding->key()] = $finding;
        }

        $addedFindings = [];
        foreach ($simulatedByKey as $key => $finding) {
            if (! isset($baselineByKey[$key])) {
                $addedFindings[] = $finding;
            }
        }

        $resolvedFindings = [];
        foreach ($baselineByKey as $key => $finding) {
            if (! isset($simulatedByKey[$key])) {
                $resolvedFindings[] = $finding;
            }
        }

        return new PlanSimulationReport(
            planId: (int) $plan->id,
            tankType: $effectiveType,
            sizeBand: $effectiveSizeBand,
            liters: $effectiveLiters,
            tempBand: $effectiveTempBand,
            phBand: $effectivePhBand,
            co2Dosing: $effectiveCo2,
            simulatedLines: $simulatedLines,
            baseline: $baselineReport,
            simulated: $simulatedReport,
            addedFindings: $addedFindings,
            resolvedFindings: $resolvedFindings,
        );
    }

    private function assertValidStockRow(Area $area, string $catalogId, int $quantity, string $field): void
    {
        if (! in_array($area, [Area::Fauna, Area::Flora], true)) {
            throw ValidationException::withMessages([$field => 'Symulacja obsady obsługuje wyłącznie obszary fauna i flora.']);
        }

        if ($quantity < 0 || $quantity > LivestockData::MAX_QUANTITY) {
            throw ValidationException::withMessages([$field => 'Ilość musi mieścić się w przedziale 0-'.LivestockData::MAX_QUANTITY.'.']);
        }

        if ($quantity > 0 && $this->catalog->find($area, $catalogId) === null) {
            throw ValidationException::withMessages([$field => "Gatunek {$catalogId} nie istnieje w aktywnym katalogu."]);
        }
    }
}
