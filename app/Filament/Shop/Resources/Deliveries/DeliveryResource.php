<?php

namespace App\Filament\Shop\Resources\Deliveries;

use App\Domain\Shops\Actions\MarkDeliveryPaid;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliveryItem;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Deliveries\Pages\ListDeliveries;
use App\Filament\Shop\Resources\Deliveries\Pages\ViewDelivery;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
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
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Dokumenty przyjęcia dostaw (PZ) od hurtowni i hodowców wraz z terminami płatności. */
class DeliveryResource extends Resource
{
    protected static ?string $model = Delivery::class;

    protected static ?string $slug = 'dostawy';

    protected static ?string $modelLabel = 'dostawa PZ';

    protected static ?string $pluralModelLabel = 'Dostawy (PZ)';

    protected static string|UnitEnum|null $navigationGroup = 'Magazyn';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'doc_number';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Nieopłacone faktury hurtowni z terminem w ciągu 7 dni';

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Delivery
            && $record->shop_id === Filament::getTenant()?->getKey()
            && Support::canReadBackoffice();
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
        if (! Support::canReadBackoffice()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return null;
        }

        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $cutoff = now()->setTimezone($tz)->addDays(7)->toDateString();

        $count = Delivery::query()
            ->where('shop_id', $shop->id)
            ->whereNull('paid_at')
            ->whereNotNull('due_on')
            ->where('due_on', '<=', $cutoff)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone');

        return $table
            ->defaultSort('received_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['supplier', 'location'])->withCount('items'))
            ->columns([
                TextColumn::make('doc_number')
                    ->label('Nr dokumentu')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('supplier.name')
                    ->label('Dostawca')
                    ->placeholder('Bez dostawcy')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('total_gross_grosze')
                    ->label('Brutto')
                    ->formatStateUsing(fn (int $state): string => Support::money($state))
                    ->summarize(
                        Sum::make('gross_sum')
                            ->label('Razem')
                            ->formatStateUsing(fn (mixed $state): string => Support::money((int) $state)),
                    )
                    ->sortable(),
                TextColumn::make('payment_status')
                    ->label('Płatność')
                    ->badge()
                    ->getStateUsing(fn (Delivery $r): string => self::paymentStatus($r))
                    ->color(fn (string $state): string => match ($state) {
                        'Opłacona' => 'success',
                        'Po terminie' => 'danger',
                        'Termin ≤ 7 dni' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('due_on')
                    ->label('Termin płatności')
                    ->date('d.m.Y')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('items_count')
                    ->label('Pozycji')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')
                    ->label('Źródło')
                    ->formatStateUsing(fn (DeliverySource $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('received_at')
                    ->label('Przyjęto')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('supplier_id')
                    ->label('Dostawca')
                    ->options(fn (): array => Support::shop()->suppliers()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('source')
                    ->label('Źródło')
                    ->options(collect(DeliverySource::cases())->mapWithKeys(fn (DeliverySource $s): array => [$s->value => $s->label()])->all()),
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (Delivery $r): string => self::getUrl('view', ['record' => $r])),
                ActionGroup::make(self::deliveryActions())->label('Akcje'),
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
                            Section::make('Dokument dostawy (PZ)')
                                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                                ->schema([
                                    TextEntry::make('doc_number')->label('Nr dokumentu'),
                                    TextEntry::make('supplier.name')->label('Dostawca')->placeholder('Bez dostawcy'),
                                    TextEntry::make('location.name')->label('Placówka'),
                                    TextEntry::make('issued_on')->label('Data wystawienia')->date('d.m.Y'),
                                    TextEntry::make('received_at')->label('Data przyjęcia')->dateTime('d.m.Y H:i')->timezone($tz),
                                    TextEntry::make('source')->label('Źródło')->formatStateUsing(fn (DeliverySource $state): string => $state->label()),
                                    TextEntry::make('ksef_ref')->label('Numer KSeF')->placeholder('brak danych'),
                                    TextEntry::make('receiver.name')->label('Przyjął')->placeholder('brak danych'),
                                    TextEntry::make('note')->label('Uwagi')->placeholder('brak danych')->columnSpanFull(),
                                ]),
                            Section::make('Pozycje dostawy i utworzone partie')
                                ->schema([
                                    RepeatableEntry::make('items')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (Delivery $r): array => $r->items()->with(['stockItem', 'batch'])->get()->map(fn (DeliveryItem $i): array => [
                                            'name' => $i->stockItem->name.($i->stockItem->variant !== '' ? ' ('.$i->stockItem->variant.')' : ''),
                                            'qty' => $i->qty.' '.$i->stockItem->unit->label(),
                                            'cost_net' => Support::money($i->unit_cost_net_grosze),
                                            'vat' => $i->vat_rate->label(),
                                            'pool' => $i->to_quarantine ? 'Kwarantanna' : 'Sprzedaż',
                                            'batch' => ($i->batch_code ?: ($i->batch !== null ? '#'.$i->batch->id : 'brak danych')).($i->expires_at !== null ? ' · ważna do '.$i->expires_at->format('d.m.Y') : ''),
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('name')->label('Pozycja'),
                                            TextEntry::make('qty')->label('Ilość'),
                                            TextEntry::make('cost_net')->label('Zakup netto'),
                                            TextEntry::make('vat')->label('VAT'),
                                            TextEntry::make('pool')->label('Pula'),
                                            TextEntry::make('batch')->label('Partia / ważność'),
                                        ])
                                        ->columns(['default' => 2, 'sm' => 3, 'lg' => 6]),
                                ]),
                        ]),
                    Section::make('Wartość i płatność')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('total_net_grosze')
                                ->label('Wartość netto')
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('total_gross_grosze')
                                ->label('Wartość brutto')
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('due_on')
                                ->label('Termin płatności')
                                ->date('d.m.Y')
                                ->placeholder('brak danych'),
                            TextEntry::make('payment_status')
                                ->label('Status płatności')
                                ->badge()
                                ->getStateUsing(fn (Delivery $r): string => self::paymentStatus($r))
                                ->color(fn (string $state): string => match ($state) {
                                    'Opłacona' => 'success',
                                    'Po terminie' => 'danger',
                                    'Termin ≤ 7 dni' => 'warning',
                                    default => 'gray',
                                }),
                            TextEntry::make('paid_at')
                                ->label('Opłacono')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                        ]),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function deliveryActions(): array
    {
        return [
            Action::make('markPaid')
                ->label('Oznacz jako opłaconą')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (Delivery $r): bool => Support::canWriteBackoffice() && $r->paid_at === null)
                ->requiresConfirmation()
                ->action(fn (Delivery $record, Action $action) => Support::run(
                    $action,
                    fn () => app(MarkDeliveryPaid::class)->handle(Support::user(), $record),
                ))
                ->successNotificationTitle('Oznaczono dostawę jako opłaconą'),
        ];
    }

    private static function paymentStatus(Delivery $delivery): string
    {
        if ($delivery->paid_at !== null) {
            return 'Opłacona';
        }
        if ($delivery->due_on === null) {
            return 'Nieopłacona';
        }

        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $today = now()->setTimezone($tz)->toDateString();
        $in7Days = now()->setTimezone($tz)->addDays(7)->toDateString();
        $due = $delivery->due_on->toDateString();

        if ($due < $today) {
            return 'Po terminie';
        }
        if ($due <= $in7Days) {
            return 'Termin ≤ 7 dni';
        }

        return 'Nieopłacona';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveries::route('/'),
            'view' => ViewDelivery::route('/{record}'),
        ];
    }
}
