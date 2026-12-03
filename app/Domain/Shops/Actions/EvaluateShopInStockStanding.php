<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\InStockStandingData;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Notifications\InStockSuspendedNotice;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Wylicza kroczący wskaźnik anulowań opłaconych zamówień „Na stanie” sklepu i w razie przekroczenia progu
 * automatycznie zawiesza status ofert „Na stanie” z logiem w audycie oraz powiadomieniem P2B dla właściciela.
 */
class EvaluateShopInStockStanding
{
    public function __construct(private Settings $settings) {}

    /** Bezpieczny odczyt wskaźnika dla panelu sklepu i panelu administratora (bez modyfikacji stanu). */
    public function inspect(Shop $shop, ?DateTimeInterface $at = null): InStockStandingData
    {
        return $this->compute($shop, $at === null ? now() : Carbon::instance($at));
    }

    /** Ocena pod blokadą `Shop` w osobnej transakcji. */
    public function handle(Shop $shop, ?DateTimeInterface $at = null): InStockStandingData
    {
        return DB::transaction(function () use ($shop, $at): InStockStandingData {
            $locked = Shop::lockForUpdate()->findOrFail($shop->id);

            return $this->evaluateLocked($locked, $at);
        });
    }

    /**
     * Ocena wewnątrz otwartej transakcji z już zablokowanym wierszem `Shop`.
     */
    public function evaluateLocked(Shop $shop, ?DateTimeInterface $at = null): InStockStandingData
    {
        $now = $at === null ? now() : Carbon::instance($at);
        $standing = $this->compute($shop, $now);

        $hasNewCancellationSinceRestore = $shop->in_stock_restored_at === null || $standing->cancelledSinceRestoreCount > 0;

        if ($shop->in_stock_suspended_at === null && $standing->exceedsThreshold && $hasNewCancellationSinceRestore) {
            $pct = number_format(($standing->cancelledInStockCount * 100) / $standing->paidInStockCount, 1, ',', ' ');
            $maxPct = number_format($standing->maxBps / 100, 1, ',', ' ');
            $reason = "Anulowania zamówień „Na stanie”: {$standing->cancelledInStockCount} z {$standing->paidInStockCount} ({$pct}%) w ciągu {$standing->windowDays} dni przy progu {$maxPct}%.";

            $shop->forceFill([
                'in_stock_suspended_at' => $now,
                'in_stock_suspension_reason' => mb_substr($reason, 0, 255),
            ])->save();

            activity()
                ->performedOn($shop)
                ->withProperties([
                    'window_days' => $standing->windowDays,
                    'paid_in_stock_count' => $standing->paidInStockCount,
                    'cancelled_in_stock_count' => $standing->cancelledInStockCount,
                    'rate_bps' => $standing->rateBps,
                    'max_bps' => $standing->maxBps,
                    'min_orders' => $standing->minOrders,
                    'reason' => $reason,
                ])
                ->log('Zawieszono status ofert „Na stanie” po przekroczeniu progu anulowań.');

            $shopId = $shop->id;
            $notice = new InStockSuspendedNotice(
                shop: $shop,
                reason: $reason,
                cancelledCount: $standing->cancelledInStockCount,
                paidCount: $standing->paidInStockCount,
                windowDays: $standing->windowDays,
                maxBps: $standing->maxBps,
            );

            DB::afterCommit(static function () use ($shopId, $notice): void {
                $ownerIds = Member::where('shop_id', $shopId)
                    ->where('role', MemberRole::Owner->value)
                    ->pluck('user_id');
                $owners = User::whereIn('id', $ownerIds)->get();
                if ($owners->isNotEmpty()) {
                    Notification::send($owners, $notice);
                }
            });

            app(EnqueueShopWebhook::class)->forInStockStatusChanged($shop, true, $reason);

            return $this->compute($shop->refresh(), $now);
        }

        return $standing;
    }

    private function compute(Shop $shop, Carbon $now): InStockStandingData
    {
        /** @var array<string, mixed> $policy */
        $policy = $this->settings->get(SettingKey::ShopInStockPolicy);
        $windowDays = (int) ($policy['cancel_rate_window_days'] ?? 30);
        $maxBps = (int) ($policy['cancel_rate_max_bps'] ?? 500);
        $minOrders = (int) ($policy['cancel_rate_min_orders'] ?? 10);

        $windowStart = $now->copy()->subDays($windowDays);

        $base = Order::query()
            ->where('shop_id', $shop->id)
            ->where('fulfilment_mode', FulfilmentMode::InStock->value)
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', $windowStart)
            ->where('paid_at', '<=', $now);

        $paidCount = (clone $base)->count();
        $cancelledCount = (clone $base)->where('cancelled_by_shop', true)->count();

        $cancelledSinceRestore = $shop->in_stock_restored_at === null
            ? $cancelledCount
            : (clone $base)
                ->where('cancelled_by_shop', true)
                ->where('cancelled_at', '>', $shop->in_stock_restored_at)
                ->count();

        $rateBps = $paidCount === 0 ? 0 : (int) round(($cancelledCount * 10000) / $paidCount);
        $ratePercent = $paidCount === 0 ? 0.0 : round(($cancelledCount * 100) / $paidCount, 1);
        $exceeds = InStockEligibility::exceedsCancellationThreshold($cancelledCount, $paidCount, $maxBps, $minOrders);

        return new InStockStandingData(
            shopId: $shop->id,
            shopName: $shop->name,
            windowDays: $windowDays,
            paidInStockCount: $paidCount,
            cancelledInStockCount: $cancelledCount,
            cancelledSinceRestoreCount: $cancelledSinceRestore,
            rateBps: $rateBps,
            ratePercent: $ratePercent,
            maxBps: $maxBps,
            minOrders: $minOrders,
            exceedsThreshold: $exceeds,
            suspended: $shop->in_stock_suspended_at !== null,
            suspendedAt: $shop->in_stock_suspended_at !== null ? CarbonImmutable::instance($shop->in_stock_suspended_at) : null,
            suspensionReason: $shop->in_stock_suspension_reason,
            restoredAt: $shop->in_stock_restored_at !== null ? CarbonImmutable::instance($shop->in_stock_restored_at) : null,
        );
    }
}
