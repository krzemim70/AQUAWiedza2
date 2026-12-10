<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;
use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * Widoczna oferta dla innych modułów (doradca, koszyk). `priceGrosze` to cena efektywna, `regularPriceGrosze` regularna.
 * `promoEndsAt` i `lowestPriorGrosze` są ustawione tylko, gdy da się wyznaczyć cenę odniesienia (najniższą z `lookbackDays`
 * dni przed startem promocji albo od początku sprzedaży, gdy `lowestPriorSinceStart`). `freeQty` = dostępna ilość; 0 oznacza niedostępną.
 * Ocena i liczba opinii sklepu są dostępne od ustawionego progu.
 */
final readonly class PublicOffer
{
    public function __construct(
        public int $id,
        public Area $area,
        public string $legacyId,
        public string $variant,
        public int $priceGrosze,
        public int $freeQty,
        public DateTimeInterface $validFrom,
        public DateTimeInterface $validTo,
        public int $shopId,
        public string $shopName,
        public int $locationId,
        public string $locationName,
        public string $locationAddress,
        public string $locationCity,
        public int $termsVersion = 1,
        public ?int $regularPriceGrosze = null,
        public ?DateTimeInterface $promoEndsAt = null,
        public ?float $shopRatingAvg = null,
        public int $shopRatingCount = 0,
        public ?int $lowestPriorGrosze = null,
        public bool $lowestPriorSinceStart = false,
        public int $lookbackDays = 30,
        public string $shopNip = '',
        public ?string $shopAddress = null,
        public ?string $shopContactEmail = null,
        public ?string $shopContactPhone = null,
        public ?int $campaignId = null,
        public ?string $campaignSlug = null,
        public ?string $campaignBadge = null,
        public bool $inStock = false,
        public bool $deliveryEnabled = false,
        public ?int $deliveryRadiusKm = null,
        public int $deliveryFeeGrosze = 0,
        public ?int $deliveryFreeFromGrosze = null,
        public ?float $locationLatitude = null,
        public ?float $locationLongitude = null,
        public ?string $ean = null,
        public ?DateTimeInterface $createdAt = null,
        public bool $shippable = false,
        public bool $locationOffersShipping = false,
        public ?int $minShippingFeeGrosze = null,
        public ?int $shippingFreeFromGrosze = null,
        public string $shopSlug = '',
        public ?int $lowestDeliveryFeeGrosze = null,
        public bool $pickupAvailable = true,
        public ?string $shopReturnPolicy = null,
        public ?float $distanceKm = null,
    ) {}

    public function offersDelivery(): bool
    {
        return $this->deliveryEnabled
            && $this->deliveryRadiusKm !== null
            && $this->deliveryRadiusKm > 0
            && $this->locationLatitude !== null
            && $this->locationLongitude !== null;
    }

    public function offersShipping(): bool
    {
        return $this->shippable && $this->locationOffersShipping;
    }

    public function hasPickupData(): bool
    {
        return $this->pickupAvailable
            && (trim($this->locationCity) !== '' || trim($this->locationAddress) !== '' || trim($this->locationName) !== '');
    }

    /**
     * Najniższy koszt dostawy (w groszach) spośród dostępnych metod wysyłki i dowozu dla 1 szt. oferty,
     * albo null, gdy oferta nie ma ani wysyłki, ani dowozu.
     */
    public function effectiveLowestDeliveryFeeGrosze(): ?int
    {
        if ($this->lowestDeliveryFeeGrosze !== null) {
            return max(0, $this->lowestDeliveryFeeGrosze);
        }

        $fees = [];
        if ($this->offersDelivery()) {
            $fees[] = ($this->deliveryFreeFromGrosze !== null && $this->priceGrosze >= $this->deliveryFreeFromGrosze)
                ? 0
                : max(0, $this->deliveryFeeGrosze);
        }
        if ($this->offersShipping() && $this->minShippingFeeGrosze !== null) {
            $fees[] = ($this->shippingFreeFromGrosze !== null && $this->priceGrosze >= $this->shippingFreeFromGrosze)
                ? 0
                : max(0, $this->minShippingFeeGrosze);
        }

        return $fees === [] ? null : min($fees);
    }

    /**
     * Krótka etykieta najtańszej dostępnej metody dostawy dla oferty:
     * „Dostawa od X zł” (wysyłka/dowóz), „Odbiór osobisty bezpłatnie” (tylko odbiór) albo „Dostawa: brak danych”.
     */
    public function deliveryFromLabel(): string
    {
        $minFee = $this->effectiveLowestDeliveryFeeGrosze();
        if ($minFee !== null) {
            $formatted = number_format($minFee / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";

            return 'Dostawa od '.$formatted;
        }

        if ($this->hasPickupData()) {
            return 'Odbiór osobisty bezpłatnie';
        }

        return 'Dostawa: brak danych';
    }

    public static function slugFor(string $recordName): string
    {
        $slug = Str::slug($recordName);

        return $slug !== '' ? $slug : 'oferta';
    }
}
