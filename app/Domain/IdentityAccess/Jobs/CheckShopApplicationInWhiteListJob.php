<?php

namespace App\Domain\IdentityAccess\Jobs;

use App\Domain\IdentityAccess\Actions\CheckShopApplicationInWhiteList;
use App\Domain\IdentityAccess\Models\ShopApplication;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

class CheckShopApplicationInWhiteListJob implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $shopApplicationId)
    {
        $this->afterCommit();
    }

    public function handle(CheckShopApplicationInWhiteList $check): void
    {
        $application = ShopApplication::find($this->shopApplicationId);
        if ($application === null) {
            return;
        }

        $check->handle($application);
    }
}
