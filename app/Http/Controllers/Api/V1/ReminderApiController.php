<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\CancelReminder;
use App\Domain\Aquarium\Actions\CompleteReminder;
use App\Domain\Aquarium\Actions\CreateReminder;
use App\Domain\Aquarium\Actions\SuggestReminders;
use App\Domain\Aquarium\Actions\UpcomingReminders;
use App\Domain\Aquarium\Actions\UpdateReminder;
use App\Domain\Aquarium\Data\ReminderData;
use App\Domain\Aquarium\Data\ReminderHint;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Adapter API v1 dla przypomnień i kalendarza badań (te same limity Free/Pro i Polityki co w WWW). */
class ReminderApiController
{
    public function indexAll(
        Request $request,
        Access $aquariumAccess,
        UpcomingReminders $upcoming,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{tank_id?: int|string|null} $tankFilter */
        $tankFilter = $request->validate([
            'tank_id' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ], [
            'tank_id.integer' => 'Parametr „tank_id” musi być liczbą całkowitą.',
            'tank_id.min' => 'Parametr „tank_id” musi być liczbą dodatnią.',
            'tank_id.max' => 'Parametr „tank_id” jest poza dopuszczalnym zakresem.',
        ]);

        $tankId = isset($tankFilter['tank_id']) && $tankFilter['tank_id'] !== ''
            ? (int) $tankFilter['tank_id']
            : null;
        [$from, $to, $includeCompleted] = $this->parseCalendarRange($request);

        try {
            $tankModel = $tankId !== null
                ? $aquariumAccess->tank($user, $tankId, Feature::Reminders)
                : null;
            $occurrences = $upcoming->handle($user, $tankId, $from, $to, $includeCompleted);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        $meta = [
            'active_count' => $aquariumAccess->activeReminderCount($user),
            'reminder_limit' => $aquariumAccess->reminderLimit($user),
            'from' => $from,
            'to' => $to,
        ];

        if ($tankModel instanceof Tank) {
            $meta['can_add'] = Gate::forUser($user)->allows('create', [Reminder::class, $tankModel]);
            $meta['tank_read_only'] = ! Gate::forUser($user)->allows('update', $tankModel);
        }

        return new JsonResponse([
            'data' => $occurrences
                ->map(static fn (ReminderOccurrence $occ): array => self::occurrencePayload($user, $occ))
                ->values()
                ->all(),
            'meta' => $meta,
        ]);
    }

    public function index(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        UpcomingReminders $upcoming,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        [$from, $to, $includeCompleted] = $this->parseCalendarRange($request);

        try {
            $tankModel = $aquariumAccess->tank($user, $tank, Feature::Reminders);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        $occurrences = $upcoming->handle($user, $tank, $from, $to, $includeCompleted);
        $createDecision = Gate::forUser($user)->inspect('create', [Reminder::class, $tankModel]);
        $tankUpdate = Gate::forUser($user)->inspect('update', $tankModel);

        return new JsonResponse([
            'data' => $occurrences
                ->map(static fn (ReminderOccurrence $occ): array => self::occurrencePayload($user, $occ))
                ->values()
                ->all(),
            'meta' => [
                'active_count' => $aquariumAccess->activeReminderCount($user),
                'reminder_limit' => $aquariumAccess->reminderLimit($user),
                'can_add' => $createDecision->allowed(),
                'tank_read_only' => ! $tankUpdate->allowed(),
                'from' => $from,
                'to' => $to,
            ],
        ]);
    }

    public function storeForTank(
        Request $request,
        CreateReminder $createReminder,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        /** @var array{tank_id: int|string} $validated */
        $validated = $request->validate([
            'tank_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ], [
            'tank_id.required' => 'Wybierz zbiornik.',
            'tank_id.integer' => 'Identyfikator zbiornika musi być liczbą całkowitą.',
            'tank_id.min' => 'Identyfikator zbiornika musi być liczbą dodatnią.',
            'tank_id.max' => 'Identyfikator zbiornika jest poza dopuszczalnym zakresem.',
        ]);

        return $this->store($request, (int) $validated['tank_id'], $createReminder, $aquariumAccess, $resolveAccess);
    }

    public function store(
        Request $request,
        int $tank,
        CreateReminder $createReminder,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $payload = $request->all();
        $data = new ReminderData(
            type: $this->stringInput($payload['type'] ?? null),
            label: $this->nullableStringInput($payload['label'] ?? null),
            dueOn: $this->stringInput($payload['due_on'] ?? null),
            intervalDays: $this->nullableScalarString($payload['interval_days'] ?? null),
        );

        try {
            $reminder = $createReminder->handle($user, $tank, $data);
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankView)) {
                $tankModel = Tank::ownedBy($user)->find($tank);
                if ($tankModel instanceof Tank && $aquariumAccess->isTankReadOnly($user, $tankModel)) {
                    return ApiError::response($request, 403, 'tank_read_only', $e->getMessage());
                }
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                ['reminder_count' => $aquariumAccess->activeReminderCount($user)],
                $e->getMessage(),
            );
        }

        $reminder->load('tank');
        $pending = $reminder->occurrences()->where('state', ReminderOccurrence::PENDING)->orderBy('id')->first();

        return new JsonResponse([
            'data' => self::reminderPayload($user, $reminder, $pending),
        ], 201);
    }

