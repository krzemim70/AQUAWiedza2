<?php

namespace App\Filament\Shop\Resources\StockItems;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Actions\AdjustStockItem;
use App\Domain\Shops\Actions\LinkOfferToStockItem;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Actions\ReleaseFromQuarantine;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\UnlinkOfferFromStockItem;
use App\Domain\Shops\Data\AdjustStockItemData;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Data\ReleaseFromQuarantineData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Resources\StockItems\Pages\ListStockItems;
use App\Filament\Shop\Resources\StockItems\Pages\ViewStockItem;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Kartoteka magazynowa placówek sklepu: stany, kody EAN 29…, kwarantanna, partie FEFO i spięcie z ofertami. */
class StockItemResource extends Resource
{
    protected static ?string $model = StockItem::class;

    protected static ?string $slug = 'magazyn';

    protected static ?string $modelLabel = 'pozycja magazynowa';

    protected static ?string $pluralModelLabel = 'Kartoteka magazynu';

    protected static string|UnitEnum|null $navigationGroup = 'Magazyn';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Pozycje w kwarantannie lub poniżej stanu minimalnego';

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof StockItem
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

        $count = StockItem::query()
            ->where('shop_id', $shop->id)
            ->where('active', true)
            ->where(function (Builder $query): void {
                $query->where('quarantine_qty', '>', 0)
                    ->orWhere(function (Builder $low): void {
                        $low->where('min_qty', '>', 0)
                            ->whereColumn('sellable_qty', '<', 'min_qty');
                    });
            })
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
        return ['name', 'internal_ean13', 'ean', 'sku', 'legacy_id'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        if (! $record instanceof StockItem) {
            return '';
        }

        return $record->variant !== '' ? "{$record->name} ({$record->variant})" : $record->name;
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof StockItem) {
            return [];
        }

