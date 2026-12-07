<?php

namespace App\Domain\Shops\Data;

/**
 * Zestaw promowanych ofert podzielony na dwie grupy:
 * - „Z dostawą do Ciebie” (wysyłka kurierska lub dowóz lokalny obejmujący miasto użytkownika),
 * - „Ze sklepów w okolicy” (oferty niewysyłalne ze sklepów w mieście lub promieniu użytkownika, albo z całej Polski).
 */
final readonly class FeaturedOfferGroups
{
    /**
     * @param  list<FeaturedOfferCard>  $withDelivery
     * @param  list<FeaturedOfferCard>  $nearbyLocal
     */
    public function __construct(
        public array $withDelivery,
        public array $nearbyLocal,
        public ?string $city,
        public int $nearbyRadiusKm,
    ) {}

    public function isEmpty(): bool
    {
        return $this->withDelivery === [] && $this->nearbyLocal === [];
    }

    /** @return list<FeaturedOfferCard> */
    public function all(): array
    {
        return [...$this->withDelivery, ...$this->nearbyLocal];
    }
}
