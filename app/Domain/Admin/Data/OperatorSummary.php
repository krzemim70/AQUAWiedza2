<?php

namespace App\Domain\Admin\Data;

use App\Domain\Shops\Data\LatestOrderItem;
use Carbon\CarbonInterface;

/** Zbiorcze podsumowanie pulpitu operatora w `/admin`. */
final readonly class OperatorSummary
{
    /**
     * @param  array<string, int>  $dailyOrdersCreated
     * @param  array<string, int>  $dailyOrdersPickedUp
     * @param  array<string, int>  $dailyRegistrations
     * @param  array<string, int>  $dailyOffersPublished
     * @param  list<LatestOrderItem>  $latestOrders
     */
    public function __construct(
        public int $days,
        public int $pendingShopApplications,
        public int $activeShops,
        public int $newOrdersCount,
        public int $periodOrdersCount,
        public int $periodOrdersTotalGrosze,
        public int $unverifiedPhotos,
        public int $draftSpecs,
        public int $disabledSpecs,
        public int $pendingBatches,
        public ?int $activeBatchId,
        public ?CarbonInterface $activeBatchAt,
        public int $activeAccounts,
        public int $tankAccounts,
        public int $fishroomAccounts,
        public int $visibleReviews,
        public int $hiddenReviews,
        public int $pendingJobs,
        public int $failedJobs,
        public array $dailyOrdersCreated,
        public array $dailyOrdersPickedUp,
        public array $dailyRegistrations,
        public array $dailyOffersPublished,
        public array $latestOrders,
    ) {}

    public function pendingEditorialItems(): int
    {
        return $this->unverifiedPhotos + $this->draftSpecs + $this->disabledSpecs;
    }
}
