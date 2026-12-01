<?php

namespace App\Filament\Shop\Resources\Orders;

use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\ProposeOrderAdjustment;
use App\Domain\Shops\Actions\RejectOrder;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Orders\Pages\ListOrders;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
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
use UnitEnum;

/** Zamówienia sklepu: lista z zakładkami, grupowaniem, podsumowaniem, szczegółami 2/3 + 1/3 i czynnościami zależnymi od stanu. */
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

    public static function canView(Model $record): bool
    {
        return $record instanceof Order && $record->shop_id === Filament::getTenant()?->getKey();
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
        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return null;
        }

        $count = Order::query()
            ->where('shop_id', $shop->id)
            ->where('state', OrderState::New->value)
            ->count();

        return $count > 0 ? (string) $count : null;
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
        return parent::getGlobalSearchEloquentQuery()->with(['location', 'contact']);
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
            'Placówka' => $record->location->name ?? '—',
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['contact', 'location']))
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
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderState $state): string => $state->label())
                    ->color(fn (OrderState $state): string => StatusBadges::color($state))
                    ->icon(fn (OrderState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('customer')
                    ->label('Klient')
                    ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->nick : null)
                    ->placeholder('—'),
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
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->placeholder('—')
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
                SelectFilter::make('payment_mode')
                    ->label('Płatność')
                    ->options(collect(PaymentMode::cases())->mapWithKeys(fn (PaymentMode $p): array => [$p->value => $p->label()])->all()),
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
                                    TextEntry::make('ean13')->label('Numer EAN')->placeholder('—'),
                                    TextEntry::make('payment_mode')->label('Płatność')
                                        ->formatStateUsing(fn (PaymentMode $state): string => $state->label()),
                                    TextEntry::make('location.name')->label('Placówka odbioru')->placeholder('—')
                                        ->columnSpan(['default' => 1, 'sm' => 2]),
                                    TextEntry::make('rejection_code')->label('Powód odrzucenia')->placeholder('—')
                                        ->formatStateUsing(fn (Order $r): string => match (true) {
                                            $r->rejection_code === null => '—',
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
                                        ->placeholder('—'),
                                    TextEntry::make('phone')->label('Telefon')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->contact?->phone : null)
                                        ->placeholder('—'),
                                ]),
                            Section::make('Faktura na firmę (nabij NIP na paragonie)')
                                ->columns(['default' => 1, 'sm' => 3])
                                ->visible(fn (Order $r): bool => $r->contactVisible() && $r->invoice !== null)
                                ->schema([
                                    TextEntry::make('invoice_nip')->label('NIP nabywcy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->invoice?->buyer_nip : null)
                                        ->placeholder('—'),
                                    TextEntry::make('invoice_company')->label('Nazwa firmy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->invoice?->company_name : null)
                                        ->placeholder('—'),
                                    TextEntry::make('invoice_address')->label('Adres firmy')
                                        ->getStateUsing(fn (Order $r): ?string => $r->contactVisible() ? $r->invoice?->address : null)
                                        ->placeholder('—'),
                                ]),
                            Section::make('Pozycje')
                                ->schema([
                                    RepeatableEntry::make('items')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Order $r): array => $r->items->map(fn (OrderItem $i): array => [
                                            'name' => $i->name.($i->variant !== '' ? " ({$i->variant})" : ''),
                                            'price' => Support::money($i->price_grosze),
                                            'qty' => $i->qty,
                                            'qty_confirmed' => $i->qty_confirmed ?? '—',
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
                            Section::make('Historia zdarzeń')
                                ->schema([
                                    RepeatableEntry::make('history')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Order $r): array => $r->events()->with('actor')->get()->map(fn (OrderEvent $e): array => [
                                            'at' => $e->occurred_at->timezone($tz)->format('d.m.Y H:i'),
                                            'state' => $e->to_state->label(),
                                            'actor' => $e->actor->name ?? 'system',
                                            'reason' => $e->reason ?? '—',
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
                            TextEntry::make('created_at')->label('Złożone')
                                ->dateTime()
                                ->timezone($tz),
                            TextEntry::make('decision_due_at')->label('Termin decyzji sklepu')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->decision_due_at !== null),
                            TextEntry::make('customer_due_at')->label('Termin akceptacji korekty')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->customer_due_at !== null),
                            TextEntry::make('pickup_due_at')->label('Termin odbioru')
                                ->dateTime()
                                ->timezone($tz)
                                ->visible(fn (Order $r): bool => $r->pickup_due_at !== null),
                            TextEntry::make('decided_at')->label('Decyzja sklepu')
                                ->dateTime()
                                ->timezone($tz)
                                ->placeholder('—'),
                            TextEntry::make('finished_at')->label('Zakończone')
                                ->dateTime()
                                ->timezone($tz)
                                ->placeholder('—'),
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
                fn (Order $r): bool => $r->payment_mode === PaymentMode::Online && $r->state === OrderState::Confirmed,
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
                'Gotowe do odbioru',
                fn (Order $r): bool => $r->state === OrderState::Preparing || ($r->payment_mode === PaymentMode::AtPickup && $r->state === OrderState::Confirmed),
                OrderState::Ready,
                'Zamówienie gotowe do odbioru',
                Heroicon::OutlinedShoppingBag,
                'success',
            ),
            $step(
                'markPickedUp',
                fn (Order $r): string => $r->payment_mode === PaymentMode::AtPickup ? 'Wydano i opłacono w sklepie' : 'Wydano towar',
                fn (Order $r): bool => $r->state === OrderState::Ready,
                OrderState::PickedUp,
                'Zapisano wydanie',
                Heroicon::OutlinedCheckBadge,
                'success',
            ),
            Action::make('close')
                ->label('Zamknij bez realizacji')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (Order $r): bool => ! $r->state->isFinal())
                ->modalDescription(fn (Order $r): ?string => $r->state->holdsReservation() ? 'Zarezerwowane ilości wrócą do dostępnych.' : null)
                ->schema([
                    Textarea::make('reason')->label('Powód')->required()->maxLength(200),
                    Textarea::make('settlement')->label('Rozliczenie poza platformą')->required()->maxLength(200)
                        ->visible(fn (Order $r): bool => $r->payment_mode === PaymentMode::Online && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)),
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
