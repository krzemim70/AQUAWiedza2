<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\PrepareKsefDeliveryDraft;
use App\Domain\Shops\Actions\ReceiveDeliveryFromKsefXml;
use App\Domain\Shops\Data\ConfirmKsefDeliveryData;
use App\Domain\Shops\Data\ConfirmKsefDeliveryLineData;
use App\Domain\Shops\Data\KsefDeliveryDraft;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Support;
use DateTimeImmutable;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ekran wczytania faktury zakupowej XML KSeF (FA(3)), dopasowania pozycji do kartoteki magazynowej,
 * podglądu zmiany ceny zakupu względem poprzedniej dostawy i zatwierdzenia dokumentu PZ.
 */
class ImportKsefDeliveryPage extends Page
{
    public const TARGET_CREATE_PRIVATE = 'create_private';

    protected static ?string $title = 'Wczytaj fakturę XML (KSeF FA(3))';

    protected static ?string $slug = 'dostawy/wczytaj-xml';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Wczytaj fakturę zakupową XML FA(3), dopasuj pozycje do kartoteki i zatwierdź dostawę PZ.';

    protected string $view = 'filament.shop.pages.import-ksef-delivery';

    public ?int $locationId = null;

    public ?UploadedFile $xmlFile = null;

    public ?string $uploadError = null;

    public ?string $submitError = null;

    public bool $hasDraft = false;

    public string $docNumber = '';

    public string $issuedOn = '';

    public string $dueOn = '';

    public string $ksefRef = '';

    public string $note = '';

    public string $sellerNip = '';

    public string $sellerName = '';

    public ?string $sellerEmail = null;

    public ?string $sellerPhone = null;

    public ?int $matchedSupplierId = null;

    public ?string $matchedSupplierName = null;

    public bool $supplierWillBeCreated = false;

    public bool $updateOfferPrices = true;

    public string $idempotencyKey = '';

    /**
     * @var list<array{
     *     line_number: int,
     *     supplier_item_name: string,
     *     ean: string|null,
     *     sku: string|null,
     *     raw_unit: string,
     *     unit: string,
     *     qty: int,
     *     unit_cost_net_grosze: int,
     *     unit_cost_gross_grosze: int,
     *     discount_grosze: int,
     *     vat_rate: string,
     *     raw_vat_rate: string,
     *     match_source: string,
     *     target: string,
     *     manually_matched: bool,
     *     new_item_name: string,
     *     new_item_ean: string,
     *     new_item_unit: string,
     *     retail_price_zl: string,
     *     expires_at: string,
     *     to_quarantine: bool,
     *     previous_cost_net_grosze: int|null,
     *     current_retail_price_grosze: int|null,
     *     cost_diff_net_grosze: int|null,
     *     cost_diff_percent: float|null,
     * }>
     */
    public array $lines = [];

    public static function canAccess(): bool
    {
        return Support::canWriteBackoffice();
    }

    public function mount(): void
    {
        $shop = Support::shop();
        $this->locationId = $shop->locations()->where('active', true)->orderBy('id')->value('id');
    }

    public function updatedLocationId(): void
    {
        $this->clearDraft();
    }

    public function updated(string $property, mixed $value): void
    {
        if (preg_match('/^lines\.(\d+)\.target$/', $property, $matches) === 1) {
            $index = (int) $matches[1];
            $this->refreshLineMatchComparison($index, is_string($value) ? $value : '');
        }
    }

    public function parseXml(): void
    {
        $this->uploadError = null;
        $this->submitError = null;

        if ($this->locationId === null) {
            $this->uploadError = 'Wybierz czynną placówkę przed wczytaniem pliku XML.';

            return;
        }

        if (! $this->xmlFile instanceof UploadedFile) {
            $this->uploadError = 'Wybierz plik XML faktury KSeF (FA(3)).';

            return;
        }

        $xmlBytes = $this->xmlFile->get();
        if (! is_string($xmlBytes)) {
            $this->uploadError = 'Nie udało się odczytać zawartości przesłanego pliku XML.';

            return;
        }

        try {
            $draft = app(PrepareKsefDeliveryDraft::class)->handle(
                Support::user(),
                Support::shop(),
                $this->locationId,
                $xmlBytes,
            );
        } catch (ValidationException $e) {
            $this->uploadError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->uploadError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->uploadError = $e->getMessage();
            Notification::make()->danger()->title($this->uploadError)->send();

            return;
        }

        $this->loadDraft($draft);
        $this->xmlFile = null;
    }

