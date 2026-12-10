<?php

namespace App\Domain\Analytics\Actions;

use App\Domain\Analytics\Data\RecordEventData;
use App\Domain\Analytics\Models\AnalyticsEvent;
use App\Domain\Analytics\Models\FunnelEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Zapisuje zdarzenie telemetryczne z listy dozwolonych nazw i kluczy wyłącznie po zgodzie na statystyki. */
class RecordEvent
{
    /** @var list<string> */
    public const ALLOWED_PROPERTY_KEYS = [
        'mode',
        'area',
        'account_type',
        'offer_id',
        'shop_id',
        'orders_count',
        'plan',
        'source',
        'step',
        'screen',
    ];

    public const SESSION_ID_REGEX = '/^[A-Za-z0-9._-]{8,64}$/';

    public const MAX_PROPERTIES = 10;

    public const MAX_PROPERTY_STRING_LENGTH = 64;

    public const MAX_BATCH_SIZE = 20;

    public function handle(RecordEventData $data): ?AnalyticsEvent
    {
        if (! $data->consentStatistics) {
            return null;
        }

        $attributes = $this->prepareAttributes($data);

        return AnalyticsEvent::create($attributes);
    }

    /**
     * Zapisuje partię zdarzeń atomowo po pełnej walidacji.
     *
     * @param  list<RecordEventData>  $items
     */
    public function handleBatch(array $items): int
    {
        if (count($items) > self::MAX_BATCH_SIZE) {
            throw ValidationException::withMessages([
                'events' => 'Jednorazowo można wysłać maksymalnie '.self::MAX_BATCH_SIZE.' zdarzeń.',
            ]);
        }

        $rows = [];
        foreach ($items as $index => $item) {
            if (! $item->consentStatistics) {
                continue;
            }

            $rows[] = $this->prepareAttributes($item, "events.{$index}.");
        }

        if ($rows === []) {
            return 0;
        }

        DB::transaction(static function () use ($rows): void {
            foreach ($rows as $row) {
                AnalyticsEvent::create($row);
            }
        });

        return count($rows);
    }

    /**
     * @return array{
     *     event_name: string,
     *     occurred_at: Carbon,
     *     session_id: string,
     *     user_id: int|null,
     *     channel: string,
     *     app_version: string|null,
     *     properties: array<string, scalar|null>|null
     * }
     */
    private function prepareAttributes(RecordEventData $data, string $prefix = ''): array
    {
        $errors = [];

        $eventName = trim($data->eventName);
        if (FunnelEvent::tryFrom($eventName) === null) {
            $errors[$prefix.'event_name'][] = 'Nieznana nazwa zdarzenia telemetrycznego.';
        }

        $sessionId = trim($data->sessionId);
        if ($sessionId === '' || preg_match(self::SESSION_ID_REGEX, $sessionId) !== 1) {
            $errors[$prefix.'session_id'][] = 'Nieprawidłowy identyfikator sesji telemetrycznej.';
        }

        $appVersion = $data->appVersion !== null ? trim($data->appVersion) : null;
        if ($appVersion === '') {
            $appVersion = null;
        }
        if ($appVersion !== null && mb_strlen($appVersion) > 32) {
            $errors[$prefix.'app_version'][] = 'Wersja aplikacji może mieć maksymalnie 32 znaki.';
        }

        $normalizedProperties = $this->validateProperties($data->properties, $prefix, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $occurredAt = $data->occurredAt !== null
            ? Carbon::instance($data->occurredAt)->copy()->utc()
            : now()->utc();

        return [
            'event_name' => $eventName,
            'occurred_at' => $occurredAt,
            'session_id' => $sessionId,
            'user_id' => $data->userId,
            'channel' => $data->channel->value,
            'app_version' => $appVersion,
            'properties' => $normalizedProperties === [] ? null : $normalizedProperties,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @param  array<string, list<string>>  $errors
     * @return array<string, scalar|null>
     */
    private function validateProperties(array $properties, string $prefix, array &$errors): array
    {
        if (count($properties) > self::MAX_PROPERTIES) {
            $errors[$prefix.'properties'][] = 'Zdarzenie może zawierać maksymalnie '.self::MAX_PROPERTIES.' właściwości.';

            return [];
        }

        $clean = [];
        foreach ($properties as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_PROPERTY_KEYS, true)) {
                $errors[$prefix.'properties'][] = 'Niedozwolony klucz właściwości zdarzenia.';

                continue;
            }

            if ($value === null || is_bool($value) || is_int($value)) {
                $clean[$key] = $value;

                continue;
            }

            if (is_float($value)) {
                if (! is_finite($value)) {
                    $errors[$prefix.'properties.'.$key][] = 'Nieprawidłowa wartość właściwości zdarzenia.';

                    continue;
                }
                $clean[$key] = $value;

                continue;
            }

            if (is_string($value)) {
                $trimmed = trim($value);
                if (mb_strlen($trimmed) > self::MAX_PROPERTY_STRING_LENGTH || str_contains($trimmed, '@')) {
                    $errors[$prefix.'properties.'.$key][] = 'Nieprawidłowa wartość tekstowa właściwości zdarzenia.';

                    continue;
                }
                $clean[$key] = $trimmed;

                continue;
            }

            $errors[$prefix.'properties.'.$key][] = 'Wartość właściwości musi być wartością prostą.';
        }

        return $clean;
    }
}
