<?php

namespace App\Domain\Shops\Data;

/** Wspólny lekki model danych kafelka oferty lub usługi (niezależny od warstwy HTTP). */
final readonly class CatalogCard
{
    public function __construct(
        public ListingKind $kind,
        public int $id,
        public string $title,
        public string $url,
        public ?string $imageUrl,
        public string $shopName,
        public int $shopId,
        public string $shopSlug,
        public string $locationCity,
        public ?float $shopRatingAvg,
        public int $shopRatingCount,
        public string $pricePrefix,
        public int $priceGrosze,
        public ?string $priceUnitLabel,
        public string $fulfilmentLabel,
        public bool $available,
        public string $ctaKind,
        public string $ctaTarget,
    ) {}
}
