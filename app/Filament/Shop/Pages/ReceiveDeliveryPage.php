<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\ResolveBarcodeScan;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\StockItemSummary;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Support;
use DateTimeImmutable;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ekran przyjęcia dostawy (PZ) z obsługą czytnika USB oraz skanera kodów kreskowych aparatem (ten sam moduł JS co w spisie).
 */
class ReceiveDeliveryPage extends Page
{
    protected static ?string $title = 'Przyjmij dostawę (PZ) ze skanerem';

    protected static ?string $slug = 'dostawy/przyjmij';

    protected static bool $shouldRegisterNavigation = false;

    /** @var string|array<string> */
    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Zeskanuj kody EAN lub etykiety 29… pozycji z dostawy, uzupełnij ceny zakupu i zatwierdź dokument PZ.';

    protected string $view = 'filament.shop.pages.receive-delivery';

    public ?int $locationId = null;

    public ?int $supplierId = null;

    public string $docNumber = '';

    public string $issuedOn = '';

    public string $dueOn = '';

    public string $ksefRef = '';

    public string $note = '';

    public string $idempotencyKey = '';

    public string $barcodeInput = '';

    public ?int $selectedStockItemId = null;

    /**
     * @var array<int, array{
     *     stock_item_id: int,
     *     name: string,
     *     variant: string,
     *     unit_label: string,
     *     qty: int,
     *     unit_cost_net_zl: string,
     *     vat_rate: string,
     *     retail_price_zl: string,
     *     update_offer_price: bool,
     *     expires_at: string,
     *     to_quarantine: bool,
     *     batch_code: string,
     * }>
     */
    public array $lines = [];

    /** @var list<array{id: int, name: string, variant: string, ean: string|null, internal_ean13: string|null, sellable_qty: int}> */
    public array $ambiguousMatches = [];

    public ?string $scanMessage = null;

    public ?string $scanError = null;

    public ?string $submitError = null;

    public static function canAccess(): bool
    {
        return Support::canWriteBackoffice();
    }

    public function mount(): void
    {
        $shop = Support::shop();
        $this->locationId = $shop->locations()->where('active', true)->orderBy('id')->value('id')
            ?? $shop->locations()->orderBy('id')->value('id');
        $this->issuedOn = now()->setTimezone((string) config('app.display_timezone', 'Europe/Warsaw'))->toDateString();
        $this->idempotencyKey = (string) Str::uuid();
    }

    public function updatedLocationId(): void
    {
        $this->lines = [];
        $this->ambiguousMatches = [];
        $this->scanMessage = null;
        $this->scanError = null;
        $this->submitError = null;
        $this->selectedStockItemId = null;
    }

    public function scanBarcode(): void
    {
        $this->scanError = null;
        $this->scanMessage = null;
        $this->submitError = null;
        $this->ambiguousMatches = [];

        $result = app(ResolveBarcodeScan::class)->handle(
            Support::user(),
            Support::shop(),
            $this->barcodeInput,
            $this->locationId,
        );

        $this->barcodeInput = '';

        if (! $result->found) {
            $this->scanError = $result->message ?? 'Nie znaleziono pozycji w kartotece.';

            return;
        }

        if ($result->kind === 'order') {
            $this->scanError = 'Zeskanowany kod należy do zamówienia klienta — zeskanuj kod towaru (EAN lub 29…).';

            return;
        }

        if ($result->locationMismatch) {
            $this->scanError = $result->message ?? 'Pozycja należy do innej placówki.';

            return;
        }

        if (count($result->stockItemMatches) > 1) {
            $this->ambiguousMatches = array_map(static fn (StockItemSummary $summary): array => [
                'id' => $summary->id,
                'name' => $summary->name,
                'variant' => $summary->variant,
                'ean' => $summary->ean,
                'internal_ean13' => $summary->internalEan13,
                'sellable_qty' => $summary->sellableQty,
            ], $result->stockItemMatches);

            return;
        }

        if ($result->stockItem !== null) {
            $this->addStockItem($result->stockItem->id);
        }
    }

    public function addSelectedItem(): void
    {
        if ($this->selectedStockItemId === null) {
            return;
        }

        $this->addStockItem($this->selectedStockItemId);
        $this->selectedStockItemId = null;
    }

