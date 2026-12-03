<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Domain\Shops\Actions\EvaluateShopInStockStanding;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\ShopState;
use App\Http\Api\ShopApiContext;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ShopStatusController
{
    public function __construct(
        private EvaluateShopInStockStanding $standing,
        private InStockEligibility $eligibility,
        private MerchantVerification $merchants,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $token = ShopApiContext::token($request);

        $merchantVerified = $this->merchants->verifiedByShopIds([$shop->id])[$shop->id] ?? false;
        $standing = $this->standing->inspect($shop);
        $policy = $this->eligibility->policy();
        $locations = $shop->locations()->orderBy('id')->get();

        $shopInStockEligible = $shop->state === ShopState::Active
            && $shop->in_stock_suspended_at === null
            && $merchantVerified;

        return new JsonResponse([
            'data' => [
                'shop_id' => $shop->id,
                'name' => $shop->name,
                'state' => $shop->state->value,
                'in_stock_eligible' => $shopInStockEligible,
                'in_stock_suspended' => $standing->suspended,
                'in_stock_suspension_reason' => $standing->suspensionReason,
                'merchant_kyc_verified' => $merchantVerified,
                'integration_freshness_minutes' => $policy['integration_freshness_minutes'],
                'cancellation_standing' => [
                    'window_days' => $standing->windowDays,
                    'cancelled_in_stock_count' => $standing->cancelledInStockCount,
                    'paid_in_stock_count' => $standing->paidInStockCount,
                    'rate_bps' => $standing->rateBps,
                    'max_bps' => $standing->maxBps,
                    'min_orders' => $standing->minOrders,
                    'in_stock_suspended' => $standing->suspended,
                ],
                'locations' => $locations->map(static fn (Location $location): array => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'city' => $location->city,
                    'address' => $location->address,
                    'active' => $location->active,
                ])->values()->all(),
                'token' => [
                    'id' => (int) $token->getKey(),
                    'name' => (string) $token->name,
                    'abilities' => is_array($token->abilities) ? array_values($token->abilities) : [],
                    'expires_at' => $token->expires_at instanceof DateTimeInterface
                        ? Carbon::instance($token->expires_at)->utc()->format('Y-m-d\TH:i:s\Z')
                        : null,
                ],
            ],
        ]);
    }
}
