<?php

namespace App\Http\Api;

use App\Domain\Advisor\Engine\Evidence;
use App\Domain\Advisor\Engine\WaterHints\Hint;
use App\Domain\Aquarium\Data\MeasurementTrendsReport;
use App\Domain\Aquarium\Data\ParameterTrend;
use App\Domain\Aquarium\Data\TrendPoint;
use App\Domain\Aquarium\Data\WaterHintProduct;
use App\Domain\Aquarium\Data\WaterHintsReport;
use App\Domain\Aquarium\MeasurementWarnings;
use App\Domain\Aquarium\Models\Measurement;
use App\Domain\Aquarium\Models\MeasurementMethod;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Formatuje zasoby modułu Aquarium na odpowiedzi JSON (snake_case, liczby jako liczby, daty ISO 8601 UTC). */
final class MobileAquariumPayload
{
    public static function isoUtc(?DateTimeInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Carbon::instance($value)->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** @return array<string, float|null> */
    public static function measurementValues(Measurement $measurement): array
    {
        $values = [];
        foreach (array_keys(Measurement::LABELS) as $param) {
            $raw = $measurement->getAttribute($param);
            $values[$param] = is_numeric($raw) ? (float) $raw : null;
        }

        return $values;
    }

    /** @return array<string, mixed>|null */
    public static function measurementSummary(?Measurement $measurement): ?array
    {
        if ($measurement === null) {
            return null;
        }

        return [
            'id' => (int) $measurement->id,
            'measured_at' => self::isoUtc($measurement->measured_at),
            'method' => $measurement->method?->value,
            'values' => self::measurementValues($measurement),
        ];
    }

    /** @return array<string, mixed> */
    public static function measurement(Measurement $measurement, MeasurementWarnings $warnings): array
    {
        return [
            'id' => (int) $measurement->id,
            'tank_id' => (int) $measurement->tank_id,
            'measured_at' => self::isoUtc($measurement->measured_at),
            'source' => $measurement->source->value,
            'method' => $measurement->method?->value,
            'calibration_status' => $measurement->calibration_status?->value,
            'device_sensor_id' => $measurement->device_sensor_id,
            'idempotency_key' => $measurement->idempotency_key,
            'values' => self::measurementValues($measurement),
            'warnings' => $warnings->for($measurement),
        ];
    }

    /** @return array<string, mixed> */
    public static function tankSummary(Tank $tank, bool $readOnly = false, ?string $readOnlyMessage = null): array
    {
        $latest = $tank->relationLoaded('latestMeasurement') ? $tank->latestMeasurement : null;

        return [
            'id' => (int) $tank->id,
            'name' => $tank->name,
            'type' => $tank->type->value,
            'volume_liters' => $tank->volume_liters === null ? null : (int) $tank->volume_liters,
            'size_band' => $tank->size_band?->value,
            'size_band_label' => $tank->size_band?->label(),
            'read_only' => $readOnly,
            'read_only_message' => $readOnly ? $readOnlyMessage : null,
            'latest_measurement' => self::measurementSummary($latest),
        ];
    }

    /** @return array<string, mixed> */
    public static function tankDetail(Tank $tank, Catalog $catalog, bool $readOnly = false, ?string $readOnlyMessage = null): array
    {
        $livestockRows = $tank->livestock->sortBy('id')->values();
        $equipmentRows = $tank->equipment->sortBy('id')->values();

        $faunaIds = [];
        $floraIds = [];
        foreach ($livestockRows as $row) {
            if ($row->area === Area::Fauna) {
                $faunaIds[] = $row->catalog_id;
            } elseif ($row->area === Area::Flora) {
                $floraIds[] = $row->catalog_id;
            }
        }
        $faunaLabels = $catalog->labels(Area::Fauna, $faunaIds);
        $floraLabels = $catalog->labels(Area::Flora, $floraIds);

        $equipmentIds = [];
        foreach ($equipmentRows as $row) {
            if ($row->area === Area::Equipment) {
                $equipmentIds[] = $row->catalog_id;
            }
        }
        $equipmentLabels = $catalog->labels(Area::Equipment, $equipmentIds);

        $livestock = [];
        foreach ($livestockRows as $row) {
            $name = match ($row->area) {
                Area::Fauna => $faunaLabels[$row->catalog_id] ?? null,
                Area::Flora => $floraLabels[$row->catalog_id] ?? null,
                default => null,
            };
            $livestock[] = [
                'id' => (int) $row->id,
                'area' => $row->area->value,
                'catalog_id' => $row->catalog_id,
                'name' => $name,
                'quantity' => (int) $row->quantity,
            ];
        }

        $equipment = [];
        foreach ($equipmentRows as $row) {
            $equipment[] = [
                'id' => (int) $row->id,
                'area' => $row->area->value,
                'catalog_id' => $row->catalog_id,
                'name' => $equipmentLabels[$row->catalog_id] ?? null,
                'quantity' => (int) $row->quantity,
                'installed_on' => $row->installed_on?->toDateString(),
            ];
        }

        return [
            ...self::tankSummary($tank, $readOnly, $readOnlyMessage),
            'fish_size_band' => $tank->fish_size_band?->value,
            'temp_band' => $tank->temp_band?->value,
            'ph_band' => $tank->ph_band?->value,
            'notes' => $tank->notes,
            'created_at' => self::isoUtc($tank->created_at),
            'updated_at' => self::isoUtc($tank->updated_at),
            'livestock' => $livestock,
            'equipment' => $equipment,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function waterHints(?WaterHintsReport $report, MeasurementWarnings $warnings): ?array
    {
        if ($report === null) {
            return null;
        }

        return [
            'measurement' => self::measurement($report->measurement, $warnings),
            'age_in_days' => $report->ageInDays,
            'stale' => $report->stale,
            'hints' => array_map(
                static fn (Hint $hint): array => [
                    'parameter' => $hint->parameter,
                    'message' => $hint->message,
                    'review_stock' => $hint->reviewStock,
                    'product_direction' => $hint->productDirection,
                    'product_block_reason' => $report->productBlockReasonsByParameter[$hint->parameter]
                        ?? $hint->productBlockReason,
                    'product' => isset($report->productsByParameter[$hint->parameter])
                        ? self::waterHintProduct($report->productsByParameter[$hint->parameter])
                        : null,
                    'evidence' => array_map(
                        static fn (Evidence $evidence): array => self::evidence($evidence),
                        $hint->evidence,
                    ),
                ],
                $report->hints,
            ),
            'product' => $report->product !== null ? self::waterHintProduct($report->product) : null,
            'product_block_reason' => $report->productBlockReason,
        ];
    }

    /** @return array<string, mixed> */
    public static function trends(MeasurementTrendsReport $report): array
    {
        return [
            'window_days' => $report->windowDays,
            'available_windows' => $report->availableWindows,
            'min_points' => $report->minPoints,
            'trends' => array_map(
                static fn (ParameterTrend $item): array => [
                    'parameter' => $item->parameter,
                    'label' => $item->label,
                    'point_count' => $item->trend->pointCount,
                    'min_points' => $item->trend->minPoints,
                    'enough_data' => $item->trend->enoughData,
                    'first_value' => $item->trend->firstValue,
                    'last_value' => $item->trend->lastValue,
                    'delta' => $item->trend->delta,
                    'rate_per_day' => $item->trend->ratePerDay,
                    'mixed_methods' => $item->trend->mixedMethods,
                    'has_unspecified_method' => $item->trend->hasUnspecifiedMethod,
                    'methods' => array_map(
                        static fn (MeasurementMethod $method): string => $method->value,
                        $item->trend->methods,
                    ),
                    'status_message' => $item->trend->statusMessage,
                    'has_stock_range_support' => $item->hasStockRangeSupport,
                    'stock_ranges' => $item->stockRanges,
                    'points' => array_map(
                        static fn (TrendPoint $point): array => [
                            'measured_at' => self::isoUtc($point->measuredAt),
                            'value' => $point->value,
                            'method' => $point->method?->value,
                        ],
                        $item->trend->points,
                    ),
                    'rows' => array_map(
                        static fn (array $row): array => [
                            'measured_at' => self::isoUtc($row['measured_at']),
                            'value' => (float) $row['value'],
                            'method_label' => $row['method_label'],
                            'warnings' => $row['warnings'],
                        ],
                        $item->rows,
                    ),
                ],
                $report->trends,
            ),
        ];
    }

    /** @param  array<string, mixed>  $context */
    public static function denyAccess(
        Request $request,
        ResolveAccess $access,
        User $user,
        Feature $feature,
        array $context = [],
        ?string $fallbackMessage = null,
    ): JsonResponse {
        $decision = $access->handle($user, $feature, $context);
        $code = $decision->allowed ? 'forbidden' : $decision->reason;
        $message = $fallbackMessage !== null && $fallbackMessage !== ''
            ? $fallbackMessage
            : ($decision->message ?? 'Brak uprawnień do wykonania tej operacji.');

        return ApiError::response($request, 403, $code, $message);
    }

    /** @return array<string, mixed> */
    private static function waterHintProduct(WaterHintProduct $product): array
    {
        return [
            'name' => $product->name,
            'area' => Area::Care->value,
            'catalog_id' => $product->evidence->recordId,
            'source_label' => $product->sourceLabel,
            'source_ref' => $product->sourceRef,
            'evidence' => self::evidence($product->evidence),
        ];
    }

    /** @return array<string, mixed> */
    public static function evidence(Evidence $evidence): array
    {
        return [
            'column' => $evidence->column,
            'value' => $evidence->value,
            'record_id' => $evidence->recordId,
            'batch' => $evidence->batch,
            'source' => $evidence->source,
            'text' => $evidence->text(),
        ];
    }
}
