<?php

namespace App\Domain\Aquarium\Policies;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia zapisu i usuwania zbiornika z uwzględnieniem trybu tylko do odczytu ponad limit Free. */
class TankPolicy
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function update(User $actor, Tank $tank): Response
    {
        if ($tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego zbiornika.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankView);
        if (! $decision->allowed) {
            return Response::deny($decision->message ?? 'Brak dostępu do zbiornika.');
        }

        if ($this->access->isTankReadOnly($actor, $tank)) {
            return Response::deny($this->access->tankReadOnlyMessage($actor));
        }

        return Response::allow();
    }

    public function delete(User $actor, Tank $tank): Response
    {
        if ($tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego zbiornika.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankView);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do zbiornika.');
    }
}
