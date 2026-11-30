<?php

namespace App\Domain\KnowledgeBase\Policies;

use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Shops\Contracts\ShopTerms;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/** Bramka zapisu zdjęć katalogowych przez redakcję i uprawnione sklepy. */
class PhotoPolicy
{
    public function __construct(private ShopTerms $shopTerms) {}

    public function manage(User $user): Response
    {
        return Gate::forUser($user)->allows('manage-knowledge')
            ? Response::allow()
            : Response::deny('Brak uprawnień do zarządzania zdjęciami katalogu.');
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
