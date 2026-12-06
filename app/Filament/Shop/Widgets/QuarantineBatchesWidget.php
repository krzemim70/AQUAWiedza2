<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Actions\ReleaseFromQuarantine;
use App\Domain\Shops\Data\ReleaseFromQuarantineData;
use App\Domain\Shops\Models\StockBatch;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Widżet pulpitu sklepu: partie zwierząt lub roślin oczekujące w kwarantannie z akcją zwolnienia na sprzedaż. */
class QuarantineBatchesWidget extends TableWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Support::canReadBackoffice();
    }

    public function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');

        return $table
            ->heading('Zwierzęta i rośliny w kwarantannie')
            ->emptyStateHeading('Brak partii w kwarantannie')
            ->query(fn (): Builder => StockBatch::query()
                ->with('stockItem')
                ->where('shop_id', Support::shop()->id)
                ->where('remaining_quarantine_qty', '>', 0)
                ->fefo())
            ->columns([
                TextColumn::make('stockItem.name')
                    ->label('Pozycja')
                    ->wrap(),
                TextColumn::make('batch_code')
                    ->label('Partia')
                    ->placeholder('brak danych'),
                TextColumn::make('origin_doc_ref')
                    ->label('Dokument CITES / PLW')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('received_at')
                    ->label('Przyjęto')
                    ->date('d.m.Y')
                    ->timezone($tz)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('remaining_quarantine_qty')
                    ->label('W kwarantannie')
                    ->badge()
                    ->color('warning'),
            ])
            ->recordActions([
                Action::make('release')
                    ->label('Zwolnij z kwarantanny')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (): bool => Support::canWriteBackoffice())
                    ->fillForm(fn (StockBatch $record): array => ['qty' => $record->remaining_quarantine_qty])
                    ->schema(fn (StockBatch $record): array => [
                        TextInput::make('qty')
                            ->label('Ilość do zwolnienia')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue($record->remaining_quarantine_qty)
                            ->required(),
                        Textarea::make('note')
                            ->label('Notatka')
                            ->maxLength(255),
                    ])
                    ->action(fn (StockBatch $record, array $data, Action $action) => Support::run(
                        $action,
                        fn () => app(ReleaseFromQuarantine::class)->handle(
                            Support::user(),
                            $record->stockItem,
                            new ReleaseFromQuarantineData(
                                qty: (int) $data['qty'],
                                batchId: $record->id,
                                note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                            ),
                        ),
                    ))
                    ->successNotificationTitle('Zwolniono partię z kwarantanny'),
            ]);
    }
}
