<?php

namespace App\Domain\Shops\Data;

/** Wynik doboru propozycji do koszyka wraz ze stanem progu darmowego dowozu placówki. */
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
    ) {}
}
