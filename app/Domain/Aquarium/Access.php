<?php

namespace App\Domain\Aquarium;

use App\Domain\Aquarium\Models\JournalEntry;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Bramka modułu: własność zasobu (obcy id = 404, bez potwierdzania istnienia), decyzja ResolveAccess
 * oraz sprawdzenie trybu tylko do odczytu dla pozycji ponad limit Free po zakończeniu planu Pro.
 */
class Access
{
    public function __construct(
        private ResolveAccess $access,
        private ?Settings $settings = null,
    ) {}

    /** @param array<string, mixed> $context */
    public function allows(?User $actor, Feature $feature, array $context = []): bool
    {
        return $this->access->handle($actor, $feature, $context)->allowed;
    }

    /** @param array<string, mixed> $context */
    public function authorize(?User $actor, Feature $feature, array $context = []): void
    {
        $decision = $this->access->handle($actor, $feature, $context);
        if (! $decision->allowed) {
            throw new AuthorizationException($decision->message);
        }
    }

    /** @param array<string, mixed> $context */
    public function message(?User $actor, Feature $feature, array $context = []): string
    {
        return $this->access->handle($actor, $feature, $context)->message ?? '';
    }

    public function tankLimit(User $actor): ?int
    {
        return $this->tierLimit($actor, SettingKey::TankLimit);
    }

    public function measurementHistoryDays(User $actor): ?int
    {
        return $this->tierLimit($actor, SettingKey::MeasurementHistoryDays);
    }

    public function reminderLimit(User $actor): ?int
    {
        return $this->tierLimit($actor, SettingKey::ReminderLimit);
    }

    public function supplyLimit(User $actor): ?int
    {
        return $this->tierLimit($actor, SettingKey::Supplies);
    }

    public function planLimit(User $actor): ?int
    {
        return $this->tierLimit($actor, SettingKey::PlanLimit);
    }

    public function activeReminderCount(User $actor): int
    {
        return Reminder::query()
            ->where('state', Reminder::ACTIVE)
            ->whereHas('tank', fn ($query) => $query->ownedBy($actor))
            ->count();
    }

    public function isTankReadOnly(User $actor, Tank $tank): bool
    {
        $limit = $this->tankLimit($actor);
        if ($limit === null) {
            return false;
        }
        if ($limit <= 0) {
            return true;
        }

        $editableIds = Tank::ownedBy($actor)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        return ! in_array($tank->id, $editableIds, true);
    }

    public function tankReadOnlyMessage(User $actor): string
    {
        $limit = $this->tankLimit($actor) ?? 1;

        return "Ten zbiornik przekracza limit planu Free ({$limit}) i jest tylko do odczytu. Twoje dane zostały zachowane. Włącz plan Pro, aby edytować wszystkie zbiorniki bez limitu, albo usuń nadmiarowy zbiornik.";
    }

