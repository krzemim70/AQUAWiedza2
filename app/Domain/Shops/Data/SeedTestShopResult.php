<?php

namespace App\Domain\Shops\Data;

/** Podsumowanie wyniku utworzenia lub aktualizacji sklepu testowego. */
final readonly class SeedTestShopResult
{
    public function __construct(
        public int $shopId,
        public string $shopName,
        public string $shopSlug,
        public string $ownerEmail,
        public string $customerEmail,
        public ?string $adminEmail,
        public int $locationsCount,
        public int $inStockOffersCount,
        public int $inStockAvailableOffersCount,
        public int $toConfirmOffersCount,
        public int $localitiesCount,
        public bool $hasActiveCatalog,
    ) {}
}