    public function clearDraft(): void
    {
        $this->hasDraft = false;
        $this->uploadError = null;
        $this->submitError = null;
        $this->docNumber = '';
        $this->issuedOn = '';
        $this->dueOn = '';
        $this->ksefRef = '';
        $this->note = '';
        $this->sellerNip = '';
        $this->sellerName = '';
        $this->sellerEmail = null;
        $this->sellerPhone = null;
        $this->matchedSupplierId = null;
        $this->matchedSupplierName = null;
        $this->supplierWillBeCreated = false;
        $this->idempotencyKey = '';
        $this->lines = [];
    }

    public function confirmDelivery(): void
    {
        $this->submitError = null;

        if (! $this->hasDraft || $this->locationId === null || $this->lines === []) {
            $this->submitError = 'Wczytaj najpierw poprawną fakturę XML.';

            return;
        }

        $confirmLines = [];
        foreach ($this->lines as $row) {
            $target = trim($row['target']);
            if ($target === '') {
                $this->submitError = "Dopasuj pozycję #{$row['line_number']} („{$row['supplier_item_name']}”) do kartoteki albo wybierz utworzenie pozycji prywatnej.";

                return;
            }

            $retailPriceGrosze = null;
            if (trim($row['retail_price_zl']) !== '') {
                $retailPriceGrosze = self::parsePriceGrosze($row['retail_price_zl']);
                if ($retailPriceGrosze === null || $retailPriceGrosze < 1) {
                    $this->submitError = "Podaj poprawną cenę detaliczną brutto dla pozycji #{$row['line_number']} („{$row['supplier_item_name']}”).";

                    return;
                }
            }

            $expiresAt = null;
            $expiresRaw = trim($row['expires_at']);
            if ($expiresRaw !== '') {
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $expiresRaw);
                if ($parsed === false || $parsed->format('Y-m-d') !== $expiresRaw) {
                    $this->submitError = "Podaj poprawną datę ważności (RRRR-MM-DD) dla pozycji #{$row['line_number']}.";

                    return;
                }
                $expiresAt = $parsed;
            }

            $isCreatePrivate = $target === self::TARGET_CREATE_PRIVATE;
            $stockItemId = (! $isCreatePrivate && ctype_digit($target)) ? (int) $target : null;

            if (! $isCreatePrivate && $stockItemId === null) {
                $this->submitError = "Nieprawidłowy wybór pozycji kartoteki w wierszu #{$row['line_number']}.";

                return;
            }

            $confirmLines[] = new ConfirmKsefDeliveryLineData(
                supplierItemName: $row['supplier_item_name'],
                qty: $row['qty'],
                unitCostNetGrosze: $row['unit_cost_net_grosze'],
                unitCostGrossGrosze: $row['unit_cost_gross_grosze'],
                vatRate: VatRate::from($row['vat_rate']),
                stockItemId: $stockItemId,
                createPrivateItem: $isCreatePrivate,
                newItemName: $isCreatePrivate ? (trim($row['new_item_name']) !== '' ? trim($row['new_item_name']) : $row['supplier_item_name']) : null,
                newItemEan: $isCreatePrivate && trim($row['new_item_ean']) !== '' ? trim($row['new_item_ean']) : null,
                newItemSku: $isCreatePrivate ? $row['sku'] : null,
                newItemUnit: StockUnit::tryFrom($row['new_item_unit']) ?? StockUnit::Pcs,
                retailPriceGrosze: $retailPriceGrosze,
                expiresAt: $expiresAt,
                toQuarantine: $row['to_quarantine'],
                saveMapping: $isCreatePrivate || $row['manually_matched'] || $row['match_source'] === 'mapping',
            );
        }

