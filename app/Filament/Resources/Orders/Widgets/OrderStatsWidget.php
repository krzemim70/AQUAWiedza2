<?php

namespace App\Filament\Resources\Orders\Widgets;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Filament\Resources\Orders\OrderResource;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

/** 3-kartowy pasek podsumowania zamówień nad tabelą `/admin/zamowienia`. */
class OrderStatsWidget extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    public static function canView(): bool
    {
        return Gate::allows('manage-users');
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $newCount = Order::query()
            ->where('state', OrderState::New->value)
            ->count();

        $inProgressCount = Order::query()
            ->whereIn('state', [
                OrderState::AwaitingCustomer->value,
                OrderState::Confirmed->value,
                OrderState::Paid->value,
                OrderState::Preparing->value,
                OrderState::Ready->value,
            ])
            ->count();

        $since = now()->subDays(30);
        $last30Query = Order::query()
            ->where('created_at', '>=', $since)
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

            Stat::make('Wartość zamówień (30 dni)', OrderResource::money($last30Total))
                ->description('Aktywne i odebrane zamówienia: '.$last30Count)
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('primary'),
        ];
    }
}
