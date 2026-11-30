<?php

namespace App\Domain\Admin\Actions;

use App\Domain\Admin\Data\OperatorSummary;
use App\Domain\IdentityAccess\Contracts\OperatorCounts;
use App\Domain\KnowledgeBase\Contracts\OperatorSummary as KnowledgeBaseOperatorSummary;
use App\Domain\Shops\Contracts\ModerationSummary;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Składa dane pulpitu operatora wyłącznie z kontraktów modułów-właścicieli i liczników kolejki. */
class BuildOperatorSummary
{
    public function __construct(
        private OperatorCounts $identity,
        private KnowledgeBaseOperatorSummary $knowledgeBase,
        private ModerationSummary $shops,
    ) {}

    public function handle(User $actor, int $days = 30): OperatorSummary
    {
        Gate::forUser($actor)->authorize('manage-settings');

        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $identity = $this->identity->summary($days);
        $kb = $this->knowledgeBase->get();
        $shops = $this->shops->operatorSummary($days, 8);

        return new OperatorSummary(
            days: $days,
            pendingShopApplications: $identity->pendingShopApplications,
            activeShops: $shops->activeShops,
            newOrdersCount: $shops->newOrdersCount,
            periodOrdersCount: $shops->periodOrdersCount,
            periodOrdersTotalGrosze: $shops->periodOrdersTotalGrosze,
            unverifiedPhotos: $kb->unverifiedPhotos,
            draftSpecs: $kb->draftSpecs,
            disabledSpecs: $kb->disabledSpecs,
            pendingBatches: $kb->pendingBatches,
            activeBatchId: $kb->activeBatchId,
            activeBatchAt: $kb->activeBatchAt,
            activeAccounts: $identity->activeAccounts,
            tankAccounts: $identity->tankAccounts,
            fishroomAccounts: $identity->fishroomAccounts,
            visibleReviews: $shops->visibleReviews,
            hiddenReviews: $shops->hiddenReviews,
            pendingJobs: (int) DB::table('jobs')->count(),
            failedJobs: (int) DB::table('failed_jobs')->count(),
            dailyOrdersCreated: $shops->dailyOrdersCreated,
            dailyOrdersPickedUp: $shops->dailyOrdersPickedUp,
            dailyRegistrations: $identity->dailyRegistrations,
            dailyOffersPublished: $shops->dailyOffersPublished,
            latestOrders: $shops->latestOrders,
        );
    }
}
