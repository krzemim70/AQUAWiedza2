<?php

namespace App\Domain\Shops\Services\Data;

use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServicePriceUnit;

final readonly class ServiceOfferData
{
    /**
     * @param  list<ServiceOfferPhotoData>|null  $photos  Null pozostawia obecne zdjęcia bez zmian.
     */
    public function __construct(
        public int $locationId,
        public int $categoryId,
        public string $title,
        public string $description,
        public int $priceFromGrosze,
        public ?int $priceToGrosze,
        public ServicePriceUnit $priceUnit,
        public ServiceMode $serviceMode,
        public ?int $serviceRadiusKm = null,
        public ?int $travelFeeGrosze = null,
        public ?string $leadTimeLabel = null,
        public ?array $photos = null,
    ) {}
}
