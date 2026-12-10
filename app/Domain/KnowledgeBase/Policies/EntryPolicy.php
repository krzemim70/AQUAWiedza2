<?php

namespace App\Domain\KnowledgeBase\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Dostęp do przeglądania, tworzenia i edycji rekordów bazy wiedzy rozstrzyga wyłącznie ResolveAccess. */
class EntryPolicy
{
    public function __construct(private ResolveAccess $access) {}

    public function viewAny(User $user): Response
    {
        return $this->check($user);
    }

    public function view(User $user, Entry $entry): Response
    {
        return $this->check($user);
    }

    public function create(User $user): Response
    {
        return $this->check($user);
    }

    public function update(User $user, Entry $entry): Response
    {
        return $this->check($user);
    }

    public function delete(User $user, Entry $entry): bool
    {
        return false;
    }

    private function check(User $user): Response
    {
        $decision = $this->access->handle($user, Feature::KnowledgeBaseEdit);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak uprawnień do redakcji bazy wiedzy.');
    }
}
