<?php

namespace App\Filament\Shop\Resources\Orders;

use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\CancelInStockOrder;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\ProposeOrderAdjustment;
use App\Domain\Shops\Actions\RejectOrder;
use App\Domain\Shops\Data\CancelInStockOrderData;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\InStockCancelReason;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\StockSource;
use App\Filament\Shop\Resources\Orders\Pages\ListOrders;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Filament\Shop\Support;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Zamówienia sklepu: lista z filtrem stanu i trybu, szczegóły z kontaktem klienta oraz czynności zależne od stanu. */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $slug = 'zamowienia';

    protected static ?string $modelLabel = 'zamówienie';

    protected static ?string $pluralModelLabel = 'Zamówienia';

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

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('contact'))
            ->columns([
                TextColumn::make('id')->label('Nr')->sortable(),
                TextColumn::make('ean13')->label('Numer EAN')->placeholder('—')->searchable(),
                TextColumn::make('fulfilment_mode')->label('Tryb')->badge()
                    ->formatStateUsing(fn (FulfilmentMode $state): string => $state->label())
                    ->color(fn (FulfilmentMode $state): string => $state === FulfilmentMode::InStock ? 'success' : 'gray'),
                TextColumn::make('state')->label('Status')->badge()->formatStateUsing(fn (OrderState $state) => $state->label()),
                TextColumn::make('customer')->label('Klient')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->contact?->nick : null)->placeholder('—'),
                TextColumn::make('total_grosze')->label('Suma')->formatStateUsing(fn (int $state) => Support::money($state)),
                TextColumn::make('created_at')->label('Złożone')->dateTime()->timezone(config('app.display_timezone'))->sortable(),
            ])
            ->filters([
                SelectFilter::make('state')->label('Status')->options(collect(OrderState::cases())->mapWithKeys(fn (OrderState $s) => [$s->value => $s->label()])),
                SelectFilter::make('fulfilment_mode')->label('Tryb realizacji')->options(collect(FulfilmentMode::cases())->mapWithKeys(fn (FulfilmentMode $m) => [$m->value => $m->label()])),
            ])
            ->recordActions([Action::make('view')->label('Szczegóły')->url(fn (Order $r) => self::getUrl('view', ['record' => $r])), ...self::actions()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Zamówienie')->columns(3)->schema([
                TextEntry::make('ean13')->label('Numer EAN')->placeholder('—'),
                TextEntry::make('fulfilment_mode')->label('Tryb oferty')->badge()
                    ->formatStateUsing(fn (FulfilmentMode $state): string => $state->label())
                    ->color(fn (FulfilmentMode $state): string => $state === FulfilmentMode::InStock ? 'success' : 'gray'),
                TextEntry::make('state')->label('Status')->badge()->formatStateUsing(fn (OrderState $state) => $state->label()),
                TextEntry::make('total_grosze')->label('Suma')->formatStateUsing(fn (int $state) => Support::money($state)),
                TextEntry::make('payment_mode')->label('Płatność')->formatStateUsing(fn (PaymentMode $state) => $state->label()),
                TextEntry::make('location.name')->label('Placówka odbioru'),
                TextEntry::make('created_at')->label('Złożone')->dateTime()->timezone(config('app.display_timezone')),
                TextEntry::make('paid_at')->label('Opłacone online')->dateTime()->timezone(config('app.display_timezone'))
                    ->visible(fn (Order $r) => $r->paid_at !== null),
                TextEntry::make('paid_grosze')->label('Wpłacono online')->formatStateUsing(fn (int $state) => Support::money($state))
                    ->visible(fn (Order $r) => $r->paid_grosze > 0),
                TextEntry::make('refunded_grosze')->label('Zwrócono')->formatStateUsing(fn (int $state) => Support::money($state))
                    ->visible(fn (Order $r) => $r->refunded_grosze > 0),
                TextEntry::make('decision_due_at')->label('Termin decyzji sklepu')->dateTime()->timezone(config('app.display_timezone'))
                    ->visible(fn (Order $r) => $r->decision_due_at !== null),
                TextEntry::make('customer_due_at')->label('Termin akceptacji korekty')->dateTime()->timezone(config('app.display_timezone'))
                    ->visible(fn (Order $r) => $r->customer_due_at !== null),
                TextEntry::make('payment_due_at')->label('Termin płatności online')->dateTime()->timezone(config('app.display_timezone'))
                    ->visible(fn (Order $r) => $r->payment_due_at !== null),
                TextEntry::make('pickup_due_at')->label('Termin odbioru')->dateTime()->timezone(config('app.display_timezone'))
                    ->visible(fn (Order $r) => $r->pickup_due_at !== null),
                TextEntry::make('adjustment_reason')->label('Powód korekty')->columnSpanFull()->visible(fn (Order $r) => $r->adjustment_reason !== null),
                TextEntry::make('cancel_reason_code')->label('Powód anulowania „Na stanie”')->columnSpanFull()
                    ->formatStateUsing(fn (Order $r): string => ($r->cancel_reason_code?->label() ?? '—').($r->note !== null ? " ({$r->note})" : ''))
                    ->visible(fn (Order $r) => $r->cancel_reason_code !== null),
                TextEntry::make('rejection_code')->label('Powód odrzucenia')->placeholder('—')
                    ->formatStateUsing(fn (Order $r) => $r->rejection_code === 'inne' ? $r->note : (Order::REJECTION_CODES[$r->rejection_code] ?? '—')),
            ]),
            Section::make('Klient')->columns(3)->schema([
                TextEntry::make('nick')->label('Nick')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->contact?->nick : null)->placeholder('Dane usunięte po okresie przechowywania'),
                TextEntry::make('email')->label('E-mail')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->contact?->email : null)->placeholder('—'),
                TextEntry::make('phone')->label('Telefon')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->contact?->phone : null)->placeholder('—'),
            ]),
            Section::make('Faktura na firmę (nabij NIP na paragonie)')->columns(3)
                ->visible(fn (Order $r) => $r->contactVisible() && $r->invoice !== null)
                ->schema([
                    TextEntry::make('invoice_nip')->label('NIP nabywcy')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->invoice?->buyer_nip : null)->placeholder('—'),
                    TextEntry::make('invoice_company')->label('Nazwa firmy')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->invoice?->company_name : null)->placeholder('—'),
                    TextEntry::make('invoice_address')->label('Adres firmy')->getStateUsing(fn (Order $r) => $r->contactVisible() ? $r->invoice?->address : null)->placeholder('—'),
                ]),
            RepeatableEntry::make('items')->label('Pozycje')
                ->table([
                    TableColumn::make('Pozycja'),
                    TableColumn::make('Cena jednostkowa')->wrapHeader(),
                    TableColumn::make('Zamówiono'),
                    TableColumn::make('Potwierdzono'),
                    TableColumn::make('Wartość zamówiona')->wrapHeader(),
                ])
                ->getStateUsing(fn (Order $r) => $r->items->map(fn ($i) => [
                    'name' => $i->name.($i->variant !== '' ? " ({$i->variant})" : ''),
                    'price' => Support::money($i->price_grosze), 'qty' => $i->qty, 'sum' => Support::money($i->price_grosze * $i->qty),
                    'qty_confirmed' => $i->qty_confirmed ?? '—',
                ])->all())
                ->schema([
                    TextEntry::make('name')->label('Pozycja')->wrap(),
                    TextEntry::make('price')->label('Cena jednostkowa'),
                    TextEntry::make('qty')->label('Zamówiono'),
                    TextEntry::make('qty_confirmed')->label('Potwierdzono'),
                    TextEntry::make('sum')->label('Wartość zamówiona'),
                ]),
            RepeatableEntry::make('history')->label('Historia')->columns(3)
                ->getStateUsing(fn (Order $r) => $r->events()->with('actor')->get()->map(fn ($e) => [
                    'at' => $e->occurred_at->timezone(config('app.display_timezone'))->format('d.m.Y H:i'),
                    'state' => $e->to_state->label(), 'actor' => $e->actor->name ?? 'system',
                ])->all())
                ->schema([
                    TextEntry::make('at')->label('Kiedy'),
                    TextEntry::make('state')->label('Stan'),
                    TextEntry::make('actor')->label('Kto'),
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
        $step = fn (string $name, string|Closure $label, Closure $visible, OrderState $to, string $done) => Action::make($name)->label($label)
            ->visible($visible)->requiresConfirmation()->extraAttributes(['style' => 'min-height: 44px'])
            ->action(fn (Order $record, Action $action) => Support::run($action, fn () => app(AdvanceOrder::class)->handle(Support::user(), $record, $to)))
            ->successNotificationTitle($done);

        return [
            Action::make('approve')->label('Potwierdź zamówienie')->visible(fn (Order $r) => $r->state === OrderState::New)
                ->requiresConfirmation()->modalDescription('Zarezerwuje dostępną ilość wszystkich pozycji i nada numer zamówienia.')
                ->action(fn (Order $record, Action $action) => Support::run($action, fn () => app(ApproveOrder::class)->handle(Support::user(), $record)))
                ->successNotificationTitle('Zamówienie potwierdzone'),
            Action::make('proposeAdjustment')->label('Zaproponuj częściową ilość')->visible(fn (Order $r) => $r->state === OrderState::New)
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
            Action::make('reject')->label('Odrzuć zamówienie')->color('danger')->visible(fn (Order $r) => $r->state === OrderState::New)
                ->schema([
                    Select::make('code')->label('Powód')->options(Order::REJECTION_CODES)->required(),
                    Textarea::make('note')->label('Opis (obowiązkowy dla powodu „Inne”)')->maxLength(255),
                ])
                ->action(fn (Order $record, array $data, Action $action) => Support::run($action, fn () => app(RejectOrder::class)->handle(Support::user(), $record, $data['code'], $data['note'] ?? null)))
                ->successNotificationTitle('Zamówienie odrzucone'),
            $step('confirmPayment', 'Potwierdź wpływ',
                fn (Order $r) => ! $r->isInStock() && $r->payment_mode === PaymentMode::Online && $r->state === OrderState::Confirmed,
                OrderState::Paid, 'Potwierdzono wpływ'),
            $step('startPreparation', 'Rozpocznij przygotowanie',
                fn (Order $r) => $r->state === ($r->payment_mode === PaymentMode::AtPickup ? OrderState::Confirmed : OrderState::Paid),
                OrderState::Preparing, 'Zamówienie w przygotowaniu'),
            $step('markReady', 'Gotowe do odbioru',
                fn (Order $r) => $r->state === OrderState::Preparing
                    || ($r->payment_mode === PaymentMode::AtPickup && $r->state === OrderState::Confirmed)
                    || ($r->isInStock() && $r->state === OrderState::Paid),
                OrderState::Ready, 'Zamówienie gotowe do odbioru'),
            Action::make('markPickedUp')
                ->label(fn (Order $r): string => $r->payment_mode === PaymentMode::AtPickup ? 'Wydano i opłacono w sklepie' : 'Wydano towar')
                ->visible(fn (Order $r): bool => $r->state === OrderState::Ready)
                ->requiresConfirmation()
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema(fn (Order $record) => $record->isInStock() && $record->pickup_code_encrypted !== null ? [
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
                ->color('danger')
                ->visible(fn (Order $r): bool => $r->isInStock() && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true))
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->modalDescription('Anulowanie opłaconego zamówienia „Na stanie” zleca automatyczny zwrot 100% klientowi i wlicza się do wskaźnika anulowań sklepu. Dla strat z magazynu utracone sztuki trafiają do protokołu strat RW i nie wracają do sprzedaży.')
                ->schema(function (Order $record) {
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
            Action::make('close')->label('Zamknij bez realizacji')->color('danger')
                ->visible(fn (Order $r) => ! $r->state->isFinal() && ! ($r->isInStock() && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)))
                ->modalDescription(fn (Order $r) => $r->state->holdsReservation() ? 'Zarezerwowane ilości wrócą do dostępnych.' : null)
                ->schema([
                    Textarea::make('reason')->label('Powód')->required()->maxLength(200),
                    Textarea::make('settlement')->label('Rozliczenie poza platformą')->required()->maxLength(200)
                        ->visible(fn (Order $r) => ! $r->isInStock() && $r->payment_mode === PaymentMode::Online && in_array($r->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)),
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
