<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\CashflowSummaryCalculator;
use App\Domain\Shops\Data\CashflowPeriodReport;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Buduje deterministyczne zestawienie operacyjne przychodów, rozchodów, VAT oraz szacunkowej marży za wskazany okres.
 */
class BuildCashflowReport
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(
        User $actor,
        Shop $shop,
        DateTimeInterface $fromDate,
        DateTimeInterface $toDate,
        ?int $locationId = null,
    ): CashflowPeriodReport {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeRead, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do odczytu modułu magazynu.');
        if (! $actor->is_admin) {
            $this->access->authorizeBackofficeRead($actor, $shop);
        }

        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $fromLocal = Carbon::instance($fromDate)->setTimezone($tz)->startOfDay();
        $toLocal = Carbon::instance($toDate)->setTimezone($tz)->startOfDay();
        if ($toLocal->lt($fromLocal)) {
            [$fromLocal, $toLocal] = [$toLocal, $fromLocal];
        }

        $fromDateString = $fromLocal->toDateString();
        $toDateString = $toLocal->toDateString();
        $fromUtc = $fromLocal->copy()->utc();
        $toUtcExclusive = $toLocal->copy()->addDay()->startOfDay()->utc();

        $entries = $this->entriesForPeriod($shop->id, $fromDateString, $toDateString, $locationId);
        $cogs = $this->calculateCogs($shop->id, $fromUtc, $toUtcExclusive, $locationId);

        return CashflowSummaryCalculator::summarize(
            shopId: $shop->id,
            fromDate: $fromDateString,
            toDate: $toDateString,
            entries: $entries,
            cogsNetGrosze: $cogs['net_grosze'],
            cogsEstimated: $cogs['estimated'],
            cogsMissingItemsCount: $cogs['missing_items'],
            locationId: $locationId,
        );
    }

    /**
     * @return Collection<int, CashflowEntry>
     */
    public function entriesForPeriod(int $shopId, string $fromDate, string $toDate, ?int $locationId = null): Collection
    {
        $query = CashflowEntry::query()
            ->with('location:id,name')
            ->where('shop_id', $shopId)
            ->whereDate('occurred_on', '>=', $fromDate)
            ->whereDate('occurred_on', '<=', $toDate);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query->orderBy('occurred_on')->orderBy('id')->get();
    }

    /**
     * @return array{net_grosze: int, estimated: bool, missing_items: int}
     */
    private function calculateCogs(int $shopId, Carbon $fromUtc, Carbon $toUtcExclusive, ?int $locationId): array
    {
        $counterQuery = CounterSale::query()
            ->where('shop_id', $shopId)
            ->whereNull('voided_at')
            ->where('sold_at', '>=', $fromUtc)
            ->where('sold_at', '<', $toUtcExclusive);

        if ($locationId !== null) {
            $counterQuery->where('location_id', $locationId);
        }

        $cogsNet = (int) $counterQuery->sum('cost_net_grosze');
        $estimated = false;
        $missingItems = 0;

        $ordersQuery = Order::query()
            ->with('items')
            ->where('shop_id', $shopId)
            ->whereNotIn('state', [OrderState::Closed->value, OrderState::Rejected->value])
            ->where(function ($q) use ($fromUtc, $toUtcExclusive): void {
                $q->where(function ($online) use ($fromUtc, $toUtcExclusive): void {
                    $online->where('payment_mode', PaymentMode::Online->value)
                        ->where('paid_at', '>=', $fromUtc)
                        ->where('paid_at', '<', $toUtcExclusive);
                })->orWhere(function ($pickup) use ($fromUtc, $toUtcExclusive): void {
                    $pickup->where('payment_mode', PaymentMode::AtPickup->value)
                        ->where('state', OrderState::PickedUp->value)
                        ->where('finished_at', '>=', $fromUtc)
                        ->where('finished_at', '<', $toUtcExclusive);
                });
            });

        if ($locationId !== null) {
            $ordersQuery->where('location_id', $locationId);
        }

        $orders = $ordersQuery->get();
        if ($orders->isEmpty()) {
            return ['net_grosze' => $cogsNet, 'estimated' => false, 'missing_items' => 0];
        }

        $offerIds = [];
        foreach ($orders as $order) {
            if ($order->paid_grosze > 0 && $order->refunded_grosze >= $order->paid_grosze) {
                continue;
            }
            foreach ($order->items as $item) {
                $offerIds[] = $item->offer_id;
            }
        }
        $offerIds = array_values(array_unique($offerIds));

        /** @var array<int, Offer> $offers */
        $offers = $offerIds === []
            ? []
            : Offer::query()
                ->with('stockItem:id,last_cost_net_grosze')
                ->whereIn('id', $offerIds)
                ->get()
                ->keyBy('id')
                ->all();

        foreach ($orders as $order) {
            if ($order->paid_grosze > 0 && $order->refunded_grosze >= $order->paid_grosze) {
                continue;
            }

            foreach ($order->items as $item) {
                $effectiveQty = max(0, ($item->qty_confirmed ?? $item->qty) - $item->refunded_qty);
                if ($effectiveQty === 0) {
                    continue;
                }

                $unitCost = ($offers[$item->offer_id] ?? null)?->stockItem?->last_cost_net_grosze;
                if ($unitCost === null) {
                    $missingItems++;

                    continue;
                }

                $cogsNet += $effectiveQty * $unitCost;
                $estimated = true;
            }
        }

        return [
            'net_grosze' => $cogsNet,
            'estimated' => $estimated,
            'missing_items' => $missingItems,
        ];
    }
}
