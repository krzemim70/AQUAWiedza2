<?php

namespace App\Domain\Aquarium\Policies;

use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia do potwierdzania i odrzucania własnych propozycji uzupełnienia zapasu z zamówienia. */
class TankSupplyRestockProposalPolicy
{
    public function __construct(private ResolveAccess $resolveAccess) {}

    public function manage(User $actor, TankSupplyRestockProposal $proposal): Response
    {
        if ($proposal->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tej propozycji uzupełnienia zapasu.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankSupplies);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do zapasów.');
    }
}
