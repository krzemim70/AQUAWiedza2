<?php

namespace App\Filament\Shop\Resources\StockLosses;

use App\Domain\Shops\Actions\GenerateLossProtocol;
use App\Domain\Shops\Data\GenerateLossProtocolData;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Filament\Shop\Resources\StockLosses\Pages\ListStockLosses;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Rejestr strat magazynowych (śnięcia, przeterminowania, uszkodzenia) i wydruk Protokołów strat RW. */
class StockLossResource extends Resource
{
    protected static ?string $model = StockLoss::class;

    protected static ?string $slug = 'protokoly-strat';

    protected static ?string $modelLabel = 'strata RW';

    protected static ?string $pluralModelLabel = 'Straty i protokoły RW';

    protected static string|UnitEnum|null $navigationGroup = 'Magazyn';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof StockLoss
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
            ->defaultSort('occurred_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['stockItem', 'location', 'batch', 'recorder']))
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Data')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->sortable(),
                TextColumn::make('stockItem.name')
                    ->label('Pozycja')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('qty')
                    ->label('Ilość')
                    ->formatStateUsing(fn (int $state, StockLoss $r): string => $state.' '.$r->stockItem->unit->label())
                    ->sortable(),
                TextColumn::make('total_cost_net_grosze')
                    ->label('Koszt netto')
                    ->formatStateUsing(fn (int $state): string => Support::money($state))
                    ->summarize(
                        Sum::make('loss_sum')
                            ->label('Razem')
                            ->formatStateUsing(fn (mixed $state): string => Support::money((int) $state)),
                    )
                    ->sortable(),
                TextColumn::make('protocol_no')
                    ->label('Protokół RW')
                    ->badge()
                    ->placeholder('Bez protokołu')
                    ->color(fn (?string $state): string => $state !== null ? 'success' : 'warning')
                    ->searchable(),
                TextColumn::make('reason_code')
                    ->label('Powód')
                    ->formatStateUsing(fn (StockLossReason $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source_pool')
                    ->label('Pula')
                    ->formatStateUsing(fn (StockLossPool $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('note')
                    ->label('Opis')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('reason_code')
                    ->label('Powód')
                    ->options(collect(StockLossReason::cases())->mapWithKeys(fn (StockLossReason $r): array => [$r->value => $r->label()])->all()),
                SelectFilter::make('source_pool')
                    ->label('Pula')
                    ->options(collect(StockLossPool::cases())->mapWithKeys(fn (StockLossPool $p): array => [$p->value => $p->label()])->all()),
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('printProtocol')
                        ->label('Drukuj protokół RW')
                        ->icon(Heroicon::OutlinedPrinter)
                        ->visible(fn (StockLoss $r): bool => $r->protocol_no !== null)
                        ->url(fn (StockLoss $r): string => route('shop.backoffice.loss-protocol', [
                            'shop' => Support::shop(),
                            'protocol' => $r->protocol_no,
                        ]), shouldOpenInNewTab: true),
                    Action::make('downloadProtocolCsv')
                        ->label('Pobierz CSV protokołu')
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->visible(fn (StockLoss $r): bool => $r->protocol_no !== null)
                        ->url(fn (StockLoss $r): string => route('shop.backoffice.loss-protocol', [
                            'shop' => Support::shop(),
                            'protocol' => $r->protocol_no,
                            'format' => 'csv',
                        ])),
                ])->label('Akcje'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('generateProtocolSelected')
                        ->label('Utwórz protokół RW z zaznaczonych')
                        ->icon(Heroicon::OutlinedDocumentCheck)
                        ->visible(fn (): bool => Support::canWriteBackoffice())
                        ->schema([
                            Textarea::make('disposal_note')
                                ->label('Sposób utylizacji (opcjonalnie)')
                                ->maxLength(255),
                        ])
                        ->action(function (Collection $records, array $data, BulkAction $action): void {
                            Support::run($action, function () use ($records, $data): void {
                                $losses = $records->filter(fn (mixed $r): bool => $r instanceof StockLoss);
                                $locationIds = $losses->pluck('location_id')->unique()->values()->all();

                                if (count($locationIds) !== 1) {
                                    throw ValidationException::withMessages([
                                        'loss_ids' => 'Zaznacz wpisy strat należące do jednej placówki.',
                                    ]);
                                }

                                app(GenerateLossProtocol::class)->handle(
                                    Support::user(),
                                    Support::shop(),
                                    new GenerateLossProtocolData(
                                        locationId: (int) $locationIds[0],
                                        lossIds: array_values(array_map('intval', $losses->modelKeys())),
                                        disposalNote: filled($data['disposal_note'] ?? null) ? (string) $data['disposal_note'] : null,
                                    ),
                                );
                            });
                        })
                        ->successNotificationTitle('Wygenerowano protokół strat RW')
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStockLosses::route('/')];
    }
}
