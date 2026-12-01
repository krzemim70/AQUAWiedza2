<?php

namespace App\Filament\Resources\Shops\Pages;

use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Resources\Shops\ShopResource;
use App\Filament\StatusBadges;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListShops extends ListRecords
{
    protected static string $resource = ShopResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = Shop::query()
            ->toBase()
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->all();

        $total = (int) array_sum($counts);
        $inStockSuspendedCount = Shop::query()->whereNotNull('in_stock_suspended_at')->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'in_stock_suspended' => Tab::make('Zawieszone „Na stanie”')
                ->badge($inStockSuspendedCount)
                ->badgeColor($inStockSuspendedCount > 0 ? 'danger' : 'gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('in_stock_suspended_at')),
            'active' => Tab::make(ShopState::Active->label())
                ->badge((int) ($counts[ShopState::Active->value] ?? 0))
                ->badgeColor(StatusBadges::color(ShopState::Active))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ShopState::Active->value)),
            'preparation' => Tab::make(ShopState::Preparation->label())
                ->badge((int) ($counts[ShopState::Preparation->value] ?? 0))
                ->badgeColor(StatusBadges::color(ShopState::Preparation))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ShopState::Preparation->value)),
            'verification' => Tab::make(ShopState::Verification->label())
                ->badge((int) ($counts[ShopState::Verification->value] ?? 0))
                ->badgeColor(StatusBadges::color(ShopState::Verification))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ShopState::Verification->value)),
            'suspended' => Tab::make(ShopState::Suspended->label())
                ->badge((int) ($counts[ShopState::Suspended->value] ?? 0))
                ->badgeColor(StatusBadges::color(ShopState::Suspended))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ShopState::Suspended->value)),
            'ended' => Tab::make(ShopState::Ended->label())
                ->badge((int) ($counts[ShopState::Ended->value] ?? 0))
                ->badgeColor(StatusBadges::color(ShopState::Ended))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ShopState::Ended->value)),
        ];
    }
}
