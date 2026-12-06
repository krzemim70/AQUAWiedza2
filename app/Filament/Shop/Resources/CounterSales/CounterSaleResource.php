<?php

namespace App\Filament\Shop\Resources\CounterSales;

use App\Domain\Shops\Actions\VoidCounterSale;
use App\Domain\Shops\Data\VoidCounterSaleData;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\CounterSaleItem;
use App\Domain\Shops\Models\CounterSalePaymentMethod;
use App\Filament\Shop\Resources\CounterSales\Pages\ListCounterSales;
use App\Filament\Shop\Resources\CounterSales\Pages\ViewCounterSale;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Historia sprzedaży stacjonarnej z lady z podsumowaniem stawek PTU i możliwością storna. */
class CounterSaleResource extends Resource
{
    protected static ?string $model = CounterSale::class;

    protected static ?string $slug = 'paragony-z-lady';

    protected static ?string $modelLabel = 'sprzedaż z lady';

    protected static ?string $pluralModelLabel = 'Historia sprzedaży z lady';

    protected static string|UnitEnum|null $navigationGroup = 'Sprzedaż';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'sale_no';

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof CounterSale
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

    public static function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone');

        return $table
            ->defaultSort('sold_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['location', 'seller'])->withCount('items'))
            ->columns([
                TextColumn::make('sale_no')
                    ->label('Nr dokumentu')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('total_gross_grosze')
                    ->label('Brutto')
                    ->formatStateUsing(fn (int $state): string => Support::money($state))
                    ->summarize(
                        Sum::make('gross_sum')
                            ->label('Razem')
                            ->formatStateUsing(fn (mixed $state): string => Support::money((int) $state)),
                    )
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->getStateUsing(fn (CounterSale $r): string => $r->isVoided() ? 'Storno' : 'Zatwierdzona')
                    ->color(fn (string $state): string => $state === 'Storno' ? 'danger' : 'success'),
                TextColumn::make('payment_method')
                    ->label('Płatność')
                    ->formatStateUsing(fn (CounterSalePaymentMethod $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('items_count')
                    ->label('Pozycji')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('seller.name')
                    ->label('Sprzedawca')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sold_at')
                    ->label('Data sprzedaży')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('payment_method')
                    ->label('Płatność')
                    ->options(collect(CounterSalePaymentMethod::cases())->mapWithKeys(fn (CounterSalePaymentMethod $m): array => [$m->value => $m->label()])->all()),
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (CounterSale $r): string => self::getUrl('view', ['record' => $r])),
                ActionGroup::make(self::saleActions())->label('Akcje'),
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
                            Section::make('Sprzedaż z lady')
                                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                                ->schema([
                                    TextEntry::make('sale_no')->label('Nr dokumentu'),
                                    TextEntry::make('location.name')->label('Placówka'),
                                    TextEntry::make('payment_method')
                                        ->label('Forma płatności')
                                        ->formatStateUsing(fn (CounterSalePaymentMethod $state): string => $state->label()),
                                    TextEntry::make('sold_at')->label('Data sprzedaży')->dateTime('d.m.Y H:i')->timezone($tz),
                                    TextEntry::make('seller.name')->label('Sprzedawca')->placeholder('brak danych'),
                                    TextEntry::make('void_reason')
                                        ->label('Powód storna')
                                        ->visible(fn (CounterSale $r): bool => $r->isVoided())
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Pozycje')
                                ->schema([
                                    RepeatableEntry::make('items')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (CounterSale $r): array => $r->items->map(fn (CounterSaleItem $i): array => [
                                            'name' => $i->name_snapshot.($i->variant_snapshot !== '' ? ' ('.$i->variant_snapshot.')' : ''),
                                            'qty' => $i->qty.' '.$i->unit_snapshot->label(),
                                            'unit_price' => Support::money($i->unit_price_gross_grosze),
                                            'vat' => $i->vat_rate->label(),
                                            'line_total' => Support::money($i->line_total_gross_grosze),
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('name')->label('Pozycja'),
                                            TextEntry::make('qty')->label('Ilość'),
                                            TextEntry::make('unit_price')->label('Cena det. brutto'),
                                            TextEntry::make('vat')->label('PTU'),
                                            TextEntry::make('line_total')->label('Wartość brutto'),
                                        ])
                                        ->columns(['default' => 2, 'sm' => 3, 'lg' => 5]),
                                ]),
                            Section::make('Podsumowanie stawek PTU (do wbicia na kasę fiskalną)')
                                ->description('Zestawienie operacyjne, nie stanowi paragonu ani kasy fiskalnej.')
                                ->schema([
                                    RepeatableEntry::make('ptu')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (CounterSale $r): array => collect($r->vat_summary)
                                            ->map(fn (array $row): array => [
                                                'label' => $row['label'],
                                                'net' => Support::money((int) $row['net_grosze']),
                                                'vat' => Support::money((int) $row['vat_grosze']),
                                                'gross' => Support::money((int) $row['gross_grosze']),
                                            ])
                                            ->values()
                                            ->all())
                                        ->schema([
                                            TextEntry::make('label')->label('Stawka PTU'),
                                            TextEntry::make('net')->label('Netto'),
                                            TextEntry::make('vat')->label('Kwota VAT'),
                                            TextEntry::make('gross')->label('Brutto'),
                                        ])
                                        ->columns(['default' => 2, 'sm' => 4]),
                                ]),
                        ]),
                    Section::make('Podsumowanie i status')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('status')
                                ->label('Status')
                                ->badge()
                                ->getStateUsing(fn (CounterSale $r): string => $r->isVoided() ? 'Storno' : 'Zatwierdzona')
                                ->color(fn (string $state): string => $state === 'Storno' ? 'danger' : 'success'),
                            TextEntry::make('total_gross_grosze')
                                ->label('Razem brutto')
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('cost_net_grosze')
                                ->label('Koszt własny netto (FEFO)')
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('cost_gross_grosze')
                                ->label('Koszt własny brutto (FEFO)')
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('voided_at')
                                ->label('Data storna')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->visible(fn (CounterSale $r): bool => $r->isVoided()),
                        ]),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function saleActions(): array
    {
        return [
            Action::make('voidSale')
                ->label('Stornuj sprzedaż')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('danger')
                ->visible(fn (CounterSale $r): bool => Support::canWriteBackoffice() && ! $r->isVoided())
                ->requiresConfirmation()
                ->modalDescription('Przywraca sprzedane sztuki na oryginalne partie FEFO, stan na sprzedaży oraz powiązaną ofertę.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Powód storna')
                        ->required()
                        ->minLength(3)
                        ->maxLength(255),
                ])
                ->action(fn (CounterSale $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(VoidCounterSale::class)->handle(
                        Support::user(),
                        $record,
                        new VoidCounterSaleData(reason: (string) $data['reason']),
                    ),
                ))
                ->successNotificationTitle('Wystornowano sprzedaż z lady i przywrócono stan'),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCounterSales::route('/'),
            'view' => ViewCounterSale::route('/{record}'),
        ];
    }
}
