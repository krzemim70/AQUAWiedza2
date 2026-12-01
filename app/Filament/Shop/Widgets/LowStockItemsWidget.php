<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Models\StockItem;
use App\Filament\Shop\Resources\StockItems\StockItemResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Widżet pulpitu sklepu: lista braków poniżej stanu minimalnego (`sellable_qty < min_qty`). */
class LowStockItemsWidget extends TableWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Support::canReadBackoffice();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Braki poniżej stanu minimalnego')
            ->emptyStateHeading('Wszystkie pozycje spełniają stan minimalny')
            ->query(fn (): Builder => StockItem::query()
                ->with('location')
                ->where('shop_id', Support::shop()->id)
                ->where('active', true)
                ->where('min_qty', '>', 0)
                ->whereColumn('sellable_qty', '<', 'min_qty')
                ->orderBy('sellable_qty')
                ->orderBy('id'))
            ->columns([
                TextColumn::make('name')
                    ->label('Pozycja')
                    ->wrap(),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sellable_qty')
                    ->label('Na sprzedaży')
                    ->badge()
                    ->color('danger'),
                TextColumn::make('min_qty')
                    ->label('Minimum'),
                TextColumn::make('deficit')
                    ->label('Brakuje')
                    ->getStateUsing(fn (StockItem $record): string => (max(0, $record->min_qty - $record->sellable_qty)).' '.$record->unit->label()),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Otwórz')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (StockItem $record): string => StockItemResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
