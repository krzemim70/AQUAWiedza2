<?php

namespace App\Domain\Aquarium\Policies;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\JournalEntry;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Uprawnienia dziennika zbiornika: dodawanie wyłącznie w Pro (Fishroom);
 * po zakończeniu Pro zapisane wcześniej wpisy pozostają dostępne w trybie tylko do odczytu z możliwością usunięcia.
 */
class JournalEntryPolicy
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function viewAny(User $actor, Tank $tank): Response
    {
        if ($tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego zbiornika.');
        }

        $journalDecision = $this->resolveAccess->handle($actor, Feature::Journal);
        if ($journalDecision->allowed) {
            return Response::allow();
        }

        $tankDecision = $this->resolveAccess->handle($actor, Feature::TankView);
        if ($tankDecision->allowed && $tank->journalEntries()->exists()) {
            return Response::allow();
        }

        return Response::deny($journalDecision->message ?? 'Dziennik zbiornika jest dostępny w planie Pro (Fishroom).');
    }

    public function create(User $actor, Tank $tank): Response
    {
        if ($tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego zbiornika.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::Journal);
        if (! $decision->allowed) {
            return Response::deny($decision->message ?? 'Dziennik zbiornika jest dostępny w planie Pro (Fishroom).');
        }

        if ($this->access->isTankReadOnly($actor, $tank)) {
            return Response::deny($this->access->tankReadOnlyMessage($actor));
        }

        return Response::allow();
    }

    public function delete(User $actor, JournalEntry $entry): Response
    {
        $tank = $entry->relationLoaded('tank') ? $entry->tank : $entry->tank()->first();
        if (! $tank instanceof Tank || $tank->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego wpisu dziennika.');
        }

        $decision = $this->resolveAccess->handle($actor, Feature::TankView);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do zbiornika.');
    }
}
