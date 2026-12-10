<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Reminder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CancelReminder
{
    public function __construct(private Access $access) {}

    public function handle(User $actor, int $reminderId): void
    {
        $reminder = $this->access->reminder($actor, $reminderId);
        Gate::forUser($actor)->authorize('cancel', $reminder);

        DB::transaction(function () use ($reminderId) {
            $reminder = Reminder::lockForUpdate()->findOrFail($reminderId);
            if ($reminder->state === Reminder::ACTIVE) {
                $reminder->update(['state' => Reminder::CANCELLED, 'version' => $reminder->version + 1]);
            }
        });
    }
}