    public function isReminderReadOnly(User $actor, Reminder $reminder): bool
    {
        $tank = $reminder->relationLoaded('tank') ? $reminder->tank : $reminder->tank()->first();
        if ($tank instanceof Tank && $this->isTankReadOnly($actor, $tank)) {
            return true;
        }

        $limit = $this->reminderLimit($actor);
        if ($limit === null) {
            return false;
        }
        if ($limit <= 0) {
            return true;
        }

        $editableTankIds = $this->editableTankIds($actor);
        $editableIds = Reminder::query()
            ->where('state', Reminder::ACTIVE)
            ->whereHas('tank', function ($query) use ($actor, $editableTankIds): void {
                $query->ownedBy($actor);
                if ($editableTankIds !== null) {
                    $query->whereIn('id', $editableTankIds);
                }
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        return ! in_array($reminder->id, $editableIds, true);
    }

    public function reminderReadOnlyMessage(User $actor): string
    {
        $limit = $this->reminderLimit($actor) ?? 3;

        return "To przypomnienie przekracza limit planu Free ({$limit} aktywne) i jest tylko do odczytu. Dane zostały zachowane. Włącz plan Pro dla przypomnień bez limitu albo anuluj nadmiarowe przypomnienie.";
    }

    public function isSupplyReadOnly(User $actor, TankSupply $supply): bool
    {
        $tank = $supply->relationLoaded('tank') ? $supply->tank : $supply->tank()->first();
        if ($tank instanceof Tank && $this->isTankReadOnly($actor, $tank)) {
            return true;
        }

        $limit = $this->supplyLimit($actor);
        if ($limit === null) {
            return false;
        }
        if ($limit <= 0) {
            return true;
        }

        $editableIds = TankSupply::query()
            ->where('tank_id', $supply->tank_id)
            ->active()
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        return ! in_array($supply->id, $editableIds, true);
    }

    public function supplyReadOnlyMessage(User $actor): string
    {
        $limit = $this->supplyLimit($actor) ?? 5;

        return "Ta pozycja zapasów przekracza limit planu Free ({$limit} na zbiornik) i jest tylko do odczytu. Dane zostały zachowane. Włącz plan Pro dla zapasów bez limitu albo zarchiwizuj nadmiarową pozycję.";
    }

    public function isPlanReadOnly(User $actor, TankPlan $plan): bool
    {
        if ($plan->state !== TankPlan::DRAFT) {
            return false;
        }

        $limit = $this->planLimit($actor);
        if ($limit === null) {
            return false;
        }
        if ($limit <= 0) {
            return true;
        }

        $editableIds = TankPlan::ownedBy($actor)
            ->where('state', TankPlan::DRAFT)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        return ! in_array($plan->id, $editableIds, true);
    }

    public function planReadOnlyMessage(User $actor): string
    {
        $limit = $this->planLimit($actor) ?? 1;

        return "Ten szkic planu przekracza limit planu Free ({$limit}) i jest tylko do odczytu. Dane zostały zachowane. Włącz plan Pro dla planów bez limitu albo usuń nadmiarowy plan.";
    }

    public function measurementHistoryProMessage(int $days): string
    {
        return "Na koncie Free historia pomiarów obejmuje ostatnie {$days} dni (starsze odczyty są zachowane). Plan Pro daje pełną historię bez limitu dni oraz wykresy trendów.";
    }

    public function tank(User $actor, int $tankId, Feature $feature = Feature::TankView, bool $forUpdate = false): Tank
    {
        $tank = Tank::ownedBy($actor)->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($tankId);
        $this->authorize($actor, $feature);

        return $tank;
    }

    public function editableTank(User $actor, int $tankId, Feature $feature = Feature::TankView, bool $forUpdate = false): Tank
    {
        $tank = $this->tank($actor, $tankId, $feature, $forUpdate);
        Gate::forUser($actor)->authorize('update', $tank);

        return $tank;
    }

    public function plan(User $actor, int $planId, bool $forUpdate = false): TankPlan
    {
        $plan = TankPlan::ownedBy($actor)->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($planId);
        $this->authorize($actor, Feature::TankPlan);

        return $plan;
    }

    public function editablePlan(User $actor, int $planId, bool $forUpdate = false): TankPlan
    {
        $plan = $this->plan($actor, $planId, $forUpdate);
        Gate::forUser($actor)->authorize('update', $plan);

        return $plan;
    }

    public function reminder(User $actor, int $reminderId): Reminder
    {
        $reminder = Reminder::whereHas('tank', fn ($q) => $q->ownedBy($actor))->with('tank')->findOrFail($reminderId);
        $this->authorize($actor, Feature::Reminders);

        return $reminder;
    }

    public function editableReminder(User $actor, int $reminderId): Reminder
    {
        $reminder = $this->reminder($actor, $reminderId);
        Gate::forUser($actor)->authorize('update', $reminder);

        return $reminder;
    }

    public function occurrence(User $actor, int $occurrenceId): ReminderOccurrence
    {
        $occurrence = ReminderOccurrence::whereHas('reminder.tank', fn ($q) => $q->ownedBy($actor))
            ->with('reminder.tank')
            ->findOrFail($occurrenceId);
        $this->authorize($actor, Feature::Reminders);

        return $occurrence;
    }

    public function editableOccurrence(User $actor, int $occurrenceId): ReminderOccurrence
    {
        $occurrence = $this->occurrence($actor, $occurrenceId);
        Gate::forUser($actor)->authorize('update', $occurrence->reminder);

        return $occurrence;
    }

    public function supply(User $actor, int $supplyId, bool $forUpdate = false): TankSupply
    {
        $supply = TankSupply::whereHas('tank', fn ($q) => $q->ownedBy($actor))
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->with('tank')
            ->findOrFail($supplyId);
        $this->authorize($actor, Feature::TankSupplies);

        return $supply;
    }

    public function editableSupply(User $actor, int $supplyId, bool $forUpdate = false): TankSupply
    {
        $supply = $this->supply($actor, $supplyId, $forUpdate);
        Gate::forUser($actor)->authorize('update', $supply);

        return $supply;
    }

    public function journalEntry(User $actor, int $tankId, int $entryId): JournalEntry
    {
        $entry = JournalEntry::query()
            ->where('tank_id', $tankId)
            ->whereHas('tank', static fn ($q) => $q->ownedBy($actor))
            ->with('tank')
            ->findOrFail($entryId);
        $this->authorize($actor, Feature::TankView);

        return $entry;
    }

    public function journalReadOnlyMessage(): string
    {
        return 'Po zakończeniu planu Pro (Fishroom) dziennik jest dostępny w trybie tylko do odczytu. Twoje wpisy zostały zachowane; możesz je przeglądać i usuwać, a włączenie Pro przywróci dodawanie nowych wpisów.';
    }

    private function tierLimit(User $actor, SettingKey $key): ?int
    {
        if ($actor->is_admin) {
            return null;
        }

        /** @var array<string, mixed> $config */
        $config = (array) $this->settingsStore()->get($key);
        $raw = $config[$actor->tier()->value] ?? null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    /** @return list<int>|null */
    private function editableTankIds(User $actor): ?array
    {
        $limit = $this->tankLimit($actor);
        if ($limit === null) {
            return null;
        }
        if ($limit <= 0) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = Tank::ownedBy($actor)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return $ids;
    }

    private function settingsStore(): Settings
    {
        return $this->settings ?? app(Settings::class);
    }
}
