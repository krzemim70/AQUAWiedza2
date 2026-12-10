<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Models\AccessChange;
use App\Domain\IdentityAccess\Models\AccessChangeKind;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Natychmiast kończy aktywny okres próbny Pro (jeden przycisk); dane użytkownika zostają zachowane. */
class CancelProTrial
{
    public function handle(User $actor): User
    {
        Gate::forUser($actor)->authorize('cancelTrial', [AccessChange::class, $actor]);

        return DB::transaction(function () use ($actor): User {
            $user = User::lockForUpdate()->findOrFail($actor->id);
            Gate::forUser($user)->authorize('cancelTrial', [AccessChange::class, $user]);

            $now = now()->utc();
            $previousEndsAt = $user->fishroom_ends_at?->copy()->utc();

            $user->forceFill([
                'pro_trial_cancelled_at' => $now,
                'fishroom_ends_at' => null,
            ])->save();

            AccessChange::create([
                'user_id' => $user->id,
                'actor_id' => $user->id,
                'kind' => AccessChangeKind::FishroomTrialCancelled,
                'fishroom_ends_at' => null,
                'reason' => 'Rezygnacja z okresu próbnego Pro',
                'created_at' => $now,
            ]);

            activity('access')
                ->causedBy($user)
                ->performedOn($user)
                ->event('pro_trial_cancelled')
                ->withProperties([
                    'previous_fishroom_ends_at' => $previousEndsAt?->toIso8601String(),
                    'cancelled_at' => $now->toIso8601String(),
                ])
                ->log('Zrezygnowano z okresu próbnego Pro.');

            return $user->refresh();
        }, attempts: 3);
    }
}
