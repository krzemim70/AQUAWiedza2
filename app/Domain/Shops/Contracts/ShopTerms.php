<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopPhotoAccess;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Models\User;

class ShopTerms
{
    public function __construct(private ?Access $access = null) {}

    public function currentVersion(): ?string
    {
        return ShopTermsVersion::currentAt()?->version;
    }

    public function canSubmitCatalogPhotos(User $actor, int $shopId): ShopPhotoAccess
    {
        $access = $this->access ?? app(Access::class);
        if (! $access->isMember($actor, $shopId)) {
            return new ShopPhotoAccess(false, reason: 'Brak dostępu do tego sklepu.');
        }

        $shop = Shop::query()->find($shopId);
        if ($shop === null) {
            return new ShopPhotoAccess(false, reason: 'Nie znaleziono sklepu.');
        }

        if ($shop->state !== ShopState::Active) {
            return new ShopPhotoAccess(
                false,
                shopName: $shop->name,
                reason: 'Tylko aktywny sklep może dodawać zdjęcia do katalogu.',
            );
        }

        $current = ShopTermsVersion::currentAt();
        if ($current === null || $shop->shop_terms_version !== $current->version || $shop->shop_terms_accepted_at === null) {
            return new ShopPhotoAccess(
                false,
                shopName: $shop->name,
                reason: 'Sklep musi zaakceptować aktualny Regulamin dla sklepów, aby dodawać zdjęcia do katalogu.',
            );
        }

        return new ShopPhotoAccess(
            allowed: true,
            shopName: $shop->name,
            acceptedTermsVersion: $shop->shop_terms_version,
        );
    }
}
