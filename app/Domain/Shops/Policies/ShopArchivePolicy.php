<?php

namespace App\Domain\Shops\Policies;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Models\ShopState;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Uprawnienia do pełnego eksportu danych sklepu (ZIP): wyłącznie niezawieszony właściciel sklepu
 * (działa także po wygaśnięciu abonamentu, w stanie „Tylko odczyt i eksport” oraz dla sklepów wstrzymanych/zakończonych).
 */
class ShopArchivePolicy
{
    public function __construct(private Access $access) {}

    public function view(User $actor, Shop $shop): Response
    {
        return $this->authorizeShopOwner($actor, $shop);
    }

    public function request(User $actor, Shop $shop): Response
    {
        return $this->authorizeShopOwner($actor, $shop);
    }

    public function download(User $actor, ShopArchiveExport $archive): Response
    {
        return $this->authorizeShopOwner($actor, $archive->shop);
    }

    private function authorizeShopOwner(User $actor, Shop $shop): Response
    {
        if ($actor->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if (! $this->access->isMember($actor, $shop->id)) {
            return Response::deny('Brak dostępu do tego sklepu.');
        }

        if (! $this->access->isOwner($actor, $shop->id)) {
            return Response::deny('Pełny eksport danych sklepu jest dostępny wyłącznie dla właściciela sklepu.');
        }

        if ($shop->state === ShopState::Verification) {
            return Response::deny('Eksport danych nie jest dostępny przed zatwierdzeniem sklepu.');
        }

        return Response::allow();
    }
}
