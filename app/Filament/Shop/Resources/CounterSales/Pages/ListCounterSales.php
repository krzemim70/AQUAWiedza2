<?php

namespace App\Filament\Shop\Resources\CounterSales\Pages;

use App\Domain\Shops\Models\CounterSale;
use App\Filament\Shop\Pages\CounterSalePage;
use App\Filament\Shop\Resources\CounterSales\CounterSaleResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListCounterSales extends ListRecords
{
    protected static string $resource = CounterSaleResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;
        $base = CounterSale::query()->where('shop_id', $shopId);

        $total = (clone $base)->count();
        $active = (clone $base)->whereNull('voided_at')->count();
        $voided = (clone $base)->whereNotNull('voided_at')->count();

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'active' => Tab::make('Zatwierdzone')
                ->badge($active)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('voided_at')),
            'voided' => Tab::make('Anulowane (storno)')
                ->badge($voided)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('voided_at')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pos')
                ->label('Nowa sprzedaż z lady')
                ->icon(Heroicon::OutlinedQrCode)
                ->url(fn (): string => CounterSalePage::getUrl(tenant: Support::shop())),
        ];
    }
}
