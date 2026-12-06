<?php

namespace App\Filament\Shop\Resources\Orders\Pages;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Filament\Shop\Resources\Orders\Widgets\ShopOrderStatsWidget;
use App\Filament\Shop\Support;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            ShopOrderStatsWidget::class,
        ];
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = Order::query()
            ->where('shop_id', Support::shop()->id)
            ->toBase()
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->all();

        $total = (int) array_sum($counts);
        $inProgressStates = [
            OrderState::AwaitingCustomer->value,
            OrderState::Confirmed->value,
            OrderState::Paid->value,
            OrderState::Preparing->value,
            OrderState::Ready->value,
            OrderState::Shipped->value,
        ];
        $closedStates = [
            OrderState::Rejected->value,
            OrderState::Closed->value,
        ];

        $inProgress = 0;
        foreach ($inProgressStates as $state) {
            $inProgress += (int) ($counts[$state] ?? 0);
        }

        $closed = 0;
        foreach ($closedStates as $state) {
            $closed += (int) ($counts[$state] ?? 0);
        }

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'new' => Tab::make('Nowe')
                ->badge((int) ($counts[OrderState::New->value] ?? 0))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', OrderState::New->value)),
            'in_progress' => Tab::make('W realizacji')
                ->badge($inProgress)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('state', $inProgressStates)),
            'picked_up' => Tab::make('Odebrane')
                ->badge((int) ($counts[OrderState::PickedUp->value] ?? 0))
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', OrderState::PickedUp->value)),
            'closed_or_rejected' => Tab::make('Odrzucone i zamknięte')
                ->badge($closed)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('state', $closedStates)),
        ];
    }
}
