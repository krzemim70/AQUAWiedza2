<?php

namespace App\Filament\Shop\Resources\StockItems\Pages;

use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Models\StockItem;
use App\Filament\Shop\Resources\StockItems\StockItemResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListStockItems extends ListRecords
{
    protected static string $resource = StockItemResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;
        $base = StockItem::query()->where('shop_id', $shopId);

        $total = (clone $base)->count();
        $sellable = (clone $base)->where('sellable_qty', '>', 0)->count();
        $quarantine = (clone $base)->where('quarantine_qty', '>', 0)->count();
        $lowStock = (clone $base)
            ->where('active', true)
            ->where('min_qty', '>', 0)
            ->whereColumn('sellable_qty', '<', 'min_qty')
            ->count();
        $linked = (clone $base)->whereHas('offer')->count();
        $private = (clone $base)->whereNull('area')->count();

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'sellable' => Tab::make('Na sprzedaży')
                ->badge($sellable)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('sellable_qty', '>', 0)),
            'quarantine' => Tab::make('Kwarantanna')
                ->badge($quarantine)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('quarantine_qty', '>', 0)),
            'low_stock' => Tab::make('Braki (< min.)')
                ->badge($lowStock)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->where('active', true)
                    ->where('min_qty', '>', 0)
                    ->whereColumn('sellable_qty', '<', 'min_qty')),
            'linked' => Tab::make('Powiązane z ofertą')
                ->badge($linked)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('offer')),
            'private' => Tab::make('Prywatne')
                ->badge($private)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('area')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Nowa pozycja')
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema(StockItemResource::formFields())
                ->action(fn (array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(SaveStockItem::class)->handle(
                        Support::user(),
                        Support::shop(),
                        StockItemResource::toDto($data),
                    ),
                ))
                ->successNotificationTitle('Dodano pozycję do kartoteki magazynu'),
            Action::make('exportCsv')
                ->label('Eksport CSV stanów')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.stock-csv', Support::shop())),
        ];
    }
}
