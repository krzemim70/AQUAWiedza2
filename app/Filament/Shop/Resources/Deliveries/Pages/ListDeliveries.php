<?php

namespace App\Filament\Shop\Resources\Deliveries\Pages;

use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\ReceiveDeliveryFromCsv;
use App\Domain\Shops\Data\DeliveryCsvImportData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Pages\ImportKsefDeliveryPage;
use App\Filament\Shop\Pages\ReceiveDeliveryPage;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ListDeliveries extends ListRecords
{
    protected static string $resource = DeliveryResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $cutoff = now()->setTimezone($tz)->addDays(7)->toDateString();

        $base = Delivery::query()->where('shop_id', $shopId);
        $total = (clone $base)->count();
        $unpaid = (clone $base)->whereNull('paid_at')->count();
        $dueSoon = (clone $base)->whereNull('paid_at')->whereNotNull('due_on')->where('due_on', '<=', $cutoff)->count();
        $csvCount = (clone $base)->where('source', DeliverySource::Csv->value)->count();
        $ksefCount = (clone $base)->where('source', DeliverySource::KsefXml->value)->count();

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'unpaid' => Tab::make('Nieopłacone')
                ->badge($unpaid)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('paid_at')),
            'due_soon' => Tab::make('Termin ≤ 7 dni')
                ->badge($dueSoon)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereNull('paid_at')
                    ->whereNotNull('due_on')
                    ->where('due_on', '<=', $cutoff)),
            'csv' => Tab::make('Z importu CSV')
                ->badge($csvCount)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('source', DeliverySource::Csv->value)),
            'ksef_xml' => Tab::make('Z faktury KSeF XML')
                ->badge($ksefCount)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('source', DeliverySource::KsefXml->value)),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('receiveWithScanner')
                ->label('Przyjmij ze skanerem')
                ->icon(Heroicon::OutlinedQrCode)
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->url(fn (): string => ReceiveDeliveryPage::getUrl(tenant: Support::shop())),

            Action::make('receive')
                ->label('Przyjmij dostawę (PZ)')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema([
                    Select::make('location_id')
                        ->label('Placówka')
                        ->options(fn (): array => Support::shop()->locations()->where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->default(fn (): ?int => Support::shop()->locations()->where('active', true)->orderBy('id')->value('id'))
                        ->required(),
                    Select::make('supplier_id')
                        ->label('Dostawca (opcjonalnie)')
                        ->options(fn (): array => Support::shop()->suppliers()->where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable(),
                    TextInput::make('doc_number')
                        ->label('Numer dokumentu / faktury')
                        ->required()
                        ->maxLength(80),
                    DatePicker::make('issued_on')
                        ->label('Data wystawienia')
                        ->default(now()->toDateString())
                        ->required(),
                    DatePicker::make('due_on')
                        ->label('Termin płatności (puste = wg dostawcy)'),
                    TextInput::make('ksef_ref')
                        ->label('Numer KSeF (opcjonalnie)')
                        ->maxLength(80),
                    Textarea::make('note')
                        ->label('Uwagi')
                        ->maxLength(255),
                    Repeater::make('lines')
                        ->label('Pozycje dostawy')
                        ->minItems(1)
                        ->schema([
                            Select::make('stock_item_id')
                                ->label('Pozycja kartoteki')
                                ->options(fn (): array => StockItem::query()
                                    ->where('shop_id', Support::shop()->id)
                                    ->where('active', true)
                                    ->orderBy('name')
                                    ->get()
                                    ->mapWithKeys(fn (StockItem $i): array => [
                                        $i->id => $i->name.($i->variant !== '' ? " ({$i->variant})" : ''),
                                    ])
                                    ->all())
                                ->searchable()
                                ->required(),
                            TextInput::make('qty')
                                ->label('Ilość')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->required(),
                            TextInput::make('unit_cost_net')
                                ->label('Cena zakupu netto (zł)')
                                ->numeric()
                                ->minValue(0)
                                ->step(0.01)
                                ->required(),
                            Select::make('vat_rate')
                                ->label('VAT')
                                ->options(collect(VatRate::cases())->mapWithKeys(fn (VatRate $v): array => [$v->value => $v->label()])->all())
                                ->placeholder('Domyślny z pozycji'),
                            TextInput::make('retail_price')
                                ->label('Nowa cena det. brutto (zł, opcjonalnie)')
                                ->numeric()
                                ->minValue(0.01)
                                ->step(0.01),
                            Toggle::make('update_offer_price')
                                ->label('Aktualizuj cenę powiązanej oferty')
                                ->default(true),
                            DatePicker::make('expires_at')
                                ->label('Data ważności'),
                            Toggle::make('to_quarantine')
                                ->label('Przyjmij na kwarantannę')
                                ->default(false),
                            TextInput::make('batch_code')
                                ->label('Nr partii')
                                ->maxLength(64),
                            TextInput::make('origin_doc_ref')
                                ->label('Dokument pochodzenia / CITES / PLW')
                                ->maxLength(120),
                        ])
                        ->columns(['default' => 1, 'sm' => 2]),
                ])
                ->action(function (array $data, Action $action): void {
                    $lines = [];
                    $rawLines = is_array($data['lines'] ?? null) ? $data['lines'] : [];
                    foreach ($rawLines as $line) {
                        if (! is_array($line)) {
                            continue;
                        }
                        $lines[] = new DeliveryLineData(
                            stockItemId: (int) $line['stock_item_id'],
                            qty: (int) $line['qty'],
                            unitCostNetGrosze: (int) round((float) $line['unit_cost_net'] * 100),
                            vatRate: filled($line['vat_rate'] ?? null) ? VatRate::from((string) $line['vat_rate']) : null,
                            expiresAt: filled($line['expires_at'] ?? null) ? Carbon::parse((string) $line['expires_at']) : null,
                            toQuarantine: (bool) ($line['to_quarantine'] ?? false),
                            batchCode: filled($line['batch_code'] ?? null) ? (string) $line['batch_code'] : null,
                            originDocRef: filled($line['origin_doc_ref'] ?? null) ? (string) $line['origin_doc_ref'] : null,
                            retailPriceGrosze: filled($line['retail_price'] ?? null) ? (int) round((float) $line['retail_price'] * 100) : null,
                            updateOfferPrice: (bool) ($line['update_offer_price'] ?? true),
                        );
                    }

                    Support::run($action, fn () => app(ReceiveDelivery::class)->handle(
                        Support::user(),
                        Support::shop(),
                        new DeliveryData(
                            locationId: (int) $data['location_id'],
                            docNumber: (string) $data['doc_number'],
                            issuedOn: Carbon::parse((string) $data['issued_on']),
                            lines: $lines,
                            supplierId: filled($data['supplier_id'] ?? null) ? (int) $data['supplier_id'] : null,
                            dueOn: filled($data['due_on'] ?? null) ? Carbon::parse((string) $data['due_on']) : null,
                            ksefRef: filled($data['ksef_ref'] ?? null) ? (string) $data['ksef_ref'] : null,
                            note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                        ),
                    ));
                })
                ->successNotificationTitle('Przyjęto dostawę PZ'),

            Action::make('importCsv')
                ->label('Import dostawy CSV')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema([
                    Select::make('location_id')
                        ->label('Placówka')
                        ->options(fn (): array => Support::shop()->locations()->where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->default(fn (): ?int => Support::shop()->locations()->where('active', true)->orderBy('id')->value('id'))
                        ->required(),
                    Select::make('supplier_id')
                        ->label('Dostawca (opcjonalnie)')
                        ->options(fn (): array => Support::shop()->suppliers()->where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable(),
                    TextInput::make('doc_number')
                        ->label('Numer dokumentu / faktury')
                        ->required()
                        ->maxLength(80),
                    DatePicker::make('issued_on')
                        ->label('Data wystawienia')
                        ->default(now()->toDateString())
                        ->required(),
                    DatePicker::make('due_on')
                        ->label('Termin płatności'),
                    FileUpload::make('csv_file')
                        ->label('Plik CSV dostawy (UTF-8 lub Windows-1250)')
                        ->storeFiles(false)
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', '.csv'])
                        ->required(),
                    Toggle::make('auto_create_stock_items')
                        ->label('Automatycznie utwórz brakujące pozycje w kartotece')
                        ->default(true),
                    Toggle::make('update_offer_prices')
                        ->label('Aktualizuj ceny regularne powiązanych ofert')
                        ->default(true),
                    Textarea::make('note')
                        ->label('Uwagi')
                        ->maxLength(255),
                ])
                ->action(function (array $data, Action $action): void {
                    Support::run($action, function () use ($data): void {
                        $csvBytes = $this->readUploadedCsvBytes($data['csv_file'] ?? null);

                        app(ReceiveDeliveryFromCsv::class)->handle(
                            Support::user(),
                            Support::shop(),
                            new DeliveryCsvImportData(
                                locationId: (int) $data['location_id'],
                                docNumber: (string) $data['doc_number'],
                                issuedOn: Carbon::parse((string) $data['issued_on']),
                                csvBytes: $csvBytes,
                                supplierId: filled($data['supplier_id'] ?? null) ? (int) $data['supplier_id'] : null,
                                dueOn: filled($data['due_on'] ?? null) ? Carbon::parse((string) $data['due_on']) : null,
                                note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                                autoCreateStockItems: (bool) ($data['auto_create_stock_items'] ?? true),
                                updateOfferPrices: (bool) ($data['update_offer_prices'] ?? true),
                            ),
                        );
                    });
                })
                ->successNotificationTitle('Zaimportowano dostawę CSV'),

            Action::make('importKsefXml')
                ->label('Wczytaj fakturę XML')
                ->icon(Heroicon::OutlinedDocumentArrowUp)
                ->color('gray')
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->url(fn (): string => ImportKsefDeliveryPage::getUrl(tenant: Support::shop())),

            Action::make('templateCsv')
                ->label('Wzór CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.delivery-csv-template', Support::shop())),
        ];
    }

    private function readUploadedCsvBytes(mixed $file): string
    {
        if ($file instanceof UploadedFile) {
            return (string) $file->get();
        }

        if (is_string($file) && $file !== '' && Storage::exists($file)) {
            return (string) Storage::get($file);
        }

        throw ValidationException::withMessages([
            'csv_file' => 'Nie udało się odczytać wgranego pliku CSV.',
        ]);
    }
}
