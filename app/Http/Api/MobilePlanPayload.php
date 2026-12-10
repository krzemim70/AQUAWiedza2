<?php

namespace App\Http\Api;

use App\Domain\Advisor\Engine\Compatibility\CheckRow;
use App\Domain\Advisor\Engine\Compatibility\CompatibilityReport;
use App\Domain\Advisor\Engine\Compatibility\Finding;
use App\Domain\Advisor\Engine\Compatibility\Severity;
use App\Domain\Advisor\Engine\Evidence;
use App\Domain\Aquarium\Data\PlanReport;
use App\Domain\Aquarium\Data\PlanSimulationReport;
use App\Domain\Aquarium\Data\ShoppingList;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\KnowledgeBase\Data\CatalogEntry;

/** Formatuje odpowiedzi API v1 dla planowania nowego akwarium, symulacji i listy zakupów. */
final class MobilePlanPayload
{
    /** @return array<string, mixed> */
    public static function planSummary(TankPlan $plan, ?int $itemsCount = null): array
    {
        $rawCount = $itemsCount ?? $plan->getAttribute('items_count');
        $resolvedCount = is_numeric($rawCount)
            ? (int) $rawCount
            : ($plan->relationLoaded('items') ? $plan->items->count() : 0);

        return [
            'id' => (int) $plan->id,
            'name' => $plan->name,
            'type' => $plan->type->value,
            'size_band' => $plan->size_band->value,
            'size_band_label' => $plan->size_band->label(),
            'liters' => $plan->liters === null ? null : (int) $plan->liters,
            'temp_band' => $plan->temp_band?->value,
            'ph_band' => $plan->ph_band?->value,
            'state' => $plan->state,
            'converted_tank_id' => $plan->converted_tank_id === null ? null : (int) $plan->converted_tank_id,
            'items_count' => $resolvedCount,
            'created_at' => MobileAquariumPayload::isoUtc($plan->created_at),
            'updated_at' => MobileAquariumPayload::isoUtc($plan->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function planDetail(TankPlan $plan, PlanReport $report): array
    {
        $plan->loadMissing('items');

        $items = [];
        foreach ($report->lines as $line) {
            /** @var CatalogEntry|null $entry */
            $entry = $line['entry'];
            $items[] = [
                'area' => $line['area']->value,
                'catalog_id' => $line['id'],
                'name' => $entry?->name,
                'quantity' => (int) $line['quantity'],
            ];
        }

        $equipment = [];
        foreach ($report->equipment as $entry) {
            $equipment[] = [
                'area' => $entry->area->value,
                'catalog_id' => $entry->id,
                'name' => $entry->name,
                'category' => $entry->fields['kategoria_glowna'] ?? null,
            ];
        }

        return [
            ...self::planSummary($plan, count($items)),
            'revision' => $plan->creatorRevision(),
            'items' => $items,
            'compatibility' => self::compatibility($report->compatibility),
            'equipment_categories' => $report->categories,
            'selected_category' => $report->category,
            'equipment' => $equipment,
        ];
    }

    /** @return array<string, mixed> */
    public static function simulation(PlanSimulationReport $report): array
    {
        return [
            'plan_id' => $report->planId,
            'persisted' => false,
            'context' => [
                'type' => $report->tankType,
                'size_band' => $report->sizeBand->value,
                'size_band_label' => $report->sizeBand->label(),
                'liters' => $report->liters,
                'temp_band' => $report->tempBand?->value,
                'ph_band' => $report->phBand?->value,
                'co2_dosing' => $report->co2Dosing,
            ],
            'simulated_items' => array_map(
                static fn (array $line): array => [
                    'area' => $line['area']->value,
                    'catalog_id' => $line['catalog_id'],
                    'name' => $line['name'],
                    'quantity' => $line['quantity'],
                ],
                $report->simulatedLines,
            ),
            'baseline' => self::compatibility($report->baseline),
            'simulated' => self::compatibility($report->simulated),
            'diff' => [
                'added_findings' => array_map(
                    static fn (Finding $finding): array => self::finding($finding),
                    $report->addedFindings,
                ),
                'resolved_findings' => array_map(
                    static fn (Finding $finding): array => self::finding($finding),
                    $report->resolvedFindings,
                ),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function shoppingList(ShoppingList $shopping): array
    {
        $groups = [];
        foreach ($shopping->groups as $group) {
            $lines = [];
            foreach ($group['lines'] as $line) {
                $offer = $line['offer'];
                $lines[] = [
                    'area' => $line['area']->value,
                    'catalog_id' => $line['id'],
                    'name' => $line['name'],
                    'wanted_qty' => (int) $line['wanted'],
                    'offer_id' => (int) $line['offerId'],
                    'shop_id' => (int) $offer->shopId,
                    'location_id' => (int) $offer->locationId,
                    'variant' => $line['variant'],
                    'free_qty' => (int) $line['freeQty'],
                    'price_grosze' => (int) $line['priceGrosze'],
                    'in_stock' => $offer->inStock,
                    'delivery_from_label' => $offer->deliveryFromLabel(),
                ];
            }

            $groups[] = [
                'shop_name' => $group['shop'],
                'location_name' => $group['location'],
                'location_address' => $group['address'],
                'location_city' => $group['city'],
                'lines' => $lines,
            ];
        }

        $missing = array_map(
            static fn (array $item): array => [
                'area' => $item['area']->value,
                'catalog_id' => $item['id'],
                'name' => $item['name'],
                'wanted_qty' => (int) $item['wanted'],
            ],
            $shopping->missing,
        );

        return [
            'city' => $shopping->city,
            'groups' => $groups,
            'missing' => $missing,
        ];
    }

    /** @return array<string, mixed> */
    public static function compatibility(CompatibilityReport $report): array
    {
        $verdict = $report->verdict();

        return [
            'assessed' => $report->assessed,
            'verdict' => $verdict->value,
            'verdict_label' => $verdict->label(),
            'unknown_count' => $report->unknown,
            'counts' => [
                'conflict' => $report->count(Severity::Conflict),
                'warning' => $report->count(Severity::Warning),
                'info' => $report->count(Severity::Info),
            ],
            'findings' => array_map(
                static fn (Finding $finding): array => self::finding($finding),
                $report->findings,
            ),
            'rows' => array_map(
                static fn (CheckRow $row): array => [
                    'check' => $row->check->value,
                    'checked' => $row->checked,
                    'no_data' => $row->noData,
                ],
                $report->rows,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public static function finding(Finding $finding): array
    {
        return [
            'key' => $finding->key(),
            'check' => $finding->check->value,
            'severity' => $finding->severity->value,
            'ids' => $finding->ids,
            'text' => $finding->text,
            'evidence' => array_map(
                static fn (Evidence $evidence): array => MobileAquariumPayload::evidence($evidence),
                $finding->evidence,
            ),
        ];
    }
}
