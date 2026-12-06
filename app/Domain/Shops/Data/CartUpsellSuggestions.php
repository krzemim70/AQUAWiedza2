<?php

namespace App\Domain\Shops\Data;

/** Wynik doboru propozycji do koszyka wraz ze stanem progu darmowej dostawy (dowozu lokalnego lub wysyłki). */
final readonly class CartUpsellSuggestions
{
    /**
     * @param  list<CartSuggestion>  $suggestions
     */
    public function __construct(
        public bool $enabled,
        public bool $offersDelivery,
        public ?int $freeDeliveryThresholdGrosze,
        public int $subtotalGrosze,
        public ?int $missingGrosze,
        public bool $freeDeliveryReached,
        public ?int $maxPriceGrosze,
        public array $suggestions,
        public ?string $freeDeliverySource = null,
        public ?string $freeDeliveryLabel = null,
    ) {}
}
