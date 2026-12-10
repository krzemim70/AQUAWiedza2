<?php

namespace App\Domain\Aquarium\Policies;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia modyfikacji i archiwizacji pozycji zapasów z uwzględnieniem trybu tylko do odczytu ponad limit Free. */
class TankSupplyPolicy
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function update(User $actor, TankSupply $supply): Response
    {
        $tank = $supply->relationLoaded('tank') ? $supply->tank : $supply->tank()->first();
        if (! $tank instanceof Tank || $tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tej pozycji zapasów.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankSupplies);
        if (! $decision->allowed) {
            return Response::deny($decision->message ?? 'Brak dostępu do zapasów.');
        }

        if ($this->access->isTankReadOnly($actor, $tank)) {
            return Response::deny($this->access->tankReadOnlyMessage($actor));
        }

        if ($this->access->isSupplyReadOnly($actor, $supply)) {
            return Response::deny($this->access->supplyReadOnlyMessage($actor));
        }

        return Response::allow();
    }

    public function archive(User $actor, TankSupply $supply): Response
    {
        $tank = $supply->relationLoaded('tank') ? $supply->tank : $supply->tank()->first();
        if (! $tank instanceof Tank || $tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tej pozycji zapasów.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankSupplies);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do zapasów.');
    }
}
