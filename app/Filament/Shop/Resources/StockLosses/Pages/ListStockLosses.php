<?php

namespace App\Filament\Shop\Resources\StockLosses\Pages;

use App\Domain\Shops\Actions\GenerateLossProtocol;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Data\GenerateLossProtocolData;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Filament\Shop\Resources\StockLosses\StockLossResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListStockLosses extends ListRecords
{
    protected static string $resource = StockLossResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;
        $base = StockLoss::query()->where('shop_id', $shopId);

        $total = (clone $base)->count();
        $withoutProtocol = (clone $base)->whereNull('protocol_no')->count();
        $withProtocol = (clone $base)->whereNotNull('protocol_no')->count();
        $quarantine = (clone $base)->where('source_pool', StockLossPool::Quarantine->value)->count();
        $fromOrders = (clone $base)->where('source_pool', StockLossPool::Reserved->value)->count();

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'without_protocol' => Tab::make('Bez protokołu RW')
                ->badge($withoutProtocol)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('protocol_no')),
            'with_protocol' => Tab::make('Z protokołem RW')
                ->badge($withProtocol)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('protocol_no')),
            'quarantine' => Tab::make('Z kwarantanny')
                ->badge($quarantine)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('source_pool', StockLossPool::Quarantine->value)),
            'from_orders' => Tab::make('Z zamówień')
                ->badge($fromOrders)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('source_pool', StockLossPool::Reserved->value)),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('record')
                ->label('Zgłoś stratę (RW)')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('danger')
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema([
                    Select::make('stock_item_id')
                        ->label('Pozycja magazynowa')
                        ->options(fn (): array => StockItem::query()
                            ->where('shop_id', Support::shop()->id)
                            ->where(function (Builder $q): void {
                                $q->where('sellable_qty', '>', 0)->orWhere('quarantine_qty', '>', 0);
                            })
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (StockItem $i): array => [
                                $i->id => $i->name." (sprzedaż: {$i->sellable_qty}, kw.: {$i->quarantine_qty})",
                            ])
                            ->all())
                        ->searchable()
                        ->required(),
                    Select::make('source_pool')
                        ->label('Pula')
                        ->options([
                            StockLossPool::Sellable->value => StockLossPool::Sellable->label(),
                            StockLossPool::Quarantine->value => StockLossPool::Quarantine->label(),
                        ])
                        ->default(StockLossPool::Sellable->value)
                        ->required(),
                    TextInput::make('qty')
                        ->label('Ilość straty')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->default(1)
                        ->required(),
                    Select::make('reason_code')
                        ->label('Powód straty')
                        ->options(collect(StockLossReason::cases())->mapWithKeys(fn (StockLossReason $r): array => [$r->value => $r->label()])->all())
                        ->required(),
                    Textarea::make('note')
                        ->label('Opis (obowiązkowy dla „Inna przyczyna”)')
                        ->maxLength(255),
                    Textarea::make('disposal_note')
                        ->label('Sposób utylizacji (opcjonalnie)')
                        ->maxLength(255),
                ])
                ->action(function (array $data, Action $action): void {
                    $item = StockItem::where('shop_id', Support::shop()->id)->findOrFail((int) $data['stock_item_id']);
                    Support::run($action, fn () => app(RecordStockLoss::class)->handle(
                        Support::user(),
                        $item,
                        new RecordStockLossData(
                            sourcePool: StockLossPool::from((string) $data['source_pool']),
                            qty: (int) $data['qty'],
                            reason: StockLossReason::from((string) $data['reason_code']),
                            note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                            disposalNote: filled($data['disposal_note'] ?? null) ? (string) $data['disposal_note'] : null,
                        ),
                    ));
                })
                ->successNotificationTitle('Zarejestrowano stratę magazynową'),

            Action::make('generateProtocol')
                ->label('Generuj protokół RW')
                ->icon(Heroicon::OutlinedDocumentCheck)
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema([
                    Select::make('location_id')
                        ->label('Placówka (obejmie nieujęte dotąd wpisy strat)')
                        ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all())
                        ->default(fn (): ?int => Support::shop()->locations()->orderBy('id')->value('id'))
                        ->required(),
                    Textarea::make('disposal_note')
                        ->label('Uwagi o utylizacji (opcjonalnie)')
                        ->maxLength(255),
                ])
                ->action(function (array $data, Action $action): void {
                    Support::run($action, function () use ($data): void {
                        $protocol = app(GenerateLossProtocol::class)->handle(
                            Support::user(),
                            Support::shop(),
                            new GenerateLossProtocolData(
                                locationId: (int) $data['location_id'],
                                disposalNote: filled($data['disposal_note'] ?? null) ? (string) $data['disposal_note'] : null,
                            ),
                        );

                        Notification::make()
                            ->success()
                            ->title("Wygenerowano protokół {$protocol->protocolNo}")
                            ->body('Pozycji: '.count($protocol->lines).' · koszt netto: '.Support::money($protocol->totalCostNetGrosze))
                            ->send();
                    });
                })
                ->successNotificationTitle('Wygenerowano protokół strat RW'),
        ];
    }
}
