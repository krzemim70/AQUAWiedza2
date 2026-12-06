<?php

namespace App\Filament\Shop\Resources\Orders\Widgets;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Support;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** 3-kartowy pasek podsumowania zamówień nad tabelą `/panel-sklepu/{tenant}/zamowienia`. */
class ShopOrderStatsWidget extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    public static function canView(): bool
    {
        return Filament::getTenant() instanceof Shop;
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $shopId = Support::shop()->id;

        $newCount = Order::query()
            ->where('shop_id', $shopId)
            ->where('state', OrderState::New->value)
            ->count();

        $inProgressCount = Order::query()
            ->where('shop_id', $shopId)
            ->whereIn('state', [
                OrderState::AwaitingCustomer->value,
                OrderState::Confirmed->value,
                OrderState::Paid->value,
                OrderState::Preparing->value,
                OrderState::Ready->value,
                OrderState::Shipped->value,
            ])
            ->count();

        $last30Query = Order::query()
            ->where('shop_id', $shopId)
            ->where('created_at', '>=', now()->subDays(30))
            ->whereNotIn('state', [OrderState::Rejected->value, OrderState::Closed->value]);

        $last30Count = (clone $last30Query)->count();
        $last30Total = (int) (clone $last30Query)->sum('total_grosze');

        return [
            Stat::make('Nowe zamówienia', (string) $newCount)
                ->description('Czekają na decyzję sklepu')
                ->icon(Heroicon::OutlinedSparkles)
                ->color($newCount > 0 ? 'warning' : 'success'),

            Stat::make('W realizacji', (string) $inProgressCount)
                ->description('Potwierdzone, opłacone i gotowe do odbioru')
                ->icon(Heroicon::OutlinedClock)
                ->color('info'),

            Stat::make('Wartość zamówień (30 dni)', Support::money($last30Total))
                ->description('Aktywne i odebrane zamówienia: '.$last30Count)
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('primary'),
        ];
    }
}
