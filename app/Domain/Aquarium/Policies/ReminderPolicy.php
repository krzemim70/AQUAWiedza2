<?php

namespace App\Domain\Aquarium\Policies;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia tworzenia, edycji, wykonania i anulowania przypomnień z uwzględnieniem limitu Free. */
class ReminderPolicy
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function create(User $actor, Tank $tank): Response
    {
        if ($tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego zbiornika.');
        }

        if ($this->access->isTankReadOnly($actor, $tank)) {
            return Response::deny($this->access->tankReadOnlyMessage($actor));
        }

        $decision = $this->resolveAccess->handle($actor, Feature::Reminders, [
            'reminder_count' => $this->access->activeReminderCount($actor),
        ]);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Osiągnięto limit przypomnień.');
    }

    public function update(User $actor, Reminder $reminder): Response
    {
        $tank = $reminder->relationLoaded('tank') ? $reminder->tank : $reminder->tank()->first();
        if (! $tank instanceof Tank || $tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego przypomnienia.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::Reminders);
        if (! $decision->allowed) {
            return Response::deny($decision->message ?? 'Brak dostępu do przypomnień.');
        }

        if ($this->access->isTankReadOnly($actor, $tank)) {
            return Response::deny($this->access->tankReadOnlyMessage($actor));
        }

        if ($this->access->isReminderReadOnly($actor, $reminder)) {
            return Response::deny($this->access->reminderReadOnlyMessage($actor));
        }

        return Response::allow();
    }

    public function cancel(User $actor, Reminder $reminder): Response
    {
        $tank = $reminder->relationLoaded('tank') ? $reminder->tank : $reminder->tank()->first();
        if (! $tank instanceof Tank || $tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego przypomnienia.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::Reminders);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do przypomnień.');
    }
}
