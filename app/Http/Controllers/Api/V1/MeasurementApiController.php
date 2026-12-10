<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\BuildMeasurementTrends;
use App\Domain\Aquarium\Actions\BuildWaterHints;
use App\Domain\Aquarium\Actions\ListMeasurements;
use App\Domain\Aquarium\Actions\SaveMeasurement;
use App\Domain\Aquarium\Data\MeasurementData;
use App\Domain\Aquarium\MeasurementWarnings;
use App\Domain\Aquarium\Models\CalibrationStatus;
use App\Domain\Aquarium\Models\Measurement;
use App\Domain\Aquarium\Models\MeasurementMethod;
use App\Domain\Aquarium\Models\MeasurementSource;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class MeasurementApiController
{
    public function index(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        ListMeasurements $list,
        MeasurementWarnings $warnings,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $aquariumAccess->tank($user, $tank, Feature::MeasurementHistory);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::MeasurementHistory,
                fallbackMessage: $e->getMessage(),
            );
        }

        $historyDaysLimit = $aquariumAccess->measurementHistoryDays($user);
        $fullHistory = $historyDaysLimit === null;
        $maxLimit = 200;
        $requestedLimit = $request->query('limit');
        $limit = is_numeric($requestedLimit) && (int) $requestedLimit >= 1
            ? min($maxLimit, (int) $requestedLimit)
            : $maxLimit;

        $measurements = $list->handle($user, $tank, $limit);
        $hasOlderMeasurements = $list->hasOlderMeasurements($user, $tank);

        return new JsonResponse([
            'data' => $measurements
                ->map(static fn (Measurement $measurement): array => MobileAquariumPayload::measurement($measurement, $warnings))
                ->values()
                ->all(),
            'meta' => [
                'full_history' => $fullHistory,
                'history_days_limit' => $historyDaysLimit,
                'has_older_measurements' => $hasOlderMeasurements,
                'limit' => $limit,
                'pro_message' => $historyDaysLimit !== null ? $aquariumAccess->measurementHistoryProMessage($historyDaysLimit) : null,
            ],
        ]);
    }

    public function store(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        SaveMeasurement $saveMeasurement,
        BuildWaterHints $buildWaterHints,
        MeasurementWarnings $warnings,
        ResolveAccess $resolveAccess,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $aquariumAccess->editableTank($user, $tank, Feature::MeasurementWrite);
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::MeasurementWrite)) {
                return ApiError::response($request, 403, 'tank_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::MeasurementWrite,
                fallbackMessage: $e->getMessage(),
            );
        }

        $config = MobileApiContext::config($settings);
        $maxPastDays = max(1, (int) ($config['measurement_max_past_days'] ?? 365));
        $maxFutureDays = max(0, (int) ($config['measurement_max_future_days'] ?? 1));
        $now = now()->utc();
        $minMeasuredAt = $now->copy()->subDays($maxPastDays)->startOfSecond();
        $maxMeasuredAt = $now->copy()->addDays($maxFutureDays)->endOfSecond();

        /** @var array{measured_at?: string|null, method?: string|null, source?: string|null, calibration_status?: string|null, device_sensor_id?: string|null, idempotency_key?: string|null} $meta */
        $meta = $request->validate([
            'measured_at' => [
                'bail',
                'nullable',
                'date',
                static function (string $attribute, mixed $value, Closure $fail) use ($minMeasuredAt, $maxMeasuredAt, $maxPastDays, $maxFutureDays): void {
                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }

                    $parsed = Carbon::parse($value)->utc();
                    if ($parsed->lt($minMeasuredAt)) {
                        $daysLabel = $maxPastDays === 1 ? '1 dzień' : "{$maxPastDays} dni";
                        $fail("Data pomiaru nie może być wcześniejsza niż {$daysLabel} wstecz.");

                        return;
                    }

                    if ($parsed->gt($maxMeasuredAt)) {
                        $fail($maxFutureDays === 0
                            ? 'Data pomiaru nie może być z przyszłości.'
                            : 'Data pomiaru nie może być późniejsza niż '.($maxFutureDays === 1 ? '1 dzień' : "{$maxFutureDays} dni").' w przód.');
                    }
                },
            ],
            'method' => ['nullable', Rule::enum(MeasurementMethod::class)],
            'source' => ['nullable', Rule::enum(MeasurementSource::class)],
            'calibration_status' => ['nullable', Rule::enum(CalibrationStatus::class)],
            'device_sensor_id' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'values' => ['sometimes', 'array'],
        ], [
            'measured_at.date' => 'Pole „Data pomiaru” musi być poprawną datą.',
            'method.enum' => 'Wybierz poprawną metodę pomiaru.',
            'source.enum' => 'Wybierz poprawne źródło pomiaru.',
            'calibration_status.enum' => 'Wybierz poprawny status kalibracji.',
        ]);

        $rawValues = $request->input('values');
        $valuesBag = is_array($rawValues) ? $rawValues : [];
        $values = [];
        foreach (array_keys(Measurement::LABELS) as $param) {
            $raw = array_key_exists($param, $valuesBag) ? $valuesBag[$param] : $request->input($param);
            if ($raw === null || $raw === '') {
                $values[$param] = null;
            } elseif (is_int($raw) || is_float($raw) || is_string($raw)) {
                $values[$param] = (string) $raw;
            } else {
                $values[$param] = '__invalid__';
            }
        }

        $measuredAt = isset($meta['measured_at']) && $meta['measured_at'] !== ''
            ? Carbon::parse($meta['measured_at'])->utc()
            : now()->utc();
        $headerKey = $request->header('Idempotency-Key');
        $idempotencyKey = $meta['idempotency_key'] ?? (is_string($headerKey) && trim($headerKey) !== '' ? trim($headerKey) : null);

        $dto = new MeasurementData(
            measuredAt: $measuredAt,
            values: $values,
            method: isset($meta['method']) && $meta['method'] !== '' ? MeasurementMethod::from($meta['method']) : null,
            idempotencyKey: $idempotencyKey,
            source: isset($meta['source']) && $meta['source'] !== '' ? MeasurementSource::from($meta['source']) : MeasurementSource::Manual,
            calibrationStatus: isset($meta['calibration_status']) && $meta['calibration_status'] !== ''
                ? CalibrationStatus::from($meta['calibration_status'])
                : null,
            deviceSensorId: $meta['device_sensor_id'] ?? null,
        );

        $measurement = $saveMeasurement->handle($user, $tank, $dto);
        $status = $measurement->wasRecentlyCreated ? 201 : 200;
        $report = $aquariumAccess->allows($user, Feature::WaterHints)
            ? $buildWaterHints->handle($user, $tank)
            : null;

        return new JsonResponse([
            'data' => [
                'measurement' => MobileAquariumPayload::measurement($measurement, $warnings),
                'water_hints' => MobileAquariumPayload::waterHints($report, $warnings),
            ],
        ], $status);
    }

    public function waterHints(
        Request $request,
        int $tank,
        BuildWaterHints $buildWaterHints,
        MeasurementWarnings $warnings,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $report = $buildWaterHints->handle($user, $tank);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::WaterHints,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => MobileAquariumPayload::waterHints($report, $warnings),
        ]);
    }

    public function trends(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        BuildMeasurementTrends $buildTrends,
        ResolveAccess $resolveAccess,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $aquariumAccess->tank($user, $tank, Feature::MeasurementTrends);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::MeasurementTrends,
                fallbackMessage: $e->getMessage(),
            );
        }

        /** @var array{windows_days: list<int>} $trendsConfig */
        $trendsConfig = $settings->get(SettingKey::MeasurementTrends);
        $availableWindows = $trendsConfig['windows_days'];

        $daysRaw = $request->query('days');
        $windowDays = null;
        if ($daysRaw !== null && $daysRaw !== '') {
            /** @var array{days: int|string} $validated */
            $validated = $request->validate([
                'days' => ['integer', Rule::in($availableWindows)],
            ], [
                'days.integer' => 'Parametr „days” musi być liczbą całkowitą.',
                'days.in' => 'Parametr „days” musi być jednym z dostępnych okien: '.implode(', ', $availableWindows).'.',
            ]);
            $windowDays = (int) $validated['days'];
        }

        $report = $buildTrends->handle($user, $tank, $windowDays);

        return new JsonResponse([
            'data' => MobileAquariumPayload::trends($report),
        ]);
    }
}
