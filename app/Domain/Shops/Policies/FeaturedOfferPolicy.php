<?php

namespace App\Domain\Shops\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia do zarządzania ofertami promowanymi w panelu administratora (wyłącznie przez ResolveAccess). */
class FeaturedOfferPolicy
{
    public function __construct(private ResolveAccess $access) {}

    public function viewAny(User $user): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function view(User $user, FeaturedOffer $featured): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function create(User $user): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function update(User $user, FeaturedOffer $featured): Response
    {
        return $this->authorizeAdmin($user);
    }

    public function delete(User $user, FeaturedOffer $featured): bool
    {
        return false;
    }

    private function authorizeAdmin(User $user): Response
    {
        $decision = $this->access->handle($user, Feature::AdminPanel);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak uprawnień administratora do zarządzania ofertami promowanymi.');
    }
}