        $dueOn = null;
        if (trim($this->dueOn) !== '') {
            $parsedDue = DateTimeImmutable::createFromFormat('!Y-m-d', trim($this->dueOn));
            if ($parsedDue === false || $parsedDue->format('Y-m-d') !== trim($this->dueOn)) {
                $this->submitError = 'Podaj poprawny termin płatności w formacie RRRR-MM-DD.';

                return;
            }
            $dueOn = $parsedDue;
        }

        try {
            $delivery = app(ReceiveDeliveryFromKsefXml::class)->handle(
                Support::user(),
                Support::shop(),
                new ConfirmKsefDeliveryData(
                    locationId: $this->locationId,
                    docNumber: $this->docNumber,
                    issuedOn: Carbon::parse($this->issuedOn),
                    sellerNip: $this->sellerNip,
                    sellerName: $this->sellerName,
                    lines: $confirmLines,
                    sellerEmail: $this->sellerEmail,
                    sellerPhone: $this->sellerPhone,
                    dueOn: $dueOn,
                    ksefRef: trim($this->ksefRef) !== '' ? trim($this->ksefRef) : null,
                    note: trim($this->note) !== '' ? trim($this->note) : null,
                    updateOfferPrices: $this->updateOfferPrices,
                    idempotencyKey: $this->idempotencyKey !== '' ? $this->idempotencyKey : null,
                ),
            );
        } catch (ValidationException $e) {
            $this->submitError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->submitError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->submitError = $e->getMessage();
            Notification::make()->danger()->title($this->submitError)->send();

            return;
        }

        Notification::make()
            ->success()
            ->title("Przyjęto dostawę PZ {$delivery->doc_number}")
            ->body('Wartość brutto: '.Support::money($delivery->total_gross_grosze))
            ->send();

        $this->redirect(DeliveryResource::getUrl('view', ['record' => $delivery], tenant: Support::shop()));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Support::shop();
        $locations = $shop->locations()->where('active', true)->orderBy('name')->get(['id', 'name']);

        $stockItems = collect();
        if ($this->locationId !== null) {
            $stockItems = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $this->locationId)
                ->where('active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'variant', 'ean', 'internal_ean13', 'last_cost_net_grosze', 'retail_price_grosze']);
        }

        /** @var array<string, mixed> $importLimits */
        $importLimits = app(Settings::class)->get(SettingKey::ShopCsvImport) + SettingKey::ShopCsvImport->default();

        $matchedCount = 0;
        $privateCount = 0;
        $unmatchedCount = 0;
        $totalNet = 0;
        $totalGross = 0;

        foreach ($this->lines as $row) {
            $totalNet += $row['qty'] * $row['unit_cost_net_grosze'];
            $totalGross += $row['qty'] * $row['unit_cost_gross_grosze'];

            if ($row['target'] === self::TARGET_CREATE_PRIVATE) {
                $privateCount++;
            } elseif ($row['target'] !== '') {
                $matchedCount++;
            } else {
                $unmatchedCount++;
            }
        }