    public function addStockItem(int $stockItemId): void
    {
        $this->scanError = null;
        $this->submitError = null;
        $this->ambiguousMatches = [];

        if ($this->locationId === null) {
            $this->scanError = 'Wybierz czynną placówkę przed dodaniem pozycji.';

            return;
        }

        $item = StockItem::query()
            ->where('shop_id', Support::shop()->id)
            ->where('location_id', $this->locationId)
            ->where('active', true)
            ->find($stockItemId);

        if ($item === null) {
            $this->scanError = 'Wybrana pozycja nie jest aktywna w tej placówce.';

            return;
        }

        if (isset($this->lines[$item->id])) {
            $this->lines[$item->id]['qty']++;
            $this->scanMessage = "Zwiększono ilość: {$item->name} (razem {$this->lines[$item->id]['qty']} {$item->unit->label()}).";

            return;
        }

        $defaultCost = $item->last_cost_net_grosze !== null
            ? number_format($item->last_cost_net_grosze / 100, 2, ',', '')
            : '0,00';

        $this->lines[$item->id] = [
            'stock_item_id' => $item->id,
            'name' => $item->name,
            'variant' => $item->variant,
            'unit_label' => $item->unit->label(),
            'qty' => 1,
            'unit_cost_net_zl' => $defaultCost,
            'vat_rate' => $item->vat_rate->value,
            'retail_price_zl' => '',
            'update_offer_price' => true,
            'expires_at' => '',
            'to_quarantine' => false,
            'batch_code' => '',
        ];

        $this->scanMessage = "Dodano do dostawy: {$item->name}.";
    }

    public function removeLine(int $stockItemId): void
    {
        unset($this->lines[$stockItemId]);
    }

    public function submitDelivery(): void
    {
        $this->submitError = null;

        if ($this->locationId === null) {
            $this->submitError = 'Wybierz placówkę przyjęcia dostawy.';

            return;
        }

        if (trim($this->docNumber) === '') {
            $this->submitError = 'Podaj numer dokumentu lub faktury dostawy.';

            return;
        }

        if ($this->lines === []) {
            $this->submitError = 'Dodaj co najmniej jedną pozycję do dostawy.';

            return;
        }

        $deliveryLines = [];
        foreach ($this->lines as $row) {
            $qty = (int) $row['qty'];
            if ($qty < 1) {
                $this->submitError = "Podaj poprawną ilość dla pozycji „{$row['name']}”.";

                return;
            }

            $costNetGrosze = self::parsePriceGrosze($row['unit_cost_net_zl']);
            if ($costNetGrosze === null || $costNetGrosze < 0) {
                $this->submitError = "Podaj poprawną cenę zakupu netto dla pozycji „{$row['name']}”.";

                return;
            }

            $retailPriceGrosze = null;
            if (trim($row['retail_price_zl']) !== '') {
                $retailPriceGrosze = self::parsePriceGrosze($row['retail_price_zl']);
                if ($retailPriceGrosze === null || $retailPriceGrosze < 1) {
                    $this->submitError = "Podaj poprawną cenę detaliczną brutto dla pozycji „{$row['name']}”.";

                    return;
                }
            }

            $expiresAt = null;
            $expiresRaw = trim($row['expires_at']);
            if ($expiresRaw !== '') {
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $expiresRaw);
                if ($parsed === false || $parsed->format('Y-m-d') !== $expiresRaw) {
                    $this->submitError = "Podaj poprawną datę ważności (RRRR-MM-DD) dla pozycji „{$row['name']}”.";

                    return;
                }
                $expiresAt = $parsed;
            }

            $deliveryLines[] = new DeliveryLineData(
                stockItemId: (int) $row['stock_item_id'],
                qty: $qty,
                unitCostNetGrosze: $costNetGrosze,
                vatRate: VatRate::tryFrom($row['vat_rate']),
                expiresAt: $expiresAt,
                toQuarantine: (bool) $row['to_quarantine'],
                batchCode: trim($row['batch_code']) !== '' ? trim($row['batch_code']) : null,
                retailPriceGrosze: $retailPriceGrosze,
                updateOfferPrice: (bool) $row['update_offer_price'],
            );
        }

        $dueOn = null;
        if (trim($this->dueOn) !== '') {
            $parsedDue = DateTimeImmutable::createFromFormat('!Y-m-d', trim($this->dueOn));
            if ($parsedDue === false || $parsedDue->format('Y-m-d') !== trim($this->dueOn)) {
                $this->submitError = 'Podaj poprawny termin płatności (RRRR-MM-DD).';

                return;
            }
            $dueOn = $parsedDue;
        }

        try {
            $delivery = app(ReceiveDelivery::class)->handle(
                Support::user(),
                Support::shop(),
                new DeliveryData(
                    locationId: $this->locationId,
                    docNumber: trim($this->docNumber),
                    issuedOn: Carbon::parse($this->issuedOn !== '' ? $this->issuedOn : now()->toDateString()),
                    lines: $deliveryLines,
                    supplierId: $this->supplierId,
                    dueOn: $dueOn,
                    ksefRef: trim($this->ksefRef) !== '' ? trim($this->ksefRef) : null,
                    note: trim($this->note) !== '' ? trim($this->note) : null,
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
        $suppliers = $shop->suppliers()->where('active', true)->orderBy('name')->get(['id', 'name']);

        $stockItems = collect();
        if ($this->locationId !== null) {
            $stockItems = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $this->locationId)
                ->where('active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'variant', 'ean', 'internal_ean13']);
        }

        return [
            'locations' => $locations,
            'suppliers' => $suppliers,
            'stockItems' => $stockItems,
            'vatRates' => VatRate::cases(),
            'deliveriesUrl' => DeliveryResource::getUrl('index', tenant: $shop),
        ];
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
