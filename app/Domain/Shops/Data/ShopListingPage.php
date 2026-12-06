<?php

namespace App\Domain\Shops\Data;

/** Stronicowany wynik listy ofert kategorii sklepu (niezależny od warstwy HTTP). */
final readonly class ShopListingPage
{
    /**
     * @param  list<ShopOfferCard>  $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $perPage,
        public int $currentPage,
        public int $lastPage,
    ) {}
}
