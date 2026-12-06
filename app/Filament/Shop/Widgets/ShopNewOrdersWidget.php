<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Tabela nowych zamówień na pulpicie sklepu (maks. 4 kolumny domyślne pod 320 px, pełna izolacja tenanta). */
class ShopNewOrdersWidget extends TableWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Filament::getTenant() instanceof Shop;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Nowe zamówienia do decyzji')
            ->query(fn (): Builder => Order::query()
                ->where('shop_id', Support::shop()->id)
                ->where('state', OrderState::New->value)
                ->with(['contact', 'location'])
                ->orderByDesc('id'))
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('Brak nowych zamówień')
            ->emptyStateDescription('Gdy klient złoży zamówienie, pojawi się tutaj do decyzji.')
            ->recordUrl(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('id')
                    ->label('Nr')
                    ->prefix('#')
                    ->sortable(),
                TextColumn::make('customer')
                    ->label('Klient')
                    ->getStateUsing(fn (Order $record): ?string => $record->contactVisible() ? $record->contact?->nick : null)
                    ->placeholder('brak danych'),
                TextColumn::make('total_grosze')
                    ->label('Kwota')
                    ->formatStateUsing(fn (int $state): string => Support::money($state)),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderState $state): string => $state->label())
                    ->color(fn (OrderState $state): string => StatusBadges::color($state))
                    ->icon(fn (OrderState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Złożone')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