    public function update(
        Request $request,
        int $reminder,
        UpdateReminder $updateReminder,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $existing = $aquariumAccess->reminder($user, $reminder);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        $payload = $request->all();
        if (array_key_exists('version', $payload) && $payload['version'] !== null) {
            $request->validate([
                'version' => ['integer', 'min:1', 'max:2147483647'],
            ], [
                'version.integer' => 'Pole „version” musi być liczbą całkowitą.',
                'version.min' => 'Pole „version” musi być liczbą dodatnią.',
                'version.max' => 'Pole „version” jest poza dopuszczalnym zakresem.',
            ]);
        }

        $pendingDue = $existing->occurrences()->where('state', ReminderOccurrence::PENDING)->first()?->due_on;
        $data = new ReminderData(
            type: array_key_exists('type', $payload) ? $this->stringInput($payload['type']) : $existing->type->value,
            label: array_key_exists('label', $payload) ? $this->nullableStringInput($payload['label']) : $existing->label,
            dueOn: array_key_exists('due_on', $payload) ? $this->stringInput($payload['due_on']) : ($pendingDue ?? $existing->starts_on)->toDateString(),
            intervalDays: array_key_exists('interval_days', $payload)
                ? $this->nullableScalarString($payload['interval_days'])
                : ($existing->interval_days !== null ? (string) $existing->interval_days : null),
            version: array_key_exists('version', $payload) && $payload['version'] !== null
                ? (int) $payload['version']
                : $existing->version,
        );

        try {
            $updated = $updateReminder->handle($user, $reminder, $data);
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::Reminders)) {
                $code = $aquariumAccess->isTankReadOnly($user, $existing->tank) ? 'tank_read_only' : 'reminder_read_only';

                return ApiError::response($request, 403, $code, $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        $updated->load('tank');
        $pending = $updated->occurrences()->where('state', ReminderOccurrence::PENDING)->orderBy('id')->first();

        return new JsonResponse([
            'data' => self::reminderPayload($user, $updated, $pending),
        ]);
    }

    public function complete(
        Request $request,
        int $occurrence,
        CompleteReminder $completeReminder,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $idempotencyKey = $this->resolveIdempotencyKey($request);

        try {
            $existing = $aquariumAccess->occurrence($user, $occurrence);
            $completed = $completeReminder->handle($user, $occurrence, $idempotencyKey);
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::Reminders)) {
                $code = isset($existing) && $aquariumAccess->isTankReadOnly($user, $existing->reminder->tank)
                    ? 'tank_read_only'
                    : 'reminder_read_only';

                return ApiError::response($request, 403, $code, $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        return $this->completionResponse($user, $completed);
    }

    public function completeByReminder(
        Request $request,
        int $reminder,
        CompleteReminder $completeReminder,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $idempotencyKey = $this->resolveIdempotencyKey($request);

        try {
            $existing = $aquariumAccess->reminder($user, $reminder);
            $completed = $completeReminder->handleForReminder($user, $reminder, $idempotencyKey);
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::Reminders)) {
                $code = isset($existing) && $aquariumAccess->isTankReadOnly($user, $existing->tank)
                    ? 'tank_read_only'
                    : 'reminder_read_only';

                return ApiError::response($request, 403, $code, $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        return $this->completionResponse($user, $completed);
    }

    public function destroy(
        Request $request,
        int $reminder,
        CancelReminder $cancelReminder,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $cancelReminder->handle($user, $reminder);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Reminders,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => [
                'id' => $reminder,
                'cancelled' => true,
            ],
        ]);
    }

    public function suggestions(
        Request $request,
        SuggestReminders $suggestReminders,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        /** @var array{tank_id: int|string} $validated */
        $validated = $request->validate([
            'tank_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ], [
            'tank_id.required' => 'Wybierz zbiornik.',
            'tank_id.integer' => 'Parametr „tank_id” musi być liczbą całkowitą.',
            'tank_id.min' => 'Parametr „tank_id” musi być liczbą dodatnią.',
            'tank_id.max' => 'Parametr „tank_id” jest poza dopuszczalnym zakresem.',
        ]);

        return $this->tankSuggestions($request, (int) $validated['tank_id'], $suggestReminders, $resolveAccess);
    }

    public function tankSuggestions(
        Request $request,
        int $tank,
        SuggestReminders $suggestReminders,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $hints = $suggestReminders->handle($user, $tank);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ReminderSuggestions,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => array_map(
                static fn (ReminderHint $hint): array => [
                    'type' => $hint->type->value,
                    'label' => $hint->type->label(),
                    'sources' => array_map(
                        static fn (array $source): array => [
                            'name' => $source['name'],
                            'evidence' => MobileAquariumPayload::evidence($source['evidence']),
                        ],
                        $hint->sources,
                    ),
                ],
                $hints,
            ),
        ]);
    }

    private function completionResponse(User $user, ReminderOccurrence $completed): JsonResponse
    {
        $completed->loadMissing('reminder.tank');
        $next = $completed->reminder->occurrences()
            ->where('state', ReminderOccurrence::PENDING)
            ->orderBy('due_on')
            ->orderBy('id')
            ->with('reminder.tank')
            ->first();

        return new JsonResponse([
            'data' => [
                'completed' => true,
                'idempotent_replay' => ! $completed->wasChanged('state'),
                'occurrence' => self::occurrencePayload($user, $completed),
                'next_occurrence' => $next !== null ? self::occurrencePayload($user, $next) : null,
            ],
        ]);
    }

    /** @return array{0: string|null, 1: string|null, 2: bool} */
    private function parseCalendarRange(Request $request): array
    {
        /** @var array{from?: string|null, to?: string|null, include_completed?: bool|int|string|null} $validated */
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-01-01'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-01-01'],
            'include_completed' => ['nullable', 'boolean'],
        ], [
            'from.date_format' => 'Parametr „from” musi mieć format RRRR-MM-DD.',
            'from.after_or_equal' => 'Parametr „from” nie może być wcześniejszy niż 2000-01-01.',
            'from.before_or_equal' => 'Parametr „from” nie może być późniejszy niż 2100-01-01.',
            'to.date_format' => 'Parametr „to” musi mieć format RRRR-MM-DD.',
            'to.after_or_equal' => 'Parametr „to” nie może być wcześniejszy niż 2000-01-01.',
            'to.before_or_equal' => 'Parametr „to” nie może być późniejszy niż 2100-01-01.',
            'include_completed.boolean' => 'Parametr „include_completed” musi być wartością logiczną.',
        ]);

        $from = isset($validated['from']) && $validated['from'] !== '' ? $validated['from'] : null;
        $to = isset($validated['to']) && $validated['to'] !== '' ? $validated['to'] : null;

        if ($from !== null && $to !== null) {
            $fromDate = Carbon::createFromFormat('!Y-m-d', $from, 'UTC');
            $toDate = Carbon::createFromFormat('!Y-m-d', $to, 'UTC');

            if ($fromDate instanceof Carbon && $toDate instanceof Carbon) {
                if ($toDate->lt($fromDate)) {
                    throw ValidationException::withMessages([
                        'to' => ['Data końcowa zakresu nie może być wcześniejsza niż data początkowa.'],
                    ]);
                }

                if ($fromDate->diffInDays($toDate) > 366) {
                    throw ValidationException::withMessages([
                        'to' => ['Zakres dat kalendarza może obejmować maksymalnie 366 dni.'],
                    ]);
                }
            }
        }

        $includeCompleted = filter_var($validated['include_completed'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [$from, $to, $includeCompleted];
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        /** @var array{idempotency_key?: string|null} $validated */
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ], [
            'idempotency_key.string' => 'Klucz operacji musi być tekstem.',
            'idempotency_key.max' => 'Klucz operacji może mieć najwyżej 64 znaki.',
        ]);

        if (isset($validated['idempotency_key']) && trim($validated['idempotency_key']) !== '') {
            return trim($validated['idempotency_key']);
        }

        $headerKey = $request->header('Idempotency-Key');
        if (is_string($headerKey) && trim($headerKey) !== '') {
            $trimmed = trim($headerKey);
            if (mb_strlen($trimmed) > 64) {
                throw ValidationException::withMessages([
                    'idempotency_key' => ['Nagłówek Idempotency-Key może mieć najwyżej 64 znaki.'],
                ]);
            }

            return $trimmed;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function occurrencePayload(User $user, ReminderOccurrence $occurrence): array
    {
        $updateResponse = Gate::forUser($user)->inspect('update', $occurrence->reminder);

        return [
            'id' => (int) $occurrence->id,
            'reminder_id' => (int) $occurrence->reminder_id,
            'tank_id' => (int) $occurrence->reminder->tank_id,
            'type' => $occurrence->reminder->type->value,
            'label' => $occurrence->reminder->label,
            'title' => $occurrence->reminder->title(),
            'due_on' => $occurrence->due_on->toDateString(),
            'interval_days' => $occurrence->reminder->interval_days,
            'state' => $occurrence->state,
            'completed_at' => MobileAquariumPayload::isoUtc($occurrence->completed_at),
            'version' => (int) $occurrence->reminder->version,
            'read_only' => ! $updateResponse->allowed(),
            'read_only_message' => $updateResponse->allowed() ? null : $updateResponse->message(),
        ];
    }

    /** @return array<string, mixed> */
    private static function reminderPayload(User $user, Reminder $reminder, ?ReminderOccurrence $pending): array
    {
        $updateResponse = Gate::forUser($user)->inspect('update', $reminder);

        $dueOn = $pending !== null ? $pending->due_on : $reminder->starts_on;

        return [
            'id' => (int) $reminder->id,
            'tank_id' => (int) $reminder->tank_id,
            'type' => $reminder->type->value,
            'label' => $reminder->label,
            'title' => $reminder->title(),
            'due_on' => $dueOn->toDateString(),
            'occurrence_id' => $pending !== null ? (int) $pending->id : null,
            'interval_days' => $reminder->interval_days,
            'state' => $reminder->state,
            'version' => (int) $reminder->version,
            'read_only' => ! $updateResponse->allowed(),
            'read_only_message' => $updateResponse->allowed() ? null : $updateResponse->message(),
        ];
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

        return null;
    }

    private function nullableScalarString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value) || is_string($value)) {
            return (string) $value;
        }

        return '__invalid__';
    }
}
