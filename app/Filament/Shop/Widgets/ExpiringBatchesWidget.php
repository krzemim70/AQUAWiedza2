<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Widżet pulpitu sklepu: partie z krótką datą ważności (≤30 dni) lub przeterminowane z szybką promocją / odpisem straty. */
class ExpiringBatchesWidget extends TableWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Support::canReadBackoffice();
    }

    public function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $cutoff = now()->setTimezone($tz)->addDays(30)->toDateString();

        return $table
            ->heading('Partie z krótką datą ważności (≤30 dni)')
            ->emptyStateHeading('Brak partii z krótką datą ważności')
            ->query(fn (): Builder => StockBatch::query()
                ->with(['stockItem.offer'])
                ->where('shop_id', Support::shop()->id)
                ->where('remaining_sellable_qty', '>', 0)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $cutoff)
                ->fefo())
            ->columns([
                TextColumn::make('stockItem.name')
                    ->label('Pozycja')
                    ->wrap(),
                TextColumn::make('batch_code')
                    ->label('Partia')
                    ->placeholder('brak danych'),
                TextColumn::make('expires_at')
                    ->label('Ważna do')
                    ->date('d.m.Y')
                    ->badge()
                    ->color(fn (StockBatch $record): string => $record->isExpired() ? 'danger' : 'warning'),
                TextColumn::make('remaining_sellable_qty')
                    ->label('Na sprzedaży')
                    ->formatStateUsing(fn (int $state, StockBatch $record): string => $state.' '.$record->stockItem->unit->label()),
            ])
            ->recordActions([
                Action::make('promo')
                    ->label('Utwórz promocję')
                    ->icon(Heroicon::OutlinedSparkles)
                    ->color('primary')
                    ->visible(fn (StockBatch $record): bool => Support::canWriteBackoffice()
                        && ! $record->isExpired()
                        && $record->stockItem->offer !== null)
                    ->schema(fn (StockBatch $record): array => [
                        TextInput::make('promo_price')
                            ->label('Cena promocyjna (zł)')
                            ->numeric()
                            ->minValue(0.01)
                            ->step(0.01)
                            ->required()
                            ->helperText('Cena regularna: '.Support::money($record->stockItem->offer->price_grosze ?? 0).' · okres odniesienia '.app(Settings::class)->get(SettingKey::ShopPromo)['lookback_days'].' dni.'),
                        DateTimePicker::make('promo_from')
                            ->label('Od')
                            ->default(now())
                            ->required()
                            ->timezone($tz),
                        DateTimePicker::make('promo_to')
                            ->label('Do')
                            ->default($record->expires_at?->endOfDay() ?? now()->addDays(7))
                            ->required()
                            ->after('promo_from')
                            ->timezone($tz),
                    ])
                    ->action(function (StockBatch $record, array $data, Action $action): void {
                        $offer = $record->stockItem->offer;
                        if ($offer === null) {
                            return;
                        }

                        Support::run($action, fn () => app(SetOfferPromotion::class)->handle(
                            Support::user(),
                            $offer,
                            (int) round((float) $data['promo_price'] * 100),
                            Carbon::parse((string) $data['promo_from']),
                            Carbon::parse((string) $data['promo_to']),
                        ));
                    })
                    ->successNotificationTitle('Utworzono promocję dla oferty'),
                Action::make('disposeExpired')
                    ->label('Odpisz przeterminowaną (RW)')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn (StockBatch $record): bool => Support::canWriteBackoffice() && $record->isExpired())
                    ->requiresConfirmation()
                    ->action(fn (StockBatch $record, Action $action) => Support::run(
                        $action,
                        fn () => app(RecordStockLoss::class)->handle(
                            Support::user(),
                            $record->stockItem,
                            new RecordStockLossData(
                                sourcePool: StockLossPool::Sellable,
                                qty: $record->remaining_sellable_qty,
                                reason: StockLossReason::Expired,
                                batchId: $record->id,
                                note: 'Utylizacja przeterminowanej partii',
                            ),
                        ),
                    ))
                    ->successNotificationTitle('Przeniesiono przeterminowaną partię do rejestru strat RW'),
            ]);
    }
}
