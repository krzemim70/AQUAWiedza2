<?php

namespace App\Domain\Shops\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Models\ShopCategory;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia do zarządzania kategoriami sklepu w panelu administratora (wyłącznie przez ResolveAccess). */
class ShopCategoryPolicy
{
    public function __construct(private ResolveAccess $access) {}

    public function viewAny(User $user): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function view(User $user, ShopCategory $category): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function update(User $user, ShopCategory $category): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function delete(User $user, ShopCategory $category): Response
    {
        $decision = $this->authorizeAdmin($user);
        if (! $decision->allowed()) {
            return $decision;
        }

        if ($category->children()->exists()) {
            return Response::deny('Nie można usunąć działu, który ma podkategorie.');
        }

        return Response::allow();
    }

    private function authorizeAdmin(User $user): Response
    {
        $decision = $this->access->handle($user, Feature::AdminPanel);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak uprawnień administratora do zarządzania kategoriami sklepu.');
    }
}
