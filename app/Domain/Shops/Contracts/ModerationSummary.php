<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Data\LatestOrderItem;
use App\Domain\Shops\Data\ShopModerationSummary;
use App\Domain\Shops\Data\ShopOperatorSummary;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Odczyt podsumowania sklepów, zamówień, ofert i opinii dla pulpitu administratora. */
class ModerationSummary
{
    public function get(): ShopModerationSummary
    {
        return new ShopModerationSummary(
            visibleReviews: Review::query()->whereNull('hidden_reason')->count(),
            hiddenReviews: Review::query()->whereNotNull('hidden_reason')->count(),
        );
    }

    public function operatorSummary(int $days = 30, int $latestLimit = 8): ShopOperatorSummary
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $tz = (string) config('app.display_timezone');
        $endLocal = now()->timezone($tz)->endOfDay();
        $startLocal = now()->timezone($tz)->subDays($days - 1)->startOfDay();
        $startUtc = $startLocal->copy()->utc();
        $endUtc = $endLocal->copy()->utc();

        $reviews = $this->get();

        $periodAgg = Order::query()
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->selectRaw('COUNT(*) as orders_count, COALESCE(SUM(total_grosze), 0) as total_grosze')
            ->toBase()
            ->first();

        /** @var object{orders_count: int|string, total_grosze: int|string}|null $periodAgg */
        $latestOrders = Order::query()
            ->with('shop:id,name')
            ->select(['id', 'ean13', 'shop_id', 'state', 'total_grosze', 'created_at'])
            ->orderByDesc('id')
            ->limit($latestLimit)
            ->get()
            ->map(fn (Order $order): LatestOrderItem => new LatestOrderItem(
                id: $order->id,
                ean13: $order->ean13,
                shopName: $order->shop->name ?? 'brak danych',
                state: $order->state,
                totalGrosze: $order->total_grosze,
                createdAt: $order->created_at,
            ))
            ->all();

        return new ShopOperatorSummary(
            activeShops: Shop::query()->where('state', ShopState::Active->value)->count(),
            newOrdersCount: Order::query()->where('state', OrderState::New->value)->count(),
            periodOrdersCount: (int) ($periodAgg->orders_count ?? 0),
            periodOrdersTotalGrosze: (int) ($periodAgg->total_grosze ?? 0),
            dailyOrdersCreated: $this->dailySeries(Order::query(), 'created_at', $days),
            dailyOrdersPickedUp: $this->dailySeries(
                Order::query()->where('state', OrderState::PickedUp->value),
                'finished_at',
                $days,
            ),
            dailyOffersPublished: $this->dailySeries(
                Offer::query()->where('state', OfferState::Published->value),
                'created_at',
                $days,
            ),
            visibleReviews: $reviews->visibleReviews,
            hiddenReviews: $reviews->hiddenReviews,
            latestOrders: $latestOrders,
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array<string, int>
     */
    private function dailySeries(Builder $query, string $column, int $days): array
    {
        $tz = (string) config('app.display_timezone');
        $endLocal = now()->timezone($tz)->endOfDay();
        $startLocal = now()->timezone($tz)->subDays($days - 1)->startOfDay();

        $series = [];
        for ($day = $startLocal->copy(); $day->lte($endLocal); $day->addDay()) {
            $series[$day->toDateString()] = 0;
        }

        $rows = $query
            ->whereNotNull($column)
            ->whereBetween($column, [$startLocal->copy()->utc(), $endLocal->copy()->utc()])
            ->selectRaw("DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00') as bucket, COUNT(*) as aggregate")
            ->groupBy('bucket')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            /** @var object{bucket: string, aggregate: int|string} $row */
            $localDate = Carbon::parse((string) $row->bucket, 'UTC')->timezone($tz)->toDateString();
            if (array_key_exists($localDate, $series)) {
                $series[$localDate] += (int) $row->aggregate;
            }
        }

        return $series;
    }
}
