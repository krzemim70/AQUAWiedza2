<?php

namespace App\Domain\Shops\Services\Data;

use App\Domain\Shops\Data\CatalogCard;
use App\Domain\Shops\Data\ListingKind;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use DateTimeInterface;

/** Publicznie widoczna oferta usługi (odczyt niezależny od warstwy HTTP). */
final readonly class PublicService
{
    /**
     * @param  list<PublicServicePhoto>  $photos
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $slug,
        public string $description,
        public int $categoryId,
        public string $categorySlug,
        public string $categoryName,
        public ?int $parentCategoryId,
        public ?string $parentCategorySlug,
        public ?string $parentCategoryName,
        public int $priceFromGrosze,
        public ?int $priceToGrosze,
        public ServicePriceUnit $priceUnit,
        public ServiceMode $serviceMode,
        public ?int $serviceRadiusKm,
        public ?int $travelFeeGrosze,
        public ?string $leadTimeLabel,
        public int $shopId,
        public string $shopName,
        public string $shopSlug,
        public string $shopNip,
        public ?string $shopAddress,
        public ?string $shopContactEmail,
        public ?string $shopContactPhone,
        public ?float $shopRatingAvg,
        public int $shopRatingCount,
        public int $locationId,
        public string $locationName,
        public string $locationCity,
        public ?string $locationAddress,
        public bool $hideStreetAddress,
        public ?string $locationPhone,
        public ?string $locationOpeningHours,
        public ?float $locationLatitude,
        public ?float $locationLongitude,
        public ?string $thumbnailUrl,
        public array $photos,
        public ?DateTimeInterface $publishedAt,
        public DateTimeInterface $createdAt,
        public ?float $distanceKm = null,
    ) {}

    public function fulfilmentLabel(): string
    {
        return match ($this->serviceMode) {
            ServiceMode::Stationary => 'W siedzibie firmy',
            ServiceMode::Onsite => $this->serviceRadiusKm !== null
                ? 'Dojazd do '.$this->serviceRadiusKm.' km'
                : 'Z dojazdem',
            ServiceMode::Both => $this->serviceRadiusKm !== null
                ? 'Dojazd do '.$this->serviceRadiusKm.' km · W siedzibie firmy'
                : 'W siedzibie firmy i z dojazdem',
        };
    }

    public function areaSummary(): string
    {
        $city = trim($this->locationCity) !== '' ? $this->locationCity : 'brak danych';

        return match ($this->serviceMode) {
            ServiceMode::Stationary => 'W siedzibie firmy ('.$city.')',
            ServiceMode::Onsite => $this->serviceRadiusKm !== null
                ? 'Dojazd do '.$this->serviceRadiusKm.' km od '.$city
                : 'Z dojazdem (baza: '.$city.')',
            ServiceMode::Both => $this->serviceRadiusKm !== null
                ? 'Dojazd do '.$this->serviceRadiusKm.' km od '.$city.' oraz w siedzibie firmy'
                : 'W siedzibie firmy i z dojazdem ('.$city.')',
        };
    }

    public function toCatalogCard(string $url, string $ctaTarget): CatalogCard
    {
        return new CatalogCard(
            kind: ListingKind::Service,
            id: $this->id,
            title: $this->title,
            url: $url,
            imageUrl: $this->thumbnailUrl,
            shopName: $this->shopName,
            shopId: $this->shopId,
            shopSlug: $this->shopSlug,
            locationCity: $this->locationCity,
            shopRatingAvg: $this->shopRatingAvg,
            shopRatingCount: $this->shopRatingCount,
            pricePrefix: 'od',
            priceGrosze: $this->priceFromGrosze,
            priceUnitLabel: '/ '.$this->priceUnit->unitSuffix(),
            fulfilmentLabel: $this->fulfilmentLabel(),
            available: true,
            ctaKind: 'request_service',
            ctaTarget: $ctaTarget,
        );
    }
}
