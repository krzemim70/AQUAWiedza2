<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Data\ReminderData;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CreateReminder
{
    public function __construct(private Access $access) {}

    /** Zapisuje przypomnienie razem z pierwszym wystąpieniem; sprawdza limit aktywnych przypomnień pod blokadą konta. */
    public function handle(User $actor, int $tankId, ReminderData $data): Reminder
    {
        $this->access->tank($actor, $tankId, Feature::Reminders);
        $a = $data->attributes();

        return DB::transaction(function () use ($actor, $tankId, $a): Reminder {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $tank = $this->access->tank($actor, $tankId, Feature::Reminders, forUpdate: true);
            Gate::forUser($actor)->authorize('create', [Reminder::class, $tank]);

            $reminder = $tank->reminders()->create([
                'type' => $a['type'],
                'label' => $a['label'],
                'starts_on' => $a['due_on'],
                'interval_days' => $a['interval_days'],
            ]);
            $reminder->occurrences()->create(['due_on' => $a['due_on']]);

            return $reminder;
        }, attempts: 3);
    }
}
