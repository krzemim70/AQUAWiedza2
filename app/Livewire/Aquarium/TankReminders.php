<?php

namespace App\Livewire\Aquarium;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\CancelReminder;
use App\Domain\Aquarium\Actions\CompleteReminder;
use App\Domain\Aquarium\Actions\CreateReminder;
use App\Domain\Aquarium\Actions\UpcomingReminders;
use App\Domain\Aquarium\Actions\UpdateReminder;
use App\Domain\Aquarium\Data\ReminderData;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\Aquarium\Models\ReminderType;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Actions\UpdateNotificationSettings;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Data\NotificationSettingsData;
use App\Domain\Notifications\Topic;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Przypomnienia zbiornika: lista (zaległe i w horyzoncie), dodawanie, edycja, wykonanie, anulowanie. */
class TankReminders extends Component
{
    #[Locked]
    public int $tankId;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $version = null;

    public string $type = 'water_change';

    public string $label = '';

    public string $due_on = '';

    public string $interval_days = '';

    public bool $askEmailConsent = false;

    public ?string $consentStatus = null;

    public function mount(int $tankId): void
    {
        $this->tankId = $tankId;
        app(Access::class)->tank(auth()->user(), $tankId, Feature::Reminders);
        $this->due_on = now()->timezone(config('app.display_timezone'))->toDateString();
        // Typ z odnośnika podpowiedzi; interwał zostaje pusty (podaje go użytkownik).
        $hinted = ReminderType::tryFrom((string) request()->query('typ'));
        if ($hinted !== null) {
            $this->type = $hinted->value;
        }
    }

    public function save(CreateReminder $create, UpdateReminder $update, Preferences $preferences): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $creating = $this->editingId === null;
        $data = new ReminderData($this->type, $this->label, $this->due_on, $this->interval_days, $this->version);
        try {
            if ($creating) {
                $create->handle($user, $this->tankId, $data);
                if (! $preferences->hasEmailDecision($user->id, Topic::Reminders)) {
                    $this->askEmailConsent = true;
                    $this->consentStatus = null;
                }
            } else {
                $update->handle($user, $this->editingId, $data);
            }
        } catch (AuthorizationException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }
        $this->cancelEdit();
    }

    public function respondEmailConsent(bool $allow, UpdateNotificationSettings $update): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $update->handle($user, new NotificationSettingsData(
            categories: [Topic::Reminders->value => ['email' => $allow]],
            ip: request()->ip(),
        ));

        $this->askEmailConsent = false;
        $this->consentStatus = $allow
            ? 'Zapisano: włączono powiadomienia e-mail o przypomnieniach.'
            : 'Zapisano: wyłączono powiadomienia e-mail o przypomnieniach. Możesz to zmienić w Moim koncie.';
    }

    public function edit(int $reminderId): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $reminder = app(Access::class)->reminder($user, $reminderId);
        abort_unless($reminder->tank_id === $this->tankId, 404);

        $updateResponse = Gate::forUser($user)->inspect('update', $reminder);
        if (! $updateResponse->allowed()) {
            $this->addError('form', $updateResponse->message() ?? app(Access::class)->reminderReadOnlyMessage($user));

            return;
        }

        $due = $reminder->occurrences()->where('state', ReminderOccurrence::PENDING)->first()?->due_on;
        $this->fill([
            'editingId' => $reminder->id, 'version' => $reminder->version, 'type' => $reminder->type->value,
            'label' => $reminder->label ?? '', 'due_on' => ($due ?? $reminder->starts_on)->toDateString(),
            'interval_days' => (string) ($reminder->interval_days ?? ''),
        ]);
    }

    public function cancelEdit(): void
    {
        $this->resetErrorBag();
        $this->reset('editingId', 'version', 'label', 'interval_days', 'type');
        $this->due_on = now()->timezone(config('app.display_timezone'))->toDateString();
    }

    public function complete(CompleteReminder $complete, int $occurrenceId): void
    {
        try {
            $complete->handle(auth()->user(), $occurrenceId);
        } catch (AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function cancel(CancelReminder $cancel, int $reminderId): void
    {
        $cancel->handle(auth()->user(), $reminderId);
        if ($this->editingId === $reminderId) {
            $this->cancelEdit();
        }
    }

    public function render(UpcomingReminders $upcoming, Access $access): View
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $tank = $access->tank($user, $this->tankId, Feature::Reminders);
        $occurrences = $upcoming->handle($user, $this->tankId);
        $tankUpdate = Gate::forUser($user)->inspect('update', $tank);
        $createResponse = Gate::forUser($user)->inspect('create', [Reminder::class, $tank]);
        $readOnlyReminderIds = $occurrences
            ->filter(static fn (ReminderOccurrence $occ): bool => ! Gate::forUser($user)->allows('update', $occ->reminder))
            ->pluck('reminder_id')
            ->unique()
            ->values()
            ->all();

        return view('livewire.aquarium.tank-reminders', [
            'occurrences' => $occurrences,
            'types' => ReminderType::cases(),
            'today' => now()->timezone(config('app.display_timezone'))->toDateString(),
            'activeCount' => $access->activeReminderCount($user),
            'reminderLimit' => $access->reminderLimit($user),
            'canAdd' => $createResponse->allowed(),
            'addMessage' => $createResponse->message() ?? '',
            'tankReadOnly' => ! $tankUpdate->allowed(),
            'tankReadOnlyMessage' => $tankUpdate->message() ?? $access->tankReadOnlyMessage($user),
            'readOnlyReminderIds' => $readOnlyReminderIds,
            'reminderReadOnlyMessage' => $access->reminderReadOnlyMessage($user),
            'proTrial' => app(GetProTrialStatus::class)->handle($user),
        ]);
    }
}
