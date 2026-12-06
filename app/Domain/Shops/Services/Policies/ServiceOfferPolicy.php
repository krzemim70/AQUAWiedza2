<?php

namespace App\Domain\Shops\Services\Policies;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Uprawnienia do ofert usług: członkowie firmy o profilu wspierającym usługi oraz administrator (moderacja).
 */
class ServiceOfferPolicy
{
    public function __construct(private Access $access) {}

    public function viewAny(User $user, ?Shop $shop = null): Response
    {
        if ($shop === null) {
            return $this->allowAdmin($user);
        }

        return $this->allowShopMember($user, $shop);
    }

    public function view(User $user, ServiceOffer $offer): Response
    {
        if (Gate::forUser($user)->allows('manage-users')) {
            return Response::allow();
        }

        return $this->allowShopMember($user, $offer->shop);
    }

    public function create(User $user, ?Shop $shop = null): Response
    {
        if ($shop === null) {
            return Response::deny('Wskaż firmę, aby dodać ofertę usługi.');
        }

        return $this->allowShopMember($user, $shop);
    }

    public function update(User $user, ServiceOffer $offer): Response
    {
        return $this->allowShopMember($user, $offer->shop);
    }

    public function publish(User $user, ServiceOffer $offer): Response
    {
        return $this->allowShopMember($user, $offer->shop);
    }

    public function withdraw(User $user, ServiceOffer $offer): Response
    {
        return $this->allowShopMember($user, $offer->shop);
    }

    public function moderate(User $user, ServiceOffer $offer): Response
    {
        return $this->allowAdmin($user);
    }

    public function delete(User $user, ServiceOffer $offer): bool
    {
        return false;
    }

    private function allowShopMember(User $user, Shop $shop): Response
    {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if (! $this->access->isMember($user, $shop->id)) {
            return Response::deny('Brak dostępu do tej firmy.');
        }

        if (! $this->access->supportsServices($shop)) {
            return Response::deny('Ten profil nie obsługuje ofert usług. Włącz usługi w danych firmy.');
        }

        return Response::allow();
    }

    private function allowAdmin(User $user): Response
    {
        return Gate::forUser($user)->allows('manage-users')
            ? Response::allow()
            : Response::deny('Brak uprawnień do moderacji ofert usług.');
    }
}
