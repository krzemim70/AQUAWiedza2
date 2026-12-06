<?php

namespace App\Filament\Widgets;

use App\Domain\Admin\Actions\BuildOperatorSummary;
use App\Domain\Shops\Data\LatestOrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\StatusBadges;
use App\Filament\Support;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/** Rząd 3 pulpitu `/admin`: 8 najnowszych zamówień bez danych kontaktowych klientów. */
class LatestOrdersWidget extends TableWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Gate::allows('manage-settings');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Najnowsze zamówienia')
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->emptyStateHeading('Brak zamówień')
            ->recordUrl(fn (array $record): string => self::orderUrl((int) $record['id']))
            ->columns([
                TextColumn::make('id')
                    ->label('Nr')
                    ->url(fn (array $record): string => self::orderUrl((int) $record['id'])),
                TextColumn::make('ean13')
                    ->label('Numer EAN')
                    ->placeholder('brak danych')
                    ->toggleable(),
                TextColumn::make('shop_name')
                    ->label('Sklep'),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderState $state): string => $state->label())
                    ->color(fn (OrderState $state): string => StatusBadges::color($state))
                    ->icon(fn (OrderState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('total_grosze')
                    ->label('Kwota')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 100, 2, ',', ' ').' zł'),
                TextColumn::make('created_at')
                    ->label('Złożone')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (array $record): string => self::orderUrl((int) $record['id'])),
            ]);
    }

    /**
     * @return array<int, array{id: int, ean13: ?string, shop_name: string, state: OrderState, total_grosze: int, created_at: CarbonInterface}>
     */
    private function rows(): array
    {
        $orders = app(BuildOperatorSummary::class)->handle(Support::user(), 30)->latestOrders;
        $rows = [];

        foreach ($orders as $order) {
            /** @var LatestOrderItem $order */
            $rows[$order->id] = [
                'id' => $order->id,
                'ean13' => $order->ean13,
                'shop_name' => $order->shopName,
                'state' => $order->state,
                'total_grosze' => $order->totalGrosze,
                'created_at' => $order->createdAt,
            ];
        }

        return $rows;
    }

    private static function orderUrl(int $orderId): string
    {
        if (Route::has('filament.admin.resources.zamowienia.view')) {
            return OrderResource::getUrl('view', ['record' => $orderId]);
        }

        return url('/admin/zamowienia/'.$orderId);
    }
}