        return [
            'EAN' => $record->internal_ean13 ?? $record->ean ?? 'brak danych',
            'Na sprzedaży' => $record->sellable_qty.' '.$record->unit->label(),
            'Cena det.' => Support::money($record->retail_price_grosze),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['location', 'offer']))
            ->columns([
                TextColumn::make('name')
                    ->label('Pozycja')
                    ->description(fn (StockItem $r): string => self::subtitle($r))
                    ->searchable(['name', 'variant', 'internal_ean13', 'ean', 'sku', 'legacy_id'])
                    ->sortable()
                    ->wrap(),
                TextColumn::make('sellable_qty')
                    ->label('Na sprzedaży')
                    ->formatStateUsing(fn (int $state, StockItem $r): string => $state.' '.$r->unit->label())
                    ->color(fn (StockItem $r): string => $r->min_qty > 0 && $r->sellable_qty < $r->min_qty ? 'danger' : 'gray')
                    ->summarize(Sum::make('sellable_sum')->label('Razem'))
                    ->sortable(),
                TextColumn::make('retail_price_grosze')
                    ->label('Cena det.')
                    ->formatStateUsing(fn (int $state): string => Support::money($state))
                    ->sortable(),
                TextColumn::make('quarantine_qty')
                    ->label('Kwarantanna')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->sortable(),
                TextColumn::make('reserved_qty')
                    ->label('Rezerwacje')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('min_qty')
                    ->label('Stan min.')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vat_rate')
                    ->label('VAT')
                    ->formatStateUsing(fn (VatRate $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('internal_ean13')
                    ->label('EAN wewnętrzny')
                    ->placeholder('brak danych')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ean')
                    ->label('EAN producenta')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('offer_link')
                    ->label('Oferta')
                    ->badge()
                    ->getStateUsing(fn (StockItem $r): string => match (true) {
                        $r->offer !== null => 'Powiązana',
                        $r->isPrivate() => 'Prywatna',
                        default => 'Niepodpięta',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Powiązana' => 'success',
                        'Prywatna' => 'gray',
                        default => 'info',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('active')
                    ->label('Aktywna')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('vat_rate')
                    ->label('Stawka VAT')
                    ->options(collect(VatRate::cases())->mapWithKeys(fn (VatRate $v): array => [$v->value => $v->label()])->all()),
                TernaryFilter::make('active')
                    ->label('Aktywność')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Aktywne')
                    ->falseLabel('Nieaktywne'),
                TernaryFilter::make('private')
                    ->label('Pochodzenie')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Prywatne (spoza katalogu)')
                    ->falseLabel('Z katalogu Aikwarium')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNull('area'),
                        false: fn (Builder $query) => $query->whereNotNull('area'),
                        blank: fn (Builder $query) => $query,
                    ),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (StockItem $r): string => self::getUrl('view', ['record' => $r])),
                ActionGroup::make(self::itemActions())->label('Akcje'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('printLabels')
                        ->label('Drukuj etykiety EAN')
                        ->icon(Heroicon::OutlinedQrCode)
                        ->action(fn (Collection $records) => redirect()->to(route('shop.backoffice.labels', [
                            'shop' => Support::shop(),
                            'ids' => implode(',', $records->modelKeys()),
                        ])))
                        ->deselectRecordsAfterCompletion(),
                ]),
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
                            Section::make('Kartoteka pozycji')
                                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                                ->schema([
                                    TextEntry::make('name')->label('Nazwa'),
                                    TextEntry::make('variant')->label('Wariant')->placeholder('brak danych'),
                                    TextEntry::make('location.name')->label('Placówka'),
                                    TextEntry::make('internal_ean13')->label('EAN wewnętrzny (29…)')->placeholder('brak danych')->copyable(),
                                    TextEntry::make('ean')->label('EAN producenta')->placeholder('brak danych')->copyable(),
                                    TextEntry::make('sku')->label('SKU sklepu')->placeholder('brak danych'),
                                    TextEntry::make('catalog_ref')
                                        ->label('Powiązanie z katalogiem')
                                        ->getStateUsing(fn (StockItem $r): string => $r->isPrivate()
                                            ? 'Pozycja prywatna (spoza katalogu)'
                                            : (($r->area?->label() ?? 'Katalog').' · '.$r->legacy_id))
                                        ->columnSpan(['default' => 1, 'sm' => 2]),
                                    TextEntry::make('unit')
                                        ->label('Jednostka')
                                        ->formatStateUsing(fn (StockUnit $state): string => $state->label()),
                                ]),
                            Section::make('Partie towaru (FEFO i kwarantanna)')
                                ->schema([
                                    RepeatableEntry::make('batches')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (StockItem $r): array => $r->batches()->fefo()->get()->map(fn (StockBatch $b): array => [
                                            'batch' => $b->batch_code ?: '#'.$b->id,
                                            'expires' => $b->expires_at?->format('d.m.Y') ?? 'Bez daty',
                                            'sellable' => (string) $b->remaining_sellable_qty,
                                            'quarantine' => (string) $b->remaining_quarantine_qty,
                                            'cost' => Support::money($b->unit_cost_net_grosze),
                                            'origin' => $b->origin_doc_ref ?? 'brak danych',
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('batch')->label('Nr partii'),
                                            TextEntry::make('expires')->label('Ważność'),
                                            TextEntry::make('sellable')->label('Na sprzedaży'),
                                            TextEntry::make('quarantine')->label('Kwarantanna'),
                                            TextEntry::make('cost')->label('Zakup netto'),
                                            TextEntry::make('origin')->label('CITES / PLW'),
                                        ])
                                        ->columns(['default' => 2, 'sm' => 3, 'lg' => 6]),
                                ]),
                            Section::make('Ostatnie ruchy magazynowe')
                                ->schema([
                                    RepeatableEntry::make('movements')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (StockItem $r): array => $r->movements()->with('actor')->limit(20)->get()->map(fn (StockMovement $m): array => [
                                            'at' => $m->occurred_at->timezone($tz)->format('d.m.Y H:i'),
                                            'kind' => self::movementLabel($m->kind),
                                            'delta' => sprintf('%+d / kw. %+d', $m->delta_free, $m->delta_quarantine),
                                            'after' => $m->free_after.' (rez. '.$m->reserved_after.')',
                                            'reason' => $m->reason ?? 'brak danych',
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('at')->label('Kiedy'),
                                            TextEntry::make('kind')->label('Operacja'),
                                            TextEntry::make('delta')->label('Zmiana'),
                                            TextEntry::make('after')->label('Stan po'),
                                            TextEntry::make('reason')->label('Opis'),
                                        ])
                                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 5]),
                                ]),
                        ]),
                    Section::make('Stany, ceny i status „Na stanie”')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('sellable_qty')
                                ->label('Na sprzedaży')
                                ->formatStateUsing(fn (int $state, StockItem $r): string => $state.' '.$r->unit->label()),
                            TextEntry::make('quarantine_qty')
                                ->label('W kwarantannie')
                                ->formatStateUsing(fn (int $state, StockItem $r): string => $state.' '.$r->unit->label()),
                            TextEntry::make('reserved_qty')
                                ->label('Zarezerwowane pod zamówienia')
                                ->formatStateUsing(fn (int $state, StockItem $r): string => $state.' '.$r->unit->label()),
                            TextEntry::make('min_qty')
                                ->label('Próg stanu minimalnego')
                                ->formatStateUsing(fn (int $state, StockItem $r): string => $state.' '.$r->unit->label()),
                            TextEntry::make('retail_price_grosze')
                                ->label('Cena detaliczna brutto')
                                ->formatStateUsing(fn (int $state): string => Support::money($state)),
                            TextEntry::make('vat_rate')
                                ->label('Stawka PTU / VAT')
                                ->formatStateUsing(fn (VatRate $state): string => $state->label()),
                            TextEntry::make('last_cost_net_grosze')
                                ->label('Ostatni koszt zakupu netto')
                                ->formatStateUsing(fn (?int $state): string => $state !== null ? Support::money($state) : 'brak danych'),
                            TextEntry::make('offer_status')
                                ->label('Oferta publiczna')
                                ->badge()
                                ->getStateUsing(fn (StockItem $r): string => self::offerEligibilityLabel($r))
                                ->color(fn (string $state): string => str_starts_with($state, 'Na stanie') ? 'success' : 'gray'),
                            TextEntry::make('version')->label('Wersja rekordu'),
                        ]),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function itemActions(): array
    {
        return [
            Action::make('edit')
                ->label('Edytuj pozycję')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->fillForm(fn (StockItem $r): array => [
                    'name' => $r->name,
                    'variant' => $r->variant,
                    'sku' => $r->sku,
                    'ean' => $r->ean,
                    'unit' => $r->unit->value,
                    'vat_rate' => $r->vat_rate->value,
                    'retail_price' => $r->retail_price_grosze / 100,
                    'last_cost_net' => $r->last_cost_net_grosze !== null ? $r->last_cost_net_grosze / 100 : null,
                    'min_qty' => $r->min_qty,
                    'tracks_batches' => $r->tracks_batches,
                    'active' => $r->active,
                    'record' => $r->area !== null && $r->legacy_id !== null ? $r->area->value.':'.$r->legacy_id : null,
                ])
                ->schema(fn (StockItem $r): array => self::formFields($r))
                ->action(fn (StockItem $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(SaveStockItem::class)->handle(
                        Support::user(),
                        Support::shop(),
                        self::toDto($data, $record),
                        $record,
                    ),
                ))
                ->successNotificationTitle('Zapisano pozycję magazynową'),
            Action::make('adjust')
                ->label('Korekta stanu')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->fillForm(fn (StockItem $r): array => [
                    'version' => $r->version,
                    'sellable_qty' => $r->sellable_qty,
                    'quarantine_qty' => $r->quarantine_qty,
                ])
                ->schema([
                    Hidden::make('version'),
                    TextInput::make('sellable_qty')
                        ->label('Nowa ilość na sprzedaży')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->required(),
                    TextInput::make('quarantine_qty')
                        ->label('Nowa ilość w kwarantannie')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->required(),
                    Textarea::make('reason')
                        ->label('Powód korekty')
                        ->maxLength(255),
                ])
                ->action(fn (StockItem $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(AdjustStockItem::class)->handle(
                        Support::user(),
                        $record,
                        new AdjustStockItemData(
                            expectedVersion: (int) $data['version'],
                            newSellableQty: (int) $data['sellable_qty'],
                            newQuarantineQty: (int) $data['quarantine_qty'],
                            reason: isset($data['reason']) && $data['reason'] !== '' ? (string) $data['reason'] : null,
                        ),
                    ),
                ))
                ->successNotificationTitle('Skorygowano stan pozycji'),
            Action::make('releaseQuarantine')
                ->label('Zwolnij z kwarantanny')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (StockItem $r): bool => Support::canWriteBackoffice() && $r->quarantine_qty > 0)
                ->fillForm(fn (StockItem $r): array => ['qty' => $r->quarantine_qty])
                ->schema(fn (StockItem $r): array => [
                    TextInput::make('qty')
                        ->label('Ilość do zwolnienia na sprzedaż')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue($r->quarantine_qty)
                        ->required(),
                    Select::make('batch_id')
                        ->label('Partia (opcjonalnie, domyślnie FEFO)')
                        ->options(fn (): array => $r->batches()
                            ->where('remaining_quarantine_qty', '>', 0)
                            ->fefo()
                            ->get()
                            ->mapWithKeys(fn (StockBatch $b): array => [
                                $b->id => ($b->batch_code ?: '#'.$b->id).': '.$b->remaining_quarantine_qty.' szt.',
                            ])
                            ->all())
                        ->placeholder('Automatycznie wg FEFO'),
                    Textarea::make('note')
                        ->label('Notatka (np. po aklimatyzacji)')
                        ->maxLength(255),
                ])
                ->action(fn (StockItem $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(ReleaseFromQuarantine::class)->handle(
                        Support::user(),
                        $record,
                        new ReleaseFromQuarantineData(
                            qty: (int) $data['qty'],
                            batchId: filled($data['batch_id'] ?? null) ? (int) $data['batch_id'] : null,
                            note: isset($data['note']) && $data['note'] !== '' ? (string) $data['note'] : null,
                        ),
                    ),
                ))
                ->successNotificationTitle('Zwolniono z kwarantanny na sprzedaż'),
            Action::make('recordLoss')
                ->label('Zgłoś stratę (RW)')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('danger')
                ->visible(fn (StockItem $r): bool => Support::canWriteBackoffice() && ($r->sellable_qty > 0 || $r->quarantine_qty > 0))
                ->fillForm(fn (StockItem $r): array => [
                    'source_pool' => $r->sellable_qty > 0 ? StockLossPool::Sellable->value : StockLossPool::Quarantine->value,
                    'qty' => 1,
                    'reason_code' => $r->sellable_qty > 0 ? StockLossReason::MortalityTank->value : StockLossReason::MortalityQuarantine->value,
                ])
                ->schema([
                    Select::make('source_pool')
                        ->label('Pula')
                        ->options([
                            StockLossPool::Sellable->value => StockLossPool::Sellable->label(),
                            StockLossPool::Quarantine->value => StockLossPool::Quarantine->label(),
                        ])
                        ->required(),
                    TextInput::make('qty')
                        ->label('Ilość straty')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->required(),
                    Select::make('reason_code')
                        ->label('Powód straty')
                        ->options(collect(StockLossReason::cases())->mapWithKeys(fn (StockLossReason $reason): array => [$reason->value => $reason->label()])->all())
                        ->required(),
                    Textarea::make('note')
                        ->label('Opis / uwagi (obowiązkowy dla „Inna przyczyna”)')
                        ->maxLength(255),
                    Textarea::make('disposal_note')
                        ->label('Sposób utylizacji (opcjonalnie)')
                        ->maxLength(255),
                ])
                ->action(fn (StockItem $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(RecordStockLoss::class)->handle(
                        Support::user(),
                        $record,
                        new RecordStockLossData(
                            sourcePool: StockLossPool::from((string) $data['source_pool']),
                            qty: (int) $data['qty'],
                            reason: StockLossReason::from((string) $data['reason_code']),
                            note: isset($data['note']) && $data['note'] !== '' ? (string) $data['note'] : null,
                            disposalNote: isset($data['disposal_note']) && $data['disposal_note'] !== '' ? (string) $data['disposal_note'] : null,
                        ),
                    ),
                ))
                ->successNotificationTitle('Zarejestrowano stratę magazynową RW'),
            Action::make('linkOffer')
                ->label('Powiąż z ofertą')
                ->icon(Heroicon::OutlinedLink)
                ->visible(fn (StockItem $r): bool => Support::canWriteBackoffice() && ! $r->isPrivate() && $r->active && $r->offer === null)
                ->schema(fn (StockItem $r): array => [
                    Select::make('offer_id')
                        ->label('Wybierz ofertę tej placówki')
                        ->options(fn (): array => Offer::query()
                            ->where('shop_id', $r->shop_id)
                            ->where('location_id', $r->location_id)
                            ->where('area', $r->area?->value)
                            ->where('legacy_id', $r->legacy_id)
                            ->whereNull('stock_item_id')
                            ->where('reserved_qty', 0)
                            ->get()
                            ->mapWithKeys(fn (Offer $o): array => [
                                $o->id => ($o->variant !== '' ? $o->variant : 'Domyślny wariant').' · '.Support::money($o->price_grosze).' ('.$o->state->label().')',
                            ])
                            ->all())
                        ->required()
                        ->helperText('Ilość wybranej oferty zostanie zsynchronizowana ze stanem na sprzedaży.'),
                ])
                ->action(function (StockItem $record, array $data, Action $action): void {
                    $offer = Offer::where('shop_id', $record->shop_id)->findOrFail((int) $data['offer_id']);
                    Support::run(
                        $action,
                        fn () => app(LinkOfferToStockItem::class)->handle(Support::user(), $record, $offer),
                    );
                })
                ->successNotificationTitle('Powiązano pozycję z ofertą'),
            Action::make('unlinkOffer')
                ->label('Odepnij od oferty')
                ->icon(Heroicon::OutlinedLinkSlash)
                ->color('warning')
                ->visible(fn (StockItem $r): bool => Support::canWriteBackoffice() && $r->offer !== null)
                ->requiresConfirmation()
                ->modalDescription('Oferta wróci do ręcznego zarządzania ilością („Do potwierdzenia”). Dostępne tylko przy braku aktywnych rezerwacji.')
                ->action(function (StockItem $record, Action $action): void {
                    $offer = $record->offer;
                    if ($offer === null) {
                        return;
                    }
                    Support::run(
                        $action,
                        fn () => app(UnlinkOfferFromStockItem::class)->handle(Support::user(), $offer),
                    );
                })
                ->successNotificationTitle('Odpięto pozycję od oferty'),
            Action::make('printLabel')
                ->label('Drukuj etykietę EAN')
                ->icon(Heroicon::OutlinedQrCode)
                ->url(fn (StockItem $r): string => route('shop.backoffice.labels', [
                    'shop' => Support::shop(),
                    'item' => $r->id,
                ]), shouldOpenInNewTab: true),
        ];
    }

    /** @return list<mixed> */
    public static function formFields(?StockItem $existing = null): array
    {
        $catalog = app(Catalog::class);
        $hasLinkedOffer = $existing?->offer !== null;

        $fields = [];
        if ($existing === null) {
            $fields[] = Select::make('location_id')
                ->label('Placówka')
                ->options(fn (): array => Support::shop()->locations()->where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                ->default(fn (): ?int => Support::shop()->locations()->where('active', true)->orderBy('id')->value('id'))
                ->required();
        }

        $fields[] = Select::make('record')
            ->label('Pozycja z katalogu Aikwarium (pozostaw puste dla pozycji prywatnej)')
            ->searchable()
            ->disabled($hasLinkedOffer)
            ->getSearchResultsUsing(fn (string $search): array => collect($catalog->search($search))
                ->mapWithKeys(fn ($e): array => [$e->area->value.':'.$e->id => $e->area->label().': '.$e->name])
                ->all())
            ->getOptionLabelUsing(function (string $value) use ($catalog): string {
                [$area, $id] = explode(':', $value, 2);

                return $catalog->labels(Area::from($area), [$id])[$id] ?? $value;
            });

        $fields[] = TextInput::make('name')->label('Nazwa w kartotece sklepu')->required()->maxLength(255);
        $fields[] = TextInput::make('variant')->label('Wariant (np. rozmiar, gramatura)')->maxLength(120);
        $fields[] = TextInput::make('sku')->label('Własny symbol / SKU')->maxLength(64);
        $fields[] = TextInput::make('ean')->label('Kod EAN producenta (8-14 cyfr)')->maxLength(14);
        $fields[] = Select::make('unit')
            ->label('Jednostka')
            ->options(collect(StockUnit::cases())->mapWithKeys(fn (StockUnit $u): array => [$u->value => $u->label()])->all())
            ->default(StockUnit::Pcs->value)
            ->required();
        $fields[] = Select::make('vat_rate')
            ->label('Stawka PTU / VAT')
            ->options(collect(VatRate::cases())->mapWithKeys(fn (VatRate $v): array => [$v->value => $v->label()])->all())
            ->default(VatRate::Rate23->value)
            ->required();
        $fields[] = TextInput::make('retail_price')
            ->label('Cena detaliczna brutto (zł)')
            ->numeric()
            ->minValue(0)
            ->step(0.01)
            ->default(0)
            ->required();
        $fields[] = TextInput::make('last_cost_net')
            ->label('Cena zakupu netto (zł, opcjonalnie)')
            ->numeric()
            ->minValue(0)
            ->step(0.01);

        if ($existing === null) {
            $fields[] = TextInput::make('sellable_qty')
                ->label('Stan początkowy na sprzedaży')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->default(0)
                ->required();
            $fields[] = TextInput::make('quarantine_qty')
                ->label('Stan początkowy w kwarantannie')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->default(0)
                ->required();
        }

        $fields[] = TextInput::make('min_qty')
            ->label('Próg stanu minimalnego (lista braków)')
            ->numeric()
            ->integer()
            ->minValue(0)
            ->default(0)
            ->required();
        $fields[] = Toggle::make('tracks_batches')
            ->label('Śledzenie partii / dat ważności (FEFO)')
            ->default(false);
        $fields[] = Toggle::make('active')
            ->label('Pozycja aktywna')
            ->disabled($hasLinkedOffer)
            ->default(true);

        return $fields;
    }

    /** @param array<string, mixed> $data */
    public static function toDto(array $data, ?StockItem $existing = null): StockItemData
    {
        $recordRaw = filled($data['record'] ?? null) ? (string) $data['record'] : null;
        if ($existing !== null && $existing->offer !== null) {
            $area = $existing->area;
            $legacyId = $existing->legacy_id;
            $active = $existing->active;
        } elseif ($recordRaw !== null && str_contains($recordRaw, ':')) {
            [$areaVal, $legacyId] = explode(':', $recordRaw, 2);
            $area = Area::from($areaVal);
            $active = (bool) ($data['active'] ?? true);
        } else {
            $area = null;
            $legacyId = null;
            $active = (bool) ($data['active'] ?? true);
        }

        return new StockItemData(
            locationId: $existing !== null ? $existing->location_id : (int) $data['location_id'],
            name: (string) $data['name'],
            area: $area,
            legacyId: $legacyId,
            variant: (string) ($data['variant'] ?? ''),
            sku: filled($data['sku'] ?? null) ? (string) $data['sku'] : null,
            ean: filled($data['ean'] ?? null) ? (string) $data['ean'] : null,
            unit: StockUnit::from((string) $data['unit']),
            vatRate: VatRate::from((string) $data['vat_rate']),
            retailPriceGrosze: (int) round((float) ($data['retail_price'] ?? 0) * 100),
            lastCostNetGrosze: filled($data['last_cost_net'] ?? null) ? (int) round((float) $data['last_cost_net'] * 100) : null,
            lastCostGrossGrosze: $existing?->last_cost_gross_grosze,
            sellableQty: $existing !== null ? $existing->sellable_qty : (int) ($data['sellable_qty'] ?? 0),
            quarantineQty: $existing !== null ? $existing->quarantine_qty : (int) ($data['quarantine_qty'] ?? 0),
            minQty: (int) ($data['min_qty'] ?? 0),
            tracksBatches: (bool) ($data['tracks_batches'] ?? false),
            active: $active,
        );
    }

    private static function subtitle(StockItem $item): string
    {
        $parts = [];
        if ($item->variant !== '') {
            $parts[] = $item->variant;
        }
        $parts[] = $item->isPrivate() ? 'Prywatna' : (($item->area?->label() ?? 'Katalog').' · '.$item->legacy_id);
        if ($item->internal_ean13 !== null) {
            $parts[] = 'EAN '.$item->internal_ean13;
        }

        return implode(' · ', $parts);
    }

    private static function movementLabel(string $kind): string
    {
        return match ($kind) {
            'opening' => 'Otwarcie',
            'delivery' => 'Dostawa PZ',
            'quarantine_release' => 'Zwolnienie z kwarantanny',
            'counter_sale' => 'Sprzedaż z lady',
            'counter_sale_void' => 'Storno sprzedaży z lady',
            'loss' => 'Strata RW',
            'loss_from_quarantine' => 'Strata z kwarantanny',
            'loss_from_reserved' => 'Strata z rezerwacji',
            'reserve' => 'Rezerwacja zamówienia',
            'release' => 'Zwolnienie rezerwacji',
            'issue' => 'Wydanie zamówienia',
            'adjust' => 'Korekta stanu',
            'INW', 'inw' => 'Inwentaryzacja (INW)',
            'link' => 'Powiązanie z ofertą',
            default => $kind,
        };
    }

    private static function offerEligibilityLabel(StockItem $item): string
    {
        $offer = $item->offer;
        if ($offer === null) {
            return $item->isPrivate() ? 'Pozycja prywatna' : 'Niepowiązana z ofertą';
        }

        $decision = app(InStockEligibility::class)->evaluate($offer);

        return $decision->eligible
            ? 'Na stanie (oferta #'.$offer->id.')'
            : 'Do potwierdzenia (oferta #'.$offer->id.')';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockItems::route('/'),
            'view' => ViewStockItem::route('/{record}'),
        ];
    }
}
