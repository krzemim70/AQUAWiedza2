<?php

namespace App\Domain\Shops\Services\Policies;

use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/** Uprawnienia do zarządzania kategoriami usług (wyłącznie administrator). */
class ServiceCategoryPolicy
{
    public function viewAny(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function view(User $user, ServiceCategory $category): Response
    {
        return $this->allowAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->allowAdmin($user);
    }

    public function update(User $user, ServiceCategory $category): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, ServiceCategory $category): bool
    {
        return false;
    }

    private function allowAdmin(User $user): Response
    {
        return Gate::forUser($user)->allows('manage-users')
            ? Response::allow()
            : Response::deny('Brak uprawnień do zarządzania kategoriami usług.');
    }
}
