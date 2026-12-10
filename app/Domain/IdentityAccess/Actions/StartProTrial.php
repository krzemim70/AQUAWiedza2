<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Events\ProTrialStarted;
use App\Domain\IdentityAccess\Models\AccessChange;
use App\Domain\IdentityAccess\Models\AccessChangeKind;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Uruchamia jednorazowy okres próbny planu Pro bez karty, ustawiając users.fishroom_ends_at. */
class StartProTrial
{
    public function __construct(private Settings $settings) {}

    public function handle(User $actor): User
    {
        Gate::forUser($actor)->authorize('startTrial', [AccessChange::class, $actor]);

        return DB::transaction(function () use ($actor): User {
            $user = User::lockForUpdate()->findOrFail($actor->id);
            Gate::forUser($user)->authorize('startTrial', [AccessChange::class, $user]);

            $days = max(1, (int) $this->settings->get(SettingKey::ProTrialDays));
            $now = now()->utc();
            $endsAt = $now->copy()->addDays($days);

            $user->forceFill([
                'pro_trial_started_at' => $now,
                'pro_trial_ends_at' => $endsAt,
                'pro_trial_cancelled_at' => null,
                'fishroom_ends_at' => $endsAt,
            ])->save();

            AccessChange::create([
                'user_id' => $user->id,
                'actor_id' => $user->id,
                'kind' => AccessChangeKind::FishroomTrialStarted,
                'fishroom_ends_at' => $endsAt,
                'reason' => "Okres próbny Pro bez karty ({$days} dni)",
                'created_at' => $now,
            ]);

            activity('access')
                ->causedBy($user)
                ->performedOn($user)
                ->event('pro_trial_started')
                ->withProperties([
                    'trial_days' => $days,
                    'fishroom_ends_at' => $endsAt->toIso8601String(),
                ])
                ->log('Rozpoczęto okres próbny Pro bez karty.');

            ProTrialStarted::dispatch($user->id, $days, $endsAt->toImmutable());

            return $user->refresh();
        }, attempts: 3);
    }
}
