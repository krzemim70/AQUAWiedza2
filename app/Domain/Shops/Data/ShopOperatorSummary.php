<?php

namespace App\Domain\Shops\Data;

/** Zbiorcze dane operacyjne modułu sklepów dla pulpitu administratora. */
final readonly class ShopOperatorSummary
{
    /**
     * @param  array<string, int>  $dailyOrdersCreated
     * @param  array<string, int>  $dailyOrdersPickedUp
     * @param  array<string, int>  $dailyOffersPublished
     * @param  list<LatestOrderItem>  $latestOrders
     */
    public function __construct(
        public int $activeShops,
        public int $newOrdersCount,
        public int $periodOrdersCount,
        public int $periodOrdersTotalGrosze,
        public array $dailyOrdersCreated,
        public array $dailyOrdersPickedUp,
        public array $dailyOffersPublished,
        public int $visibleReviews,
        public int $hiddenReviews,
        public array $latestOrders,
    ) {}
}
