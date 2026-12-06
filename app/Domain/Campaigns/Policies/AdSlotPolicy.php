<?php

namespace App\Domain\Campaigns\Policies;

use App\Domain\Campaigns\Models\AdSlot;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/** Uprawnienia do zarządzania slotami reklamowymi (wyłącznie administrator). */
class AdSlotPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, AdSlot $slot): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AdSlot $slot): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, AdSlot $slot): bool
    {
        return false;
    }

    private function allowAdmin(User $user): Response
    {
        return Gate::forUser($user)->allows('manage-users')
            ? Response::allow()
            : Response::deny('Brak uprawnień do zarządzania slotami reklamowymi.');
    }
}
