<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class UpcomingReminders
{
    public function __construct(private Access $access, private Settings $settings) {}

    /**
     * Zaległe i najbliższe wystąpienia w horyzoncie z ustawień lub w zadanym zakresie dat kalendarza
     * (daty z precyzją dnia, doba w strefie wyświetlania).
     *
     * @return Collection<int, ReminderOccurrence>
     */
    public function handle(
        User $actor,
        ?int $tankId = null,
        ?string $from = null,
        ?string $to = null,
        bool $includeCompleted = false,
    ): Collection {
        $tankId === null
            ? $this->access->authorize($actor, Feature::Reminders)
            : $this->access->tank($actor, $tankId, Feature::Reminders);

        $query = ReminderOccurrence::query()
            ->whereHas('reminder', function ($reminderQuery) use ($actor, $tankId, $includeCompleted): void {
                $reminderQuery->whereIn(
                    'state',
                    $includeCompleted ? [Reminder::ACTIVE, Reminder::COMPLETED] : [Reminder::ACTIVE],
                )->whereHas(
                    'tank',
                    static fn ($tankQuery) => $tankQuery
                        ->ownedBy($actor)
                        ->when($tankId !== null, static fn ($q) => $q->whereKey($tankId)),
                );
            });

        if (! $includeCompleted) {
            $query->where('state', ReminderOccurrence::PENDING);
        }

        if ($from === null && $to === null) {
            $until = now()
                ->timezone((string) config('app.display_timezone', 'Europe/Warsaw'))
                ->addDays((int) $this->settings->get(SettingKey::ReminderHorizon))
                ->toDateString();
            $query->whereDate('due_on', '<=', $until);
        } else {
            if ($from !== null) {
                $query->whereDate('due_on', '>=', $from);
            }
            if ($to !== null) {
                $query->whereDate('due_on', '<=', $to);
            }
        }

        return $query
            ->with('reminder.tank')
            ->orderBy('due_on')
            ->orderBy('id')
            ->get();
    }
}