        return [
            'shop' => $shop,
            'locations' => $locations,
            'stockItems' => $stockItems,
            'units' => StockUnit::cases(),
            'deliveriesUrl' => DeliveryResource::getUrl('index', tenant: $shop),
            'maxBytes' => (int) $importLimits['max_bytes'],
            'matchedCount' => $matchedCount,
            'privateCount' => $privateCount,
            'unmatchedCount' => $unmatchedCount,
            'totalNetGrosze' => $totalNet,
            'totalGrossGrosze' => $totalGross,
        ];
    }

    private function loadDraft(KsefDeliveryDraft $draft): void
    {
        $invoice = $draft->invoice;

        $this->docNumber = $invoice->docNumber;
        $this->issuedOn = $invoice->issuedOn;
        $this->dueOn = $invoice->dueOn ?? '';
        $this->ksefRef = $invoice->ksefRef ?? '';
        $this->note = '';
        $this->sellerNip = $invoice->sellerNip;
        $this->sellerName = $invoice->sellerName;
        $this->sellerEmail = $invoice->sellerEmail;
        $this->sellerPhone = $invoice->sellerPhone;
        $this->matchedSupplierId = $draft->matchedSupplierId;
        $this->matchedSupplierName = $draft->matchedSupplierName;
        $this->supplierWillBeCreated = $draft->supplierWillBeCreated;
        $this->idempotencyKey = (string) Str::uuid();
        $this->hasDraft = true;

        $rows = [];
        foreach ($draft->lines as $line) {
            $source = $line->source;
            $rows[] = [
                'line_number' => $source->lineNumber,
                'supplier_item_name' => $source->name,
                'ean' => $source->ean,
                'sku' => $source->sku,
                'raw_unit' => $source->rawUnit,
                'unit' => $source->unit->value,
                'qty' => $source->qty,
                'unit_cost_net_grosze' => $source->unitCostNetGrosze,
                'unit_cost_gross_grosze' => $source->unitCostGrossGrosze,
                'discount_grosze' => $source->discountGrosze,
                'vat_rate' => $source->vatRate->value,
                'raw_vat_rate' => $source->rawVatRate,
                'match_source' => $line->matchSource,
                'target' => $line->matchedStockItemId !== null ? (string) $line->matchedStockItemId : '',
                'manually_matched' => false,
                'new_item_name' => $source->name,
                'new_item_ean' => $source->ean ?? '',
                'new_item_unit' => $source->unit->value,
                'retail_price_zl' => '',
                'expires_at' => '',
                'to_quarantine' => false,
                'previous_cost_net_grosze' => $line->previousCostNetGrosze,
                'current_retail_price_grosze' => $line->currentRetailPriceGrosze,
                'cost_diff_net_grosze' => $line->costDiffNetGrosze,
                'cost_diff_percent' => $line->costDiffPercent,
            ];
        }

        $this->lines = $rows;
    }

    private function refreshLineMatchComparison(int $index, string $target): void
    {
        if (! isset($this->lines[$index])) {
            return;
        }

        $target = trim($target);

        if ($target === '') {
            $this->lines[$index]['match_source'] = 'unmatched';
            $this->lines[$index]['manually_matched'] = false;
            $this->lines[$index]['previous_cost_net_grosze'] = null;
            $this->lines[$index]['current_retail_price_grosze'] = null;
            $this->lines[$index]['cost_diff_net_grosze'] = null;
            $this->lines[$index]['cost_diff_percent'] = null;

            return;
        }

        if ($target === self::TARGET_CREATE_PRIVATE) {
            $this->lines[$index]['match_source'] = 'create_private';
            $this->lines[$index]['manually_matched'] = true;
            $this->lines[$index]['previous_cost_net_grosze'] = null;
            $this->lines[$index]['current_retail_price_grosze'] = null;
            $this->lines[$index]['cost_diff_net_grosze'] = null;
            $this->lines[$index]['cost_diff_percent'] = null;

            return;
        }

        if (! ctype_digit($target) || $this->locationId === null) {
            return;
        }

        $item = StockItem::query()
            ->where('shop_id', Support::shop()->id)
            ->where('location_id', $this->locationId)
            ->where('active', true)
            ->find((int) $target);

        if ($item === null) {
            return;
        }

        $diff = KsefDeliveryDraft::costDiff($item->last_cost_net_grosze, $this->lines[$index]['unit_cost_net_grosze']);

        $this->lines[$index]['match_source'] = 'manual';
        $this->lines[$index]['manually_matched'] = true;
        $this->lines[$index]['previous_cost_net_grosze'] = $item->last_cost_net_grosze;
        $this->lines[$index]['current_retail_price_grosze'] = $item->retail_price_grosze;
        $this->lines[$index]['cost_diff_net_grosze'] = $diff['diff_grosze'];
        $this->lines[$index]['cost_diff_percent'] = $diff['diff_percent'];
    }

    private static function parsePriceGrosze(string $raw): ?int
    {
        $normalized = str_replace([' ', ','], ['', '.'], trim($raw));
        if ($normalized === '' || ! is_numeric($normalized)) {
            return null;
        }

        return (int) round((float) $normalized * 100);
    }
}
