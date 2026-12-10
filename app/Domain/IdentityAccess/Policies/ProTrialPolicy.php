<?php

namespace App\Domain\IdentityAccess\Policies;

use App\Domain\IdentityAccess\Models\Tier;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia do uruchomienia i natychmiastowej rezygnacji z jednorazowego okresu próbnego Pro. */
class ProTrialPolicy
{
    public function startTrial(User $actor, User $target): Response
    {
        if ($actor->id !== $target->id) {
            return Response::deny('Możesz uruchomić okres próbny wyłącznie na własnym koncie.');
        }

        if ($actor->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if ($actor->is_admin) {
            return Response::deny('Konto administratora ma już pełny dostęp.');
        }

        if ($target->hasUsedProTrial()) {
            return Response::deny('Okres próbny Pro został już wykorzystany na tym koncie.');
        }

        if ($target->tier() === Tier::Fishroom) {
            return Response::deny('Masz już aktywny plan Pro.');
        }

        return Response::allow();
    }

    public function cancelTrial(User $actor, User $target): Response
    {
        if ($actor->id !== $target->id) {
            return Response::deny('Możesz zrezygnować z okresu próbnego wyłącznie na własnym koncie.');
        }

        if ($actor->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if (! $target->isOnProTrial()) {
            return Response::deny('Na tym koncie nie trwa okres próbny Pro.');
        }

        return Response::allow();
    }
}
