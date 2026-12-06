<?php

namespace App\Filament\Resources\Orders;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\StatusBadges;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Zamówienia wszystkich sklepów do odczytu (wsparcie). Bez danych kontaktowych klientów. */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $slug = 'zamowienia';

    protected static ?string $modelLabel = 'zamówienie';

    protected static ?string $pluralModelLabel = 'Zamówienia sklepów';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?int $navigationSort = 4;

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Nowe zamówienia sklepów';

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-users');
    }

    public static function canView(Model $record): bool
    {
        return Gate::allows('manage-users');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Order::query()
            ->where('state', OrderState::New->value)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'info';
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['ean13', 'id'];
    }

    /** @return Builder<Order> */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return Order::query()->with('shop');
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        if (! $record instanceof Order) {
            return '';
        }

        return $record->ean13 !== null
            ? "Zamówienie #{$record->id} ({$record->ean13})"
            : "Zamówienie #{$record->id}";
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Order) {
            return [];
        }

        return [
            'Sklep' => $record->shop->name ?? 'brak danych',
            'Status' => $record->state->label(),
            'Suma' => self::money($record->total_grosze),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('shop'))
            ->groups([
                Group::make('state')
                    ->label('Status')
                    ->getTitleFromRecordUsing(fn (Order $record): string => $record->state->label()),
                Group::make('created_at')
                    ->label('Data złożenia')
                    ->date(),
            ])
            ->columns([
                TextColumn::make('id')->label('Nr')->sortable(),
                TextColumn::make('ean13')->label('Numer EAN')->placeholder('brak danych')->searchable(),
                TextColumn::make('shop.name')->label('Sklep')->searchable(),
                TextColumn::make('state')->label('Status')->badge()
                    ->formatStateUsing(fn (OrderState $state): string => $state->label())
                    ->color(fn (OrderState $state): string => StatusBadges::color($state))
                    ->icon(fn (OrderState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('total_grosze')->label('Suma')
                    ->formatStateUsing(fn (int $state): string => self::money($state))
                    ->summarize(
                        Sum::make('total_sum')
                            ->label('Razem')
                            ->formatStateUsing(fn (mixed $state): string => self::money((int) $state)),
                    ),
                TextColumn::make('created_at')->label('Złożone')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(collect(OrderState::cases())->mapWithKeys(fn (OrderState $s): array => [$s->value => $s->label()])->all()),
                SelectFilter::make('shop_id')
                    ->label('Sklep')
                    ->relationship('shop', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Szczegóły')
                    ->authorize('manage-users'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $tz = (string) config('app.display_timezone');

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Grid::make(1)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Section::make('Zamówienie')
                                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                                ->schema([
                                    TextEntry::make('id')->label('Nr zamówienia')->prefix('#'),
                                    TextEntry::make('ean13')->label('Numer EAN')->placeholder('brak danych'),
                                    TextEntry::make('shop.name')->label('Sklep')->placeholder('brak danych'),
                                    TextEntry::make('location_summary')
                                        ->label('Placówka odbioru')
                                        ->state(fn (Order $record): string => self::formatLocation($record))
                                        ->columnSpan(['default' => 1, 'sm' => 2]),
                                    TextEntry::make('payment_mode')
                                        ->label('Płatność')
                                        ->formatStateUsing(fn (PaymentMode $state): string => $state->label()),
                                    TextEntry::make('shipping_method_name')
                                        ->label('Metoda wysyłki')
                                        ->placeholder('brak danych')
                                        ->visible(fn (Order $record): bool => $record->isShipping()),
                                    TextEntry::make('shipping_carrier')
                                        ->label('Przewoźnik')
                                        ->placeholder('brak danych')
                                        ->visible(fn (Order $record): bool => $record->isShipping() && $record->shipping_carrier !== null),
                                    TextEntry::make('tracking_number')
                                        ->label('Numer przesyłki')
                                        ->placeholder('brak danych')
                                        ->visible(fn (Order $record): bool => $record->isShipping() && $record->tracking_number !== null),
                                    TextEntry::make('rejection_reason')
                                        ->label('Powód odrzucenia')
                                        ->state(fn (Order $record): ?string => self::rejectionLabel($record))
                                        ->placeholder('brak danych')
                                        ->columnSpanFull(),
                                    TextEntry::make('adjustment_reason')
                                        ->label('Powód korekty')
                                        ->columnSpanFull()
                                        ->visible(fn (Order $record): bool => $record->adjustment_reason !== null),
                                ]),
                            Section::make('Pozycje')
                                ->schema([
                                    RepeatableEntry::make('items')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Order $record): array => $record->items->map(fn (OrderItem $item): array => [
                                            'catalog' => $item->area->label().' · '.$item->legacy_id,
                                            'name' => $item->name.($item->variant !== '' ? " ({$item->variant})" : ''),
                                            'price' => self::money($item->price_grosze),
                                            'regular_price' => $item->regular_price_grosze !== null ? self::money($item->regular_price_grosze) : 'brak',
                                            'qty_sum' => $item->qty.' szt. · '.self::money($item->price_grosze * $item->qty),
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('catalog')->label('Katalog'),
                                            TextEntry::make('name')->label('Pozycja'),
                                            TextEntry::make('price')->label('Cena z zamówienia'),
                                            TextEntry::make('regular_price')->label('Cena regularna'),
                                            TextEntry::make('qty_sum')->label('Ilość i wartość'),
                                        ])
                                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 5]),
                                ]),
                            Section::make('Historia zdarzeń')
                                ->schema([
                                    RepeatableEntry::make('events')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Order $record): array => $record->events()->with('actor')->get()->map(fn (OrderEvent $event): array => [
                                            'occurred_at' => $event->occurred_at->timezone($tz)->format('d.m.Y H:i'),
                                            'transition' => ($event->from_state?->label() ?? 'brak danych').' → '.$event->to_state->label(),
                                            'actor' => $event->actor->name ?? 'system',
                                            'reason' => $event->reason ?? 'brak danych',
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('occurred_at')->label('Kiedy'),
                                            TextEntry::make('transition')->label('Przejście stanu'),
                                            TextEntry::make('actor')->label('Aktor'),
                                            TextEntry::make('reason')->label('Powód'),
                                        ])
                                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 4]),
                                ]),
                        ]),
                    Section::make('Status i terminy')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('state')->label('Status')->badge()
                                ->formatStateUsing(fn (OrderState $state): string => $state->label())
                                ->color(fn (OrderState $state): string => StatusBadges::color($state))
                                ->icon(fn (OrderState $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('total_grosze')->label('Suma')
                                ->formatStateUsing(fn (int $state): string => self::money($state)),
                            TextEntry::make('created_at')->label('Złożone')
                                ->dateTime()
                                ->timezone($tz),
                            TextEntry::make('decided_at')->label('Decyzja sklepu')
                                ->dateTime()
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('finished_at')->label('Zakończone')
                                ->dateTime()
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('version')->label('Wersja'),
                        ]),
                ]),
        ]);
    }

    public static function money(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', ' ').' zł';
    }

    private static function formatLocation(Order $order): string
    {
        $order->loadMissing('location');
        $location = $order->location;
        if ($location === null) {
            return 'brak danych';
        }

        $parts = array_filter([
            $location->name,
            $location->city,
            $location->address,
        ], static fn (?string $part): bool => filled($part));

        return $parts !== [] ? implode(', ', $parts) : 'brak danych';
    }

    private static function rejectionLabel(Order $order): ?string
    {
        if ($order->rejection_code === null) {
            return null;
        }

        if ($order->rejection_code === 'inne') {
            return filled($order->note) ? $order->note : Order::REJECTION_CODES['inne'];
        }

        return Order::REJECTION_CODES[$order->rejection_code] ?? $order->rejection_code;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
