<?php

namespace App\Filament\Shop\Resources\Stocktakes;

use App\Domain\Shops\Actions\CancelStocktake;
use App\Domain\Shops\Actions\CloseStocktake;
use App\Domain\Shops\Data\CancelStocktakeData;
use App\Domain\Shops\Data\CloseStocktakeData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeState;
use App\Filament\Shop\Resources\Stocktakes\Pages\CountStocktake;
use App\Filament\Shop\Resources\Stocktakes\Pages\ListStocktakes;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Spisy z natury (inwentaryzacja) w magazynie sklepu z arkuszem HTML/CSV i rozliczeniem korekt INW. */
class StocktakeResource extends Resource
{
    protected static ?string $model = Stocktake::class;

    protected static ?string $slug = 'spisy-z-natury';

    protected static ?string $modelLabel = 'spis z natury';

    protected static ?string $pluralModelLabel = 'Spisy z natury';

    protected static string|UnitEnum|null $navigationGroup = 'Magazyn';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Otwarty spis z natury w trakcie liczenia';

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Stocktake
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

        $openCount = Stocktake::query()
            ->where('shop_id', $shop->id)
            ->where('state', StocktakeState::Open->value)
            ->count();

        return $openCount > 0 ? (string) $openCount : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');

        return $table
            ->defaultSort('stocktake_date', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['location', 'opener', 'closer'])
                ->withCount([
                    'lines',
                    'lines as counted_lines_count' => fn (Builder $q) => $q->whereNotNull('counted_qty'),
                ]))
            ->columns([
                TextColumn::make('name')
                    ->label('Nazwa spisu')
                    ->description(fn (Stocktake $r): string => $r->scopeLabel())
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('stocktake_date')
                    ->label('Data spisu')
                    ->date('d.m.Y')
                    ->sortable(),
                TextColumn::make('state')
                    ->label('Stan')
                    ->badge()
                    ->formatStateUsing(fn (StocktakeState $state): string => $state->label())
                    ->color(fn (StocktakeState $state): string => $state->color()),
                TextColumn::make('progress')
                    ->label('Policzone')
                    ->getStateUsing(fn (Stocktake $r): string => ((int) $r->getAttribute('counted_lines_count')).' / '.((int) $r->getAttribute('lines_count'))),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->placeholder('Cały sklep')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opener.name')
                    ->label('Otworzył')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('closer.name')
                    ->label('Zamknął')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opened_at')
                    ->label('Otwarto')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Stan')
                    ->options(collect(StocktakeState::cases())->mapWithKeys(fn (StocktakeState $s): array => [$s->value => $s->label()])->all()),
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                Action::make('count')
                    ->label(fn (Stocktake $r): string => $r->isOpen() ? 'Policz' : 'Arkusz')
                    ->icon(fn (Stocktake $r): Heroicon => $r->isOpen() ? Heroicon::OutlinedClipboardDocumentCheck : Heroicon::OutlinedEye)
                    ->url(fn (Stocktake $r): string => self::getUrl('view', ['record' => $r])),
                ActionGroup::make(self::recordActionList())->label('Akcje'),
            ]);
    }

    /** @return list<Action> */
    public static function recordActionList(): array
    {
        return [
            Action::make('printSheet')
                ->label('Drukuj arkusz (HTML)')
                ->icon(Heroicon::OutlinedPrinter)
                ->url(fn (Stocktake $r): string => route('shop.backoffice.stocktake-print', [
                    'shop' => Support::shop(),
                    'stocktake' => $r,
                ]), shouldOpenInNewTab: true),
            Action::make('exportCsv')
                ->label('Pobierz CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->url(fn (Stocktake $r): string => route('shop.backoffice.stocktake-csv', [
                    'shop' => Support::shop(),
                    'stocktake' => $r,
                ])),
            Action::make('close')
                ->label('Zamknij spis')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (Stocktake $r): bool => Support::canWriteBackoffice() && $r->isOpen())
                ->requiresConfirmation()
                ->modalHeading('Zamknij spis z natury i zapisz korekty INW')
                ->modalDescription('Różnice zostaną zapisane jako ruchy korekty INW z uwzględnieniem sprzedaży, dostaw i zamówień od chwili otwarcia, a powiązane oferty zostaną zsynchronizowane.')
                ->schema([
                    Toggle::make('treat_uncounted_as_zero')
                        ->label('Potraktuj niepoliczone pozycje jako 0')
                        ->helperText('Domyślnie zamknięcie wymaga policzenia wszystkich pozycji w spisie.')
                        ->default(false),
                    Textarea::make('note')
                        ->label('Uwagi końcowe (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(fn (Stocktake $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(CloseStocktake::class)->handle(
                        Support::user(),
                        $record,
                        new CloseStocktakeData(
                            treatUncountedAsZero: (bool) ($data['treat_uncounted_as_zero'] ?? false),
                            note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                        ),
                    ),
                ))
                ->successNotificationTitle('Zamknięto spis z natury i zaksięgowano korekty INW'),
            Action::make('cancel')
                ->label('Anuluj spis')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Stocktake $r): bool => Support::canWriteBackoffice() && $r->isOpen())
                ->requiresConfirmation()
                ->modalHeading('Anuluj otwarty spis z natury')
                ->modalDescription('Anulowanie nie zmienia stanów magazynowych ani ofert. Umożliwi otwarcie nowego spisu.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Powód anulowania (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(fn (Stocktake $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(CancelStocktake::class)->handle(
                        Support::user(),
                        $record,
                        new CancelStocktakeData(
                            reason: filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                        ),
                    ),
                ))
                ->successNotificationTitle('Anulowano spis z natury'),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStocktakes::route('/'),
            'view' => CountStocktake::route('/{record}'),
        ];
    }
}
