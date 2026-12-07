<?php

namespace App\Filament\Shop\Resources\Orders;

use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\CancelInStockOrder;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\ProposeOrderAdjustment;
use App\Domain\Shops\Actions\RejectOrder;
use App\Domain\Shops\Actions\ShipOrder;
use App\Domain\Shops\Data\CancelInStockOrderData;
use App\Domain\Shops\Data\ShipOrderData;
use App\Domain\Shops\LocalDelivery;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\InStockCancelReason;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\OrderMessages;
use App\Filament\Shop\Resources\Orders\Pages\ListOrders;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
use App\Livewire\Shop\OrderMessagesThread;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Zamówienia sklepu: lista z zakładkami, grupowaniem, podsumowaniem oraz filtrami stanu i trybu, szczegóły 2/3 + 1/3 i czynności zależne od stanu. */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $slug = 'zamowienia';

    protected static ?string $modelLabel = 'zamówienie';

    protected static ?string $pluralModelLabel = 'Zamówienia';

    protected static string|UnitEnum|null $navigationGroup = 'Sprzedaż';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'id';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Nowe zamówienia czekające na decyzję';

    public static function canViewAny(): bool
    {
        return Support::supportsProducts();
    }

    public static function canView(Model $record): bool
    {
        return Support::supportsProducts()
            && $record instanceof Order
            && $record->shop_id === Filament::getTenant()?->getKey();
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
        if (! Support::supportsProducts()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return null;
        }

        $newCount = Order::query()
            ->where('shop_id', $shop->id)
            ->where('state', OrderState::New->value)
            ->count();
        $unreadCount = app(OrderMessages::class)->unreadCountForShop($shop->id);

        if ($newCount === 0 && $unreadCount === 0) {
            return null;
        }
        if ($unreadCount === 0) {
            return (string) $newCount;
        }
        if ($newCount === 0) {
            return "{$unreadCount} wiad.";
        }

        return "{$newCount} · {$unreadCount} wiad.";
    }

    public static function getNavigationBadgeTooltip(): string|Htmlable|null
    {
        if (! Support::supportsProducts()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return static::$navigationBadgeTooltip;
        }

        $newCount = Order::query()
            ->where('shop_id', $shop->id)
            ->where('state', OrderState::New->value)
            ->count();
        $unreadCount = app(OrderMessages::class)->unreadCountForShop($shop->id);

        if ($unreadCount === 0) {
            return 'Nowe zamówienia czekające na decyzję';
        }
        if ($newCount === 0) {
            return "Nieprzeczytane wiadomości od klientów: {$unreadCount}";
        }

        return "Nowe zamówienia: {$newCount}; nieprzeczytane wiadomości: {$unreadCount}";
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['ean13', 'id'];
    }

    /** @return Builder<Order> */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return Order::query()->with(['location', 'contact']);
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
            'Status' => $record->state->label(),
            'Kwota' => Support::money($record->total_grosze),
            'Placówka' => $record->location->name ?? 'brak danych',
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['contact', 'location'])->withCount([
                'messages as unread_customer_messages_count' => static function ($q): void {
                    $q->where('author_role', OrderMessageAuthor::Customer->value)
                        ->whereNull('read_at')
                        ->whereNull('pseudonymized_at');
                },
            ]))
            ->groups([
                Group::make('state')
                    ->label('Status')
                    ->getTitleFromRecordUsing(fn (Order $record): string => $record->state->label()),
                Group::make('created_at')
                    ->label('Data złożenia')
                    ->date(),
            ])
            ->columns([
                TextColumn::make('id')
                    ->label('Nr')
                    ->prefix('#')
                    ->sortable(),
                TextColumn::make('fulfilment_mode')
                    ->label('Tryb')
                    ->badge()
                    ->formatStateUsing(fn (FulfilmentMode $state): string => $state->label())
                    ->color(fn (FulfilmentMode $state): string => $state === FulfilmentMode::InStock ? 'success' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('fulfilment_method')
                    ->label('Realizacja')
                    ->badge()
                    ->formatStateUsing(fn (FulfilmentMethod $state): string => $state->label())
                    ->color(fn (FulfilmentMethod $state): string => in_array($state, [FulfilmentMethod::Delivery, FulfilmentMethod::Shipping], true) ? 'info' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderState $state): string => $state->label())
                    ->color(fn (OrderState $state): string => StatusBadges::color($state))
                    ->icon(fn (OrderState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('customer')
                    ->label('Klient')
                    ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->nick : null)
                    ->description(function (Order $r): ?string {
                        if (! $r->contactVisible()) {
                            return null;
                        }
                        $count = (int) ($r->getAttribute('unread_customer_messages_count') ?? 0);

                        return $count > 0 ? "Nieprzeczytane wiadomości: {$count}" : null;
                    })
                    ->placeholder('brak danych'),
                TextColumn::make('unread_messages_count')
                    ->label('Wiadomości')
                    ->badge()
                    ->getStateUsing(function (Order $r): ?string {
                        if (! $r->contactVisible()) {
                            return null;
                        }
                        $count = (int) ($r->getAttribute('unread_customer_messages_count') ?? 0);

                        return $count > 0 ? "{$count} nowe" : null;
                    })
                    ->color('info')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_grosze')
                    ->label('Suma')
                    ->formatStateUsing(fn (int $state): string => Support::money($state))
                    ->summarize(
                        Sum::make('total_sum')
                            ->label('Razem')
                            ->formatStateUsing(fn (mixed $state): string => Support::money((int) $state)),
                    ),
                TextColumn::make('ean13')
                    ->label('Numer EAN')
                    ->placeholder('brak danych')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payment_mode')
                    ->label('Płatność')
                    ->formatStateUsing(fn (PaymentMode $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Złożone')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(collect(OrderState::cases())->mapWithKeys(fn (OrderState $s): array => [$s->value => $s->label()])->all()),
                SelectFilter::make('fulfilment_mode')
                    ->label('Tryb realizacji')
                    ->options(collect(FulfilmentMode::cases())->mapWithKeys(fn (FulfilmentMode $m): array => [$m->value => $m->label()])->all()),
                SelectFilter::make('fulfilment_method')
                    ->label('Metoda realizacji')
                    ->options(collect(FulfilmentMethod::cases())->mapWithKeys(fn (FulfilmentMethod $m): array => [$m->value => $m->label()])->all()),
                SelectFilter::make('payment_mode')
                    ->label('Płatność')
                    ->options(collect(PaymentMode::cases())->mapWithKeys(fn (PaymentMode $p): array => [$p->value => $p->label()])->all()),
                Filter::make('unread_messages')
                    ->label('Nieprzeczytane wiadomości')
                    ->query(function (Builder $query) {
                        $now = now();

                        return $query->whereNull('pseudonymized_at')
                            ->where(static function ($q) use ($now): void {
                                $q->whereNull('pseudonymize_at')
                                    ->orWhere('pseudonymize_at', '>', $now);
                            })
                            ->whereHas('messages', static function ($q): void {
                                $q->where('author_role', OrderMessageAuthor::Customer->value)
                                    ->whereNull('read_at')
                                    ->whereNull('pseudonymized_at');
                            });
                    }),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (Order $r): string => self::getUrl('view', ['record' => $r])),
                ActionGroup::make(self::actions())->label('Akcje'),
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
                                    TextEntry::make('fulfilment_mode')->label('Tryb oferty')->badge()
                                        ->formatStateUsing(fn (FulfilmentMode $state): string => $state->label())
                                        ->color(fn (FulfilmentMode $state): string => $state === FulfilmentMode::InStock ? 'success' : 'gray'),
                                    TextEntry::make('fulfilment_method')->label('Metoda realizacji')->badge()
                                        ->formatStateUsing(fn (FulfilmentMethod $state): string => $state->label())
                                        ->color(fn (FulfilmentMethod $state): string => in_array($state, [FulfilmentMethod::Delivery, FulfilmentMethod::Shipping], true) ? 'info' : 'gray'),
                                    TextEntry::make('shipping_method_name')->label('Metoda wysyłki')
                                        ->placeholder('brak danych')
                                        ->visible(fn (Order $r): bool => $r->isShipping()),
                                    TextEntry::make('payment_mode')->label('Płatność')
                                        ->formatStateUsing(fn (PaymentMode $state): string => $state->label()),
                                    TextEntry::make('location.name')
                                        ->label(fn (Order $r): string => match (true) {
                                            $r->isShipping() => 'Placówka nadania',
                                            $r->isDelivery() => 'Placówka realizująca dowóz',
                                            default => 'Placówka odbioru',
                                        })
                                        ->placeholder('brak danych'),
                                    TextEntry::make('cancel_reason_code')->label('Powód anulowania „Na stanie”')
                                        ->formatStateUsing(fn (Order $r): string => ($r->cancel_reason_code?->label() ?? 'brak danych').($r->note !== null ? " ({$r->note})" : ''))
                                        ->columnSpanFull()
                                        ->visible(fn (Order $r): bool => $r->cancel_reason_code !== null),
                                    TextEntry::make('rejection_code')->label('Powód odrzucenia')->placeholder('brak danych')
                                        ->formatStateUsing(fn (Order $r): string => match (true) {
                                            $r->rejection_code === null => 'brak danych',
                                            $r->rejection_code === 'inne' => $r->note ?? 'Inne',
                                            default => Order::REJECTION_CODES[$r->rejection_code] ?? $r->rejection_code,
                                        })
                                        ->columnSpanFull(),
                                    TextEntry::make('adjustment_reason')->label('Powód korekty')
                                        ->columnSpanFull()
                                        ->visible(fn (Order $r): bool => $r->adjustment_reason !== null),
                                ]),
                            Section::make('Klient')
                                ->columns(['default' => 1, 'sm' => 3])
                                ->schema([
                                    TextEntry::make('nick')->label('Nick')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->nick : null)
                                        ->placeholder('Dane usunięte po okresie przechowywania'),
                                    TextEntry::make('email')->label('E-mail')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->email : null)
                                        ->placeholder('brak danych'),
                                    TextEntry::make('phone')->label('Telefon')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->phone : null)
                                        ->placeholder('brak danych'),
                                ]),
                            Section::make('Adres dostawy')
                                ->columns(['default' => 1, 'sm' => 3])
                                ->visible(fn (Order $r): bool => $r->isDelivery() || $r->isShipping())
                                ->schema([
                                    TextEntry::make('delivery_address')
                                        ->label('Adres dostawy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->formattedDeliveryAddress() : null)
                                        ->placeholder('Dane usunięte po okresie przechowywania')
                                        ->visible(fn (Order $r): bool => $r->isDelivery())
                                        ->columnSpan(['default' => 1, 'sm' => 2]),
                                    TextEntry::make('delivery_distance')
                                        ->label('Odległość od placówki')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() && $r->contact?->delivery_distance_km !== null
                                            ? LocalDelivery::formatKm($r->contact->delivery_distance_km).' km'
                                            : null)
                                        ->placeholder('brak danych')
                                        ->visible(fn (Order $r): bool => $r->isDelivery()),
                                    TextEntry::make('shipping_recipient_name')
                                        ->label('Odbiorca')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->shipping_recipient_name : null)
                                        ->placeholder('Dane usunięte po okresie przechowywania')
                                        ->visible(fn (Order $r): bool => $r->isShipping()),
                                    TextEntry::make('shipping_address')
                                        ->label('Adres dostawy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->formattedShippingAddress() : null)
                                        ->placeholder('Dane usunięte po okresie przechowywania')
                                        ->visible(fn (Order $r): bool => $r->isShipping()),
                                    TextEntry::make('shipping_phone')
                                        ->label('Telefon dla kuriera')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->shipping_phone : null)
                                        ->placeholder('brak danych')
                                        ->visible(fn (Order $r): bool => $r->isShipping()),
                                ]),
                            Section::make('Przesyłka kurierska')
                                ->columns(['default' => 1, 'sm' => 3])
                                ->visible(fn (Order $r): bool => $r->isShipping() && ($r->shipping_carrier !== null || $r->tracking_number !== null))
                                ->schema([
                                    TextEntry::make('shipping_carrier')
                                        ->label('Przewoźnik')
                                        ->placeholder('brak danych'),
                                    TextEntry::make('tracking_number')
                                        ->label('Numer przesyłki')
                                        ->placeholder('brak danych'),
                                    TextEntry::make('shipped_at')
                                        ->label('Wysłano')
                                        ->dateTime()
                                        ->timezone($tz)
                                        ->placeholder('brak danych'),
                                ]),
                            Section::make('Faktura na firmę (nabij NIP na paragonie)')
                                ->columns(['default' => 1, 'sm' => 3])
                                ->visible(fn (Order $r): bool => $r->contactVisible() && $r->invoice !== null)
                                ->schema([
                                    TextEntry::make('invoice_nip')->label('NIP nabywcy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->invoice?->buyer_nip : null)
                                        ->placeholder('brak danych'),
                                    TextEntry::make('invoice_company')->label('Nazwa firmy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->invoice?->company_name : null)
                                        ->placeholder('brak danych'),
                                    TextEntry::make('invoice_address')->label('Adres firmy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->invoice?->address : null)
                                        ->placeholder('brak danych'),
                                ]),
                            Section::make('Pozycje')
                                ->schema([
                                    RepeatableEntry::make('items')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Order $r): array => $r->items->map(fn (OrderItem $i): array => [
                                            'name' => $i->name.($i->variant !== '' ? " ({$i->variant})" : ''),
                                            'price' => Support::money($i->price_grosze),
                                            'qty' => $i->qty,
                                            'qty_confirmed' => $i->qty_confirmed ?? 'brak',
                                            'sum' => Support::money($i->price_grosze * $i->qty),
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('name')->label('Pozycja'),
                                            TextEntry::make('price')->label('Cena jednostkowa'),
                                            TextEntry::make('qty')->label('Zamówiono'),
                                            TextEntry::make('qty_confirmed')->label('Potwierdzono'),
                                            TextEntry::make('sum')->label('Wartość zamówiona'),
                                        ])
                                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 5]),
                                ]),
                            Section::make('Wiadomości z klientem')
                                ->schema([
                                    LivewireComponent::make(OrderMessagesThread::class),
                                ]),
                            Section::make('Historia zdarzeń')
                                ->schema([
                                    RepeatableEntry::make('history')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Order $r): array => $r->events()->with('actor')->get()->map(fn (OrderEvent $e): array => [
                                            'at' => $e->occurred_at->timezone($tz)->format('d.m.Y H:i'),
                                            'state' => $e->to_state->label(),
                                            'actor' => $e->actor->name ?? 'system',
                                            'reason' => $e->reason ?? 'brak danych',
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('at')->label('Kiedy'),
                                            TextEntry::make('state')->label('Stan'),
                                            TextEntry::make('actor')->label('Kto'),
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
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('delivery_fee_grosze')->label('Opłata za dowóz')
                                ->formatStateUsing(fn (int $state): string => $state > 0 ? Support::money($state) : 'Darmowy dowóz')
                                ->visible(fn (Order $r): bool => $r->isDelivery()),
                            TextEntry::make('shipping_fee_grosze')->label('Koszt wysyłki')
                                ->formatStateUsing(fn (int $state): string => $state > 0 ? Support::money($state) : 'Darmowa wysyłka')
                                ->visible(fn (Order $r): bool => $r->isShipping()),
                            TextEntry::make('paid_grosze')->label('Wpłacono online')
                                ->formatStateUsing(fn (int $state): string => Support::money($state))
                                ->visible(fn (Order $r): bool => $r->paid_grosze > 0),
                            TextEntry::make('refunded_grosze')->label('Zwrócono')
                                ->formatStateUsing(fn (int $state): string => Support::money($state))
                                ->visible(fn (Order $r): bool => $r->refunded_grosze > 0),
                            TextEntry::make('created_at')->label('Złożone')
                                ->dateTime()
                                ->timezone($tz),
                            TextEntry::make('paid_at')->label('Opłacone online')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->paid_at !== null),
                            TextEntry::make('decision_due_at')->label('Termin decyzji sklepu')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->decision_due_at !== null),
                            TextEntry::make('customer_due_at')->label('Termin akceptacji korekty')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->customer_due_at !== null),
                            TextEntry::make('payment_due_at')->label('Termin płatności online')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->payment_due_at !== null),
                            TextEntry::make('pickup_due_at')->label('Termin odbioru')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->pickup_due_at !== null),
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

    /**
     * Czynności zależne od stanu (lista i szczegóły); każda woła operację domenową, która sprawdza członkostwo.
     *
     * @return list<Action>
     */
    public static function actions(): array
    {
        $step = fn (string $name, string|Closure $label, Closure $visible, OrderState $to, string $done, Heroicon $icon, string $color) => Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible($visible)
            ->requiresConfirmation()
            ->extraAttributes(['style' => 'min-height: 44px'])
            ->action(fn (Order $record, Action $action) => Support::run($action, fn () => app(AdvanceOrder::class)->handle(Support::user(), $record, $to)))
            ->successNotificationTitle($done);

        return [
            Action::make('approve')
                ->label('Potwierdź zamówienie')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (Order $r): bool => $r->state === OrderState::New)
                ->requiresConfirmation()
                ->modalDescription('Zarezerwuje dostępną ilość wszystkich pozycji i nada numer zamówienia.')
                ->action(fn (Order $record, Action $action) => Support::run($action, fn () => app(ApproveOrder::class)->handle(Support::user(), $record)))
                ->successNotificationTitle('Zamówienie potwierdzone'),
            Action::make('proposeAdjustment')
                ->label('Zaproponuj częściową ilość')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('warning')
                ->visible(fn (Order $r): bool => $r->state === OrderState::New)
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema(fn (Order $record) => [
                    ...$record->items->map(fn (OrderItem $item) => TextInput::make("qty_{$item->id}")
                        ->label($item->name.($item->variant !== '' ? " ({$item->variant})" : ''))
                        ->helperText("Zamówiono: {$item->qty} szt.")
                        ->integer()->minValue(0)->maxValue($item->qty)->default($item->qty)->required()
                        ->extraInputAttributes(['style' => 'min-height: 44px']))->all(),
                    Textarea::make('reason')->label('Powód korekty')->required()->maxLength(255),
                ])
                ->action(function (Order $record, array $data, Action $action): void {
                    $quantities = $record->items->mapWithKeys(fn (OrderItem $item) => [$item->id => (int) $data["qty_{$item->id}"]])->all();
                    Support::run($action, fn () => app(ProposeOrderAdjustment::class)->handle(Support::user(), $record, $quantities, $data['reason']));
                })
                ->successNotificationTitle('Wysłano propozycję zmiany ilości'),
            Action::make('reject')
                ->label('Odrzuć zamówienie')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Order $r): bool => $r->state === OrderState::New)
                ->schema([
                    Select::make('code')->label('Powód')->options(Order::REJECTION_CODES)->required(),
                    Textarea::make('note')->label('Opis (obowiązkowy dla powodu „Inne”)')->maxLength(255),
                ])
                ->action(fn (Order $record, array $data, Action $action) => Support::run($action, fn () => app(RejectOrder::class)->handle(Support::user(), $record, $data['code'], $data['note'] ?? null)))
                ->successNotificationTitle('Zamówienie odrzucone'),
            $step(
                'confirmPayment',
                'Potwierdź wpływ',
                fn (Order $r): bool => ! $r->isInStock() && $r->payment_mode === PaymentMode::Online && $r->state === OrderState::Confirmed,
                OrderState::Paid,
                'Potwierdzono wpływ',
                Heroicon::OutlinedBanknotes,
                'primary',
            ),
            $step(
                'startPreparation',
                'Rozpocznij przygotowanie',
                fn (Order $r): bool => $r->state === ($r->payment_mode === PaymentMode::AtPickup ? OrderState::Confirmed : OrderState::Paid),
                OrderState::Preparing,
                'Zamówienie w przygotowaniu',
                Heroicon::OutlinedCube,
                'info',
            ),
            $step(
                'markReady',
                fn (Order $r): string => $r->isDelivery() ? 'Gotowe do dowozu' : 'Gotowe do odbioru',
                fn (Order $r): bool => ! $r->isShipping() && (
                    $r->state === OrderState::Preparing
                    || ($r->payment_mode === PaymentMode::AtPickup && $r->state === OrderState::Confirmed)
                    || ($r->isInStock() && $r->state === OrderState::Paid)
                ),
                OrderState::Ready,
                'Zamówienie gotowe',
                Heroicon::OutlinedShoppingBag,
                'success',
            ),
            Action::make('markShipped')
                ->label('Oznacz jako wysłane')
                ->icon(Heroicon::OutlinedTruck)
                ->color('primary')
                ->visible(fn (Order $r): bool => $r->isShipping() && in_array($r->state, [OrderState::Paid, OrderState::Preparing], true))
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema([
                    TextInput::make('shipping_carrier')
                        ->label('Przewoźnik')
                        ->placeholder('np. InPost, DPD, DHL')
                        ->required()
                        ->maxLength(120)
                        ->extraInputAttributes(['style' => 'min-height: 44px']),
                    TextInput::make('tracking_number')
                        ->label('Numer przesyłki')
                        ->required()
                        ->maxLength(120)
                        ->extraInputAttributes(['style' => 'min-height: 44px']),
                ])
                ->action(fn (Order $record, array $data, Action $action) => Support::run($action, fn () => app(ShipOrder::class)->handle(
                    Support::user(),
                    $record,
                    new ShipOrderData(
                        carrier: (string) ($data['shipping_carrier'] ?? ''),
                        trackingNumber: (string) ($data['tracking_number'] ?? ''),
                    ),
                )))
                ->successNotificationTitle('Oznaczono zamówienie jako wysłane'),
            Action::make('markPickedUp')
                ->label(fn (Order $r): string => match (true) {
                    $r->isShipping() => 'Doręczono przesyłkę',
                    $r->isDelivery() => 'Dostarczono zamówienie',
                    $r->payment_mode === PaymentMode::AtPickup => 'Wydano i opłacono w sklepie',
                    default => 'Wydano towar',
                })
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (Order $r): bool => ($r->state === OrderState::Ready && ! $r->isShipping()) || ($r->state === OrderState::Shipped && $r->isShipping()))
                ->requiresConfirmation()
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema(fn (Order $record): array => ! $record->isShipping() && $record->isInStock() && $record->pickup_code_encrypted !== null ? [
                    TextInput::make('pickup_code')
                        ->label('6-cyfrowy kod odbioru od klienta')
                        ->required()
                        ->length(6)
                        ->extraInputAttributes(['inputmode' => 'numeric', 'style' => 'min-height: 44px']),
                ] : [])
                ->action(fn (Order $record, array $data, Action $action) => Support::run($action, fn () => app(AdvanceOrder::class)->handle(
                    Support::user(),
                    $record,
                    OrderState::PickedUp,
                    isset($data['pickup_code']) ? (string) $data['pickup_code'] : null,
                )))
                ->successNotificationTitle('Zapisano wydanie'),
            Action::make('cancelInStock')
                ->label('Anuluj zamówienie „Na stanie”')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('danger')
                ->visible(fn (Order $r): bool => $r->isInStock() && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true))
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->modalDescription('Anulowanie opłaconego zamówienia „Na stanie” zleca automatyczny zwrot 100% klientowi i wlicza się do wskaźnika anulowań sklepu. Dla strat z magazynu utracone sztuki trafiają do protokołu strat RW i nie wracają do sprzedaży.')
                ->schema(function (Order $record): array {
                    $record->loadMissing('items');
                    $backofficeOfferIds = Offer::whereIn('id', $record->items->pluck('offer_id')->all())
                        ->whereNotNull('stock_item_id')
                        ->where('stock_source', StockSource::Backoffice->value)
                        ->pluck('id')
                        ->all();

                    $lossInputs = [];
                    foreach ($record->items as $item) {
                        if (! in_array($item->offer_id, $backofficeOfferIds, true)) {
                            continue;
                        }
                        $confirmed = (int) ($item->qty_confirmed ?? $item->qty);
                        $lossInputs[] = TextInput::make("loss_qty_{$item->id}")
                            ->label('Utracone sztuki (protokół strat RW): '.$item->name.($item->variant !== '' ? " ({$item->variant})" : ''))
                            ->helperText("W zamówieniu: {$confirmed} szt. Używane przy śnięciu/chorobie lub uszkodzeniu/przeterminowaniu; pozostałe sztuki wrócą na salę sprzedaży.")
                            ->integer()
                            ->minValue(0)
                            ->maxValue($confirmed)
                            ->default($confirmed)
                            ->extraInputAttributes(['style' => 'min-height: 44px']);
                    }

                    return [
                        Select::make('reason')
                            ->label('Powód anulowania')
                            ->options(InStockCancelReason::options())
                            ->required(),
                        ...$lossInputs,
                        Textarea::make('note')
                            ->label('Opis powodu (obowiązkowy dla „Inna przyczyna”)')
                            ->maxLength(255),
                        Textarea::make('disposal_note')
                            ->label('Notatka do protokołu strat RW (opcjonalnie)')
                            ->maxLength(255),
                    ];
                })
                ->action(function (Order $record, array $data, Action $action): void {
                    $record->loadMissing('items');
                    /** @var array<int, int> $lossQuantities */
                    $lossQuantities = [];
                    foreach ($record->items as $item) {
                        $field = "loss_qty_{$item->id}";
                        if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                            $lossQuantities[$item->id] = (int) $data[$field];
                        }
                    }

                    $reason = InStockCancelReason::from((string) $data['reason']);
                    $cancelData = new CancelInStockOrderData(
                        reason: $reason,
                        note: isset($data['note']) ? (string) $data['note'] : null,
                        disposalNote: isset($data['disposal_note']) ? (string) $data['disposal_note'] : null,
                        lossQuantities: $reason->recordsStockLoss() ? $lossQuantities : [],
                    );

                    Support::run($action, fn () => app(CancelInStockOrder::class)->handle(Support::user(), $record, $cancelData));
                })
                ->successNotificationTitle('Anulowano zamówienie „Na stanie” i zlecono zwrot'),
            Action::make('close')
                ->label('Zamknij bez realizacji')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (Order $r): bool => ! $r->state->isFinal() && ! ($r->isInStock() && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)))
                ->modalDescription(fn (Order $r): ?string => $r->state->holdsReservation() ? 'Zarezerwowane ilości wrócą do dostępnych.' : null)
                ->schema([
                    Textarea::make('reason')->label('Powód')->required()->maxLength(200),
                    Textarea::make('settlement')->label('Rozliczenie poza platformą')->required()->maxLength(200)
                        ->visible(fn (Order $r): bool => ! $r->isInStock() && $r->payment_mode === PaymentMode::Online && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready, OrderState::Shipped], true)),
                ])
                ->action(fn (Order $record, array $data, Action $action) => Support::run($action, fn () => app(CloseOrder::class)->handle(Support::user(), $record, $data['reason'], $data['settlement'] ?? null)))
                ->successNotificationTitle('Zamówienie zamknięte'),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListOrders::route('/'), 'view' => ViewOrder::route('/{record}')];
    }
}
