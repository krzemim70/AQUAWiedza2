<?php

namespace App\Filament\Shop\Resources\CashflowEntries;

use App\Domain\Shops\Actions\DeleteCashflowEntry;
use App\Domain\Shops\Actions\MarkCashflowPaid;
use App\Domain\Shops\Actions\RecordCashflowEntry;
use App\Domain\Shops\Data\RecordCashflowEntryData;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Resources\CashflowEntries\Pages\ListCashflowEntries;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

/** Operacyjny rejestr przychodów i rozchodów sklepu (zestawienie pomocnicze, nie stanowi księgi podatkowej). */
class CashflowEntryResource extends Resource
{
    protected static ?string $model = CashflowEntry::class;

    protected static ?string $slug = 'rejestr-przeplywow';

    protected static ?string $modelLabel = 'wpis operacyjny';

    protected static ?string $pluralModelLabel = 'Rejestr przepływów';

    protected static string|UnitEnum|null $navigationGroup = 'Analizy i opinie';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 4;

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof CashflowEntry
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
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');

        return $table
            ->description('Zestawienie operacyjne, nie stanowi księgi podatkowej ani KPiR.')
            ->defaultSort('occurred_on', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('location'))
            ->columns([
                TextColumn::make('occurred_on')
                    ->label('Data')
                    ->date('d.m.Y')
                    ->sortable(),
                TextColumn::make('direction')
                    ->label('Kierunek')
                    ->badge()
                    ->formatStateUsing(fn (CashflowDirection $state): string => $state->label())
                    ->color(fn (CashflowDirection $state): string => $state === CashflowDirection::Income ? 'success' : 'danger'),
                TextColumn::make('category')
                    ->label('Kategoria')
                    ->formatStateUsing(fn (CashflowCategory $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('amount_gross_grosze')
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
                    ->getStateUsing(fn (CashflowEntry $r): string => self::paymentStatus($r))
                    ->color(fn (string $state): string => match ($state) {
                        'Opłacone' => 'success',
                        'Po terminie' => 'danger',
                        'Termin ≤ 7 dni' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('description')
                    ->label('Opis')
                    ->searchable()
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('amount_net_grosze')
                    ->label('Netto')
                    ->formatStateUsing(fn (?int $state): string => $state !== null ? Support::money($state) : 'brak')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('vat_rate')
                    ->label('Stawka VAT')
                    ->formatStateUsing(fn (?VatRate $state): string => $state?->label() ?? 'brak')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('due_on')
                    ->label('Termin płatności')
                    ->date('d.m.Y')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('paid_at')
                    ->label('Opłacono')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->placeholder('Cały sklep')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source_kind')
                    ->label('Pochodzenie')
                    ->getStateUsing(fn (CashflowEntry $r): string => $r->isAutomatic() ? 'Automatyczny' : 'Ręczny')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('direction')
                    ->label('Kierunek')
                    ->options(collect(CashflowDirection::cases())->mapWithKeys(fn (CashflowDirection $d): array => [$d->value => $d->label()])->all()),
                SelectFilter::make('category')
                    ->label('Kategoria')
                    ->options(CashflowCategory::options()),
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                ActionGroup::make(self::entryActions())->label('Akcje'),
            ]);
    }

    /** @return list<Action> */
    public static function entryActions(): array
    {
        return [
            Action::make('markPaid')
                ->label('Oznacz jako opłacone')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (CashflowEntry $r): bool => Support::canWriteBackoffice() && ! $r->isPaid())
                ->requiresConfirmation()
                ->action(fn (CashflowEntry $record, Action $action) => Support::run(
                    $action,
                    fn () => app(MarkCashflowPaid::class)->handle(Support::user(), $record),
                ))
                ->successNotificationTitle('Oznaczono wpis jako opłacony'),
            Action::make('deleteManual')
                ->label('Usuń wpis ręczny')
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->visible(fn (CashflowEntry $r): bool => Support::canWriteBackoffice() && ! $r->isAutomatic())
                ->requiresConfirmation()
                ->action(fn (CashflowEntry $record, Action $action) => Support::run(
                    $action,
                    fn () => app(DeleteCashflowEntry::class)->handle(Support::user(), $record),
                ))
                ->successNotificationTitle('Usunięto wpis z rejestru'),
        ];
    }

    public static function manualEntryAction(CashflowDirection $direction): Action
    {
        $isExpense = $direction === CashflowDirection::Expense;
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');

        return Action::make($isExpense ? 'addExpense' : 'addIncome')
            ->label($isExpense ? 'Dodaj koszt / wydatek' : 'Dodaj inny przychód')
            ->icon($isExpense ? Heroicon::OutlinedMinusCircle : Heroicon::OutlinedPlusCircle)
            ->color($isExpense ? 'primary' : 'gray')
            ->visible(fn (): bool => Support::canWriteBackoffice())
            ->schema([
                Select::make('category')
                    ->label('Kategoria')
                    ->options($isExpense ? CashflowCategory::manualExpenseOptions() : CashflowCategory::manualIncomeOptions())
                    ->default($isExpense ? CashflowCategory::Electricity->value : CashflowCategory::Service->value)
                    ->required(),
                Select::make('location_id')
                    ->label('Placówka (puste = cały sklep)')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder('Cały sklep'),
                TextInput::make('amount_gross')
                    ->label('Kwota brutto (zł)')
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->required(),
                Select::make('vat_rate')
                    ->label('Stawka VAT (opcjonalnie)')
                    ->options(collect(VatRate::cases())->mapWithKeys(fn (VatRate $v): array => [$v->value => $v->label()])->all())
                    ->placeholder('Bez podziału VAT (np. ZUS / ryczałt)'),
                DatePicker::make('occurred_on')
                    ->label('Data operacji')
                    ->default(now()->setTimezone($tz)->toDateString())
                    ->required(),
                DatePicker::make('due_on')
                    ->label('Termin płatności (opcjonalnie)'),
                Toggle::make('paid_now')
                    ->label('Już opłacone')
                    ->default(true),
                TextInput::make('description')
                    ->label('Opis (np. numer faktury, rachunek za prąd)')
                    ->required()
                    ->minLength(2)
                    ->maxLength(255),
            ])
            ->action(function (array $data, Action $action) use ($direction, $tz): void {
                Support::run($action, function () use ($data, $direction, $tz): void {
                    $paidNow = (bool) ($data['paid_now'] ?? true);
                    $occurredOn = Carbon::parse((string) $data['occurred_on'], $tz);

                    app(RecordCashflowEntry::class)->handle(
                        Support::user(),
                        Support::shop(),
                        new RecordCashflowEntryData(
                            direction: $direction,
                            category: CashflowCategory::from((string) $data['category']),
                            amountGrossGrosze: (int) round((float) $data['amount_gross'] * 100),
                            description: (string) $data['description'],
                            vatRate: filled($data['vat_rate'] ?? null) ? VatRate::from((string) $data['vat_rate']) : null,
                            locationId: filled($data['location_id'] ?? null) ? (int) $data['location_id'] : null,
                            occurredOn: $occurredOn,
                            dueOn: filled($data['due_on'] ?? null) ? Carbon::parse((string) $data['due_on'], $tz) : null,
                            paidAt: $paidNow ? now() : null,
                        ),
                    );
                });
            })
            ->successNotificationTitle($isExpense ? 'Dodano koszt do zestawienia' : 'Dodano przychód do zestawienia');
    }

    private static function paymentStatus(CashflowEntry $entry): string
    {
        if ($entry->isPaid()) {
            return 'Opłacone';
        }
        if ($entry->due_on === null) {
            return 'Nieopłacone';
        }

        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $today = now()->setTimezone($tz)->toDateString();
        $in7Days = now()->setTimezone($tz)->addDays(7)->toDateString();
        $due = $entry->due_on->toDateString();

        if ($due < $today) {
            return 'Po terminie';
        }
        if ($due <= $in7Days) {
            return 'Termin ≤ 7 dni';
        }

        return 'Nieopłacone';
    }

    public static function getPages(): array
    {
        return ['index' => ListCashflowEntries::route('/')];
    }
}
