<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Models\RestockProposalStatus;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Odrzuca oczekującą propozycję uzupełnienia zapasu z odebranego zamówienia. */
class DismissRestockProposal
{
    public function handle(User $actor, int $proposalId): TankSupplyRestockProposal
    {
        return DB::transaction(function () use ($actor, $proposalId): TankSupplyRestockProposal {
            $proposal = TankSupplyRestockProposal::ownedBy($actor)
                ->lockForUpdate()
                ->findOrFail($proposalId);

            Gate::forUser($actor)->authorize('manage', $proposal);

            if ($proposal->status === RestockProposalStatus::Dismissed) {
                return $proposal;
            }

            if ($proposal->status !== RestockProposalStatus::Pending) {
                throw ValidationException::withMessages([
                    'proposal' => 'Ta propozycja została już zastosowana i nie można jej odrzucić.',
                ]);
            }

            $proposal->forceFill([
                'status' => RestockProposalStatus::Dismissed,
                'resolved_at' => now()->utc(),
            ])->save();

            return $proposal->refresh();
        }, attempts: 3);
    }
}
