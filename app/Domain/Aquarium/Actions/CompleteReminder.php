<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\Aquarium\Validation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompleteReminder
{
    public function __construct(private Access $access) {}

    /**
     * Wykonuje wskazane wystąpienie idempotentnie (także po `Idempotency-Key`):
     * cykliczne tworzy dokładnie jedno następne wystąpienie (termin + interwał), jednorazowe zamyka przypomnienie.
     */
    public function handle(User $actor, int $occurrenceId, ?string $idempotencyKey = null): ReminderOccurrence
    {
        $key = $this->normalizeIdempotencyKey($idempotencyKey);
        $reminderId = $this->access->editableOccurrence($actor, $occurrenceId)->reminder_id;

        return DB::transaction(function () use ($actor, $reminderId, $occurrenceId, $key): ReminderOccurrence {
            $reminder = Reminder::lockForUpdate()->findOrFail($reminderId);

            if ($key !== null) {
                $replayed = $reminder->occurrences()
                    ->where('idempotency_key', $key)
                    ->first();
                if ($replayed instanceof ReminderOccurrence) {
                    return $replayed;
                }
            }

            $occurrence = ReminderOccurrence::lockForUpdate()->findOrFail($occurrenceId);

            return $this->completeOccurrence($actor, $reminder, $occurrence, $key);
        }, attempts: 3);
    }

    /**
     * Wykonuje najbliższe oczekujące wystąpienie wskazanego przypomnienia idempotentnie po `Idempotency-Key`.
     */
    public function handleForReminder(User $actor, int $reminderId, ?string $idempotencyKey = null): ReminderOccurrence
    {
        $key = $this->normalizeIdempotencyKey($idempotencyKey);
        $this->access->editableReminder($actor, $reminderId);

        return DB::transaction(function () use ($actor, $reminderId, $key): ReminderOccurrence {
            $reminder = Reminder::lockForUpdate()->findOrFail($reminderId);

            if ($key !== null) {
                $replayed = $reminder->occurrences()
                    ->where('idempotency_key', $key)
                    ->first();
                if ($replayed instanceof ReminderOccurrence) {
                    return $replayed;
                }
            }

            if ($reminder->state !== Reminder::ACTIVE) {
                throw ValidationException::withMessages(['form' => 'To przypomnienie jest już zakończone lub anulowane.']);
            }

            $occurrence = $reminder->occurrences()
                ->where('state', ReminderOccurrence::PENDING)
                ->orderBy('due_on')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $occurrence instanceof ReminderOccurrence) {
                throw ValidationException::withMessages(['form' => 'To przypomnienie nie ma oczekującego terminu do wykonania.']);
            }

            return $this->completeOccurrence($actor, $reminder, $occurrence, $key);
        }, attempts: 3);
    }

    private function completeOccurrence(
        User $actor,
        Reminder $reminder,
        ReminderOccurrence $occurrence,
        ?string $idempotencyKey,
    ): ReminderOccurrence {
        if ($occurrence->state === ReminderOccurrence::DONE) {
            return $occurrence;
        }
        if ($reminder->state !== Reminder::ACTIVE) {
            throw ValidationException::withMessages(['form' => 'To przypomnienie zostało anulowane.']);
        }

        $occurrence->update([
            'state' => ReminderOccurrence::DONE,
            'completed_at' => now(),
            'completed_by' => $actor->id,
            'idempotency_key' => $idempotencyKey,
        ]);

        if ($reminder->interval_days === null) {
            $reminder->update(['state' => Reminder::COMPLETED, 'version' => $reminder->version + 1]);
        } else {
            $reminder->occurrences()->firstOrCreate([
                'due_on' => $occurrence->due_on->copy()->addDays($reminder->interval_days)->toDateString(),
            ]);
        }

        return $occurrence;
    }

    private function normalizeIdempotencyKey(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        Validation::validate(
            ['idempotency_key' => $trimmed],
            ['idempotency_key' => ['string', 'max:64']],
            ['idempotency_key' => 'klucz operacji'],
        );

        return $trimmed;
    }
}
