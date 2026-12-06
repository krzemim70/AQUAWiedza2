<?php

namespace App\Filament\Resources\Shops;

use App\Domain\Shops\Actions\EvaluateShopInStockStanding;
use App\Domain\Shops\Actions\GrantActivationException;
use App\Domain\Shops\Actions\RestoreShopInStockStanding;
use App\Domain\Shops\Actions\ResumeShop;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\StockLoss;
use App\Filament\Resources\Shops\Pages\ListShops;
use App\Filament\Resources\Shops\Pages\ViewShop;
use App\Filament\Resources\Shops\RelationManagers\ActivationExceptionsRelationManager;
use App\Filament\Resources\Shops\RelationManagers\LocationsRelationManager;
use App\Filament\StatusBadges;
use App\Filament\Support;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Sklepy w pilocie: stan, odstępstwo od progu aktywacji, wstrzymanie i wznowienie. Weryfikacja firmy to „Zgłoszenia sklepów”. */
class ShopResource extends Resource
{
    protected static ?string $model = Shop::class;

    protected static ?string $slug = 'sklepy';

    protected static ?string $modelLabel = 'sklep';

    protected static ?string $pluralModelLabel = 'Sklepy';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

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

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'nip'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Shop) {
            return [];
        }

        return [
            'NIP' => $record->nip,
            'Status' => $record->state->label(),
        ];
    }

    /** @return Builder<Shop> */
    public static function getEloquentQuery(): Builder
    {
        return Shop::query()
            ->with(['members' => fn ($q) => $q->where('role', MemberRole::Owner->value)->with('user')])
            ->withCount(['offers as live_offers_count' => fn ($q) => $q->live()]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label('Firma')->searchable()->sortable(),
                TextColumn::make('nip')->label('NIP')->searchable(),
                TextColumn::make('profile_type')->label('Profil')->badge()
                    ->formatStateUsing(fn (ShopProfile $state): string => $state->label())
                    ->color(fn (ShopProfile $state): string => StatusBadges::color($state))
                    ->icon(fn (ShopProfile $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('owner')->label('Właściciel')
                    ->getStateUsing(fn (Shop $r) => $r->members->first()?->user->email)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('state')->label('Status')->badge()
                    ->formatStateUsing(fn (ShopState $state): string => $state->label())
                    ->color(fn (ShopState $state): string => StatusBadges::color($state))
                    ->icon(fn (ShopState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('in_stock_standing')->label('Oferty „Na stanie”')->badge()
                    ->getStateUsing(fn (Shop $r): string => $r->in_stock_suspended_at !== null ? 'Zawieszone' : 'Aktywne')
                    ->color(fn (Shop $r): string => $r->in_stock_suspended_at !== null ? 'danger' : 'success')
                    ->description(function (Shop $r): ?string {
                        if ($r->in_stock_suspended_at === null) {
                            return null;
                        }

                        return $r->in_stock_suspension_reason;
                    })
                    ->wrap(),
                TextColumn::make('live_offers_count')->label('Opublikowane oferty'),
                TextColumn::make('activated_at')->label('Aktywowano')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')->label('Status')->options(collect(ShopState::cases())->mapWithKeys(fn (ShopState $s) => [$s->value => $s->label()])),
                SelectFilter::make('profile_type')->label('Profil')->options(ShopProfile::options()),
                TernaryFilter::make('in_stock_suspended')
                    ->label('Zawieszenie „Na stanie”')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('in_stock_suspended_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('in_stock_suspended_at'),
                    ),
                TernaryFilter::make('webhook_disabled')
                    ->label('Wyłącznik awaryjny webhooka')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('webhookEndpoint', fn (Builder $q): Builder => $q->where('active', false)->whereNotNull('disabled_at')),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('webhookEndpoint', fn (Builder $q): Builder => $q->where('active', false)->whereNotNull('disabled_at')),
                    ),
            ])
            ->recordActions([
                ViewAction::make()->label('Szczegóły')->authorize('manage-users'),
                ActionGroup::make(self::shopActions())->label('Akcje'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Section::make('Dane sklepu')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextEntry::make('name')->label('Firma'),
                            TextEntry::make('nip')->label('NIP'),
                            TextEntry::make('profile_type')->label('Profil')->badge()
                                ->formatStateUsing(fn (ShopProfile $state): string => $state->label())
                                ->color(fn (ShopProfile $state): string => StatusBadges::color($state))
                                ->icon(fn (ShopProfile $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('slug')->label('Slug'),
                            TextEntry::make('owner')->label('Właściciel')
                                ->state(fn (Shop $r): string => $r->members->first()?->user->email ?? 'brak danych'),
                            TextEntry::make('address')->label('Adres')->placeholder('brak danych'),
                            TextEntry::make('contact_email')->label('E-mail kontaktowy')->placeholder('brak danych'),
                            TextEntry::make('contact_phone')->label('Telefon kontaktowy')->placeholder('brak danych'),
                            TextEntry::make('live_offers_count')->label('Opublikowane oferty')
                                ->state(fn (Shop $r): int => (int) ($r->getAttribute('live_offers_count') ?? $r->offers()->live()->count())),
                        ]),
                    Section::make('Status i zgodność')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('state')->label('Status')->badge()
                                ->formatStateUsing(fn (ShopState $state): string => $state->label())
                                ->color(fn (ShopState $state): string => StatusBadges::color($state))
                                ->icon(fn (ShopState $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('activated_at')->label('Aktywowano')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone'))
                                ->placeholder('brak danych'),
                            TextEntry::make('shop_terms_version')->label('Wersja regulaminu')->placeholder('brak danych'),
                            TextEntry::make('shop_terms_accepted_at')->label('Akceptacja regulaminu')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone'))
                                ->placeholder('brak danych'),
                            TextEntry::make('prohibited_species_declared_at')->label('Oświadczenie NIP/IGO')
                                ->dateTime('d.m.Y H:i')
                                ->timezone((string) config('app.display_timezone'))
                                ->placeholder('Brak'),
                            TextEntry::make('created_at')->label('Utworzono')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone')),
                        ]),
                ]),
            Section::make('Oferty „Na stanie” i wskaźnik anulowań')
                ->columnSpanFull()
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('in_stock_status')->label('Status „Na stanie”')->badge()
                        ->state(fn (Shop $r): string => $r->in_stock_suspended_at !== null ? 'Zawieszone' : 'Aktywne')
                        ->color(fn (Shop $r): string => $r->in_stock_suspended_at !== null ? 'danger' : 'success'),
                    TextEntry::make('in_stock_rate')->label('Wskaźnik anulowań')
                        ->state(function (Shop $r): string {
                            $s = app(EvaluateShopInStockStanding::class)->inspect($r);
                            $pct = number_format($s->ratePercent, 1, ',', ' ');
                            $maxPct = number_format($s->maxBps / 100, 1, ',', ' ');

                            return "{$s->cancelledInStockCount} / {$s->paidInStockCount} ({$pct}%) w {$s->windowDays} dni · próg {$maxPct}% (min. {$s->minOrders})";
                        }),
                    TextEntry::make('in_stock_suspended_at')->label('Zawieszono')
                        ->dateTime()
                        ->timezone((string) config('app.display_timezone'))
                        ->placeholder('brak danych'),
                    TextEntry::make('in_stock_restored_at')->label('Ostatnie przywrócenie')
                        ->dateTime()
                        ->timezone((string) config('app.display_timezone'))
                        ->placeholder('brak danych'),
                    TextEntry::make('in_stock_suspension_reason')->label('Powód zawieszenia')
                        ->columnSpanFull()
                        ->placeholder('brak danych'),
                    RepeatableEntry::make('recent_in_stock_cancellations')
                        ->label('Ostatnie anulowania zamówień „Na stanie”')
                        ->columnSpanFull()
                        ->getStateUsing(fn (Shop $r) => Order::query()
                            ->where('shop_id', $r->id)
                            ->where('fulfilment_mode', FulfilmentMode::InStock->value)
                            ->where('cancelled_by_shop', true)
                            ->latest('cancelled_at')
                            ->limit(10)
                            ->get()
                            ->map(fn (Order $o): array => [
                                'order' => $o->ean13 ?? "#{$o->id}",
                                'cancelled_at' => $o->cancelled_at?->copy()->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i') ?? 'brak danych',
                                'reason' => $o->cancel_reason_code?->label() ?? 'brak danych',
                                'note' => $o->note ?? 'brak danych',
                            ])
                            ->all())
                        ->schema([
                            TextEntry::make('order')->label('Zamówienie'),
                            TextEntry::make('cancelled_at')->label('Data anulowania'),
                            TextEntry::make('reason')->label('Powód'),
                            TextEntry::make('note')->label('Szczegóły'),
                        ])
                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 4]),
                    RepeatableEntry::make('recent_order_losses')
                        ->label('Powiązane straty magazynowe (RW)')
                        ->columnSpanFull()
                        ->getStateUsing(fn (Shop $r) => StockLoss::query()
                            ->with('stockItem:id,name')
                            ->where('shop_id', $r->id)
                            ->whereNotNull('order_id')
                            ->latest('occurred_at')
                            ->limit(10)
                            ->get()
                            ->map(fn (StockLoss $loss): array => [
                                'order' => "#{$loss->order_id}",
                                'item' => $loss->stockItem->name,
                                'qty' => "{$loss->qty} szt.",
                                'reason' => $loss->reason_code->label(),
                                'cost' => number_format($loss->total_cost_net_grosze / 100, 2, ',', ' ').' zł netto',
                            ])
                            ->all())
                        ->schema([
                            TextEntry::make('order')->label('Zamówienie'),
                            TextEntry::make('item')->label('Pozycja'),
                            TextEntry::make('qty')->label('Ilość'),
                            TextEntry::make('reason')->label('Przyczyna'),
                            TextEntry::make('cost')->label('Wartość netto'),
                        ])
                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 5]),
                ]),
            Section::make('Integracja API i webhooki')
                ->columnSpanFull()
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->schema([
                    TextEntry::make('api_active_tokens')->label('Aktywne tokeny API')
                        ->state(fn (Shop $r): int => $r->tokens()
                            ->where(static function ($q): void {
                                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                            })
                            ->count()),
                    TextEntry::make('webhook_status')->label('Status webhooka')->badge()
                        ->state(function (Shop $r): string {
                            $endpoint = $r->webhookEndpoint;
                            if ($endpoint === null) {
                                return 'Brak konfiguracji';
                            }

                            return $endpoint->active ? 'Aktywny' : 'Wyłączony';
                        })
                        ->color(function (Shop $r): string {
                            $endpoint = $r->webhookEndpoint;
                            if ($endpoint === null) {
                                return 'gray';
                            }

                            return $endpoint->active ? 'success' : 'danger';
                        }),
                    TextEntry::make('webhook_url')->label('Adres webhooka')
                        ->state(fn (Shop $r): string => $r->webhookEndpoint !== null ? $r->webhookEndpoint->url : 'brak danych'),
                    TextEntry::make('webhook_failures')->label('Kolejne błędy dostarczenia')
                        ->state(fn (Shop $r): string => $r->webhookEndpoint !== null ? (string) $r->webhookEndpoint->consecutive_failures : 'brak danych'),
                    TextEntry::make('webhook_disabled_at')->label('Wyłączono awaryjnie')
                        ->state(fn (Shop $r): ?string => $r->webhookEndpoint?->disabled_at?->copy()->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i'))
                        ->placeholder('brak danych'),
                    TextEntry::make('webhook_disabled_reason')->label('Powód wyłączenia webhooka')
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 3])
                        ->state(fn (Shop $r): ?string => $r->webhookEndpoint?->disabled_reason)
                        ->placeholder('brak danych'),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function shopActions(): array
    {
        return [
            self::decide('restoreInStock', 'Przywróć status „Na stanie”', fn (Shop $r) => $r->in_stock_suspended_at !== null, [],
                fn (Shop $r, array $d) => app(RestoreShopInStockStanding::class)->handle(Support::user(), $r, $d['reason']))
                ->color('success')
                ->icon(Heroicon::OutlinedArrowPath),
            self::decide('exception', 'Odstępstwo od progu', fn (Shop $r) => in_array($r->state, [ShopState::Preparation, ShopState::Active, ShopState::Suspended], true), [
                DateTimePicker::make('from')->label('Od')->required()->default(now())->timezone((string) config('app.display_timezone')),
                DateTimePicker::make('to')->label('Do')->required()->after('from')->timezone((string) config('app.display_timezone')),
            ], fn (Shop $r, array $d) => app(GrantActivationException::class)->handle(Support::user(), $r, Carbon::parse($d['from']), Carbon::parse($d['to']), $d['reason']))
                ->icon(Heroicon::OutlinedShieldCheck),
            self::decide('suspend', 'Wstrzymaj', fn (Shop $r) => in_array($r->state, [ShopState::Preparation, ShopState::Active], true), [],
                fn (Shop $r, array $d) => app(SuspendShop::class)->handle(Support::user(), $r, $d['reason']))
                ->color('danger')
                ->icon(Heroicon::OutlinedPauseCircle),
            self::decide('resume', 'Wznów', fn (Shop $r) => $r->state === ShopState::Suspended, [],
                fn (Shop $r, array $d) => app(ResumeShop::class)->handle(Support::user(), $r, $d['reason']))
                ->color('success')
                ->icon(Heroicon::OutlinedPlayCircle),
        ];
    }

    /** @param list<mixed> $fields */
    private static function decide(string $name, string $label, Closure $visible, array $fields, Closure $call): Action
    {
        return Action::make($name)->label($label)->authorize('manage-users')->visible($visible)->requiresConfirmation()
            ->schema([...$fields, TextInput::make('reason')->label('Powód')->required()->maxLength(255)])
            ->action(fn (Shop $record, array $data, Action $action) => Support::run($action, fn () => $call($record, $data)))
            ->successNotificationTitle('Zapisano');
    }

    public static function getRelations(): array
    {
        return [
            LocationsRelationManager::class,
            ActivationExceptionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShops::route('/'),
            'view' => ViewShop::route('/{record}'),
        ];
    }
}
