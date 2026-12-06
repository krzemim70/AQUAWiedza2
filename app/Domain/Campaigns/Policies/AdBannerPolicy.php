<?php

namespace App\Domain\Campaigns\Policies;

use App\Domain\Campaigns\Models\AdBanner;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/** Uprawnienia do zarządzania banerami reklamowymi (wyłącznie administrator). */
class AdBannerPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, AdBanner $banner): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, AdBanner $banner): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, AdBanner $banner): bool
    {
        return false;
    }

    private function allowAdmin(User $user): Response
    {
        return Gate::forUser($user)->allows('manage-users')
            ? Response::allow()
            : Response::deny('Brak uprawnień do zarządzania banerami reklamowymi.');
    }
}
