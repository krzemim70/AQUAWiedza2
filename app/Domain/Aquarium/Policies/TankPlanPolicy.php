<?php

namespace App\Domain\Aquarium\Policies;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia edycji i usuwania szkiców planów akwarium z uwzględnieniem trybu tylko do odczytu ponad limit Free. */
class TankPlanPolicy
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function update(User $actor, TankPlan $plan): Response
    {
        if ($plan->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego planu.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankPlan);
        if (! $decision->allowed) {
            return Response::deny($decision->message ?? 'Brak dostępu do planów.');
        }

        if ($this->access->isPlanReadOnly($actor, $plan)) {
            return Response::deny($this->access->planReadOnlyMessage($actor));
        }

        return Response::allow();
    }

    public function delete(User $actor, TankPlan $plan): Response
    {
        if ($plan->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego planu.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankPlan);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do planów.');
    }
}
