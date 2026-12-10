<?php

namespace App\Domain\KnowledgeBase\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Shops\Contracts\ShopTerms;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Bramka zapisu i weryfikacji zdjęć katalogowych przez redakcję (ResolveAccess) oraz uprawnione sklepy. */
class PhotoPolicy
{
    public function __construct(
        private ShopTerms $shopTerms,
        private ?ResolveAccess $access = null,
    ) {}

    public function viewAny(User $user): Response
    {
        return $this->manage($user);
    }

    public function view(User $user, Photo $photo): Response
    {
        return $this->manage($user);
    }

    public function create(User $user): Response
    {
        return $this->manage($user);
    }

    public function update(User $user, Photo $photo): Response
    {
        return $this->manage($user);
    }

    public function verify(User $user, Photo $photo): Response
    {
        return $this->manage($user);
    }

    public function manage(User $user): Response
    {
        $decision = ($this->access ?? app(ResolveAccess::class))->handle($user, Feature::KnowledgeBaseEdit);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak uprawnień do zarządzania zdjęciami katalogu.');
    }

    public function submitByShop(User $user, int $shopId): Response
    {
        $decision = $this->shopTerms->canSubmitCatalogPhotos($user, $shopId);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->reason ?? 'Sklep nie spełnia warunków dodawania zdjęć.');
    }

    public function delete(User $user, Photo $photo): Response
    {
        return $this->manage($user);
    }
}
