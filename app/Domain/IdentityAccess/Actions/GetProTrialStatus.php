<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\ProTrialStatus;
use App\Domain\IdentityAccess\Models\AccessChange;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Zwraca bieżący stan okresu próbnego Pro oraz uprawnienia przycisków z ProTrialPolicy. */
class GetProTrialStatus
{
    public function __construct(private Settings $settings) {}

    public function handle(User $user): ProTrialStatus
    {
        $trialDays = (int) $this->settings->get(SettingKey::ProTrialDays);

        return new ProTrialStatus(
            canStart: Gate::forUser($user)->allows('startTrial', [AccessChange::class, $user]),
            canCancel: Gate::forUser($user)->allows('cancelTrial', [AccessChange::class, $user]),
            active: $user->isOnProTrial(),
            used: $user->hasUsedProTrial(),
            trialDays: $trialDays,
            startedAt: $user->pro_trial_started_at,
            endsAt: $user->pro_trial_ends_at,
            cancelledAt: $user->pro_trial_cancelled_at,
        );
    }
}
