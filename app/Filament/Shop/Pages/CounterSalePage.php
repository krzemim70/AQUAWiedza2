<?php

namespace App\Filament\Shop\Pages;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Actions\RecordCounterSale;
use App\Domain\Shops\Actions\ResolveBarcodeScan;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Models\CounterSalePaymentMethod;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Resources\CounterSales\CounterSaleResource;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Ekran „Sprzedaż z lady” ze skanerem kodów EAN (rozpoznaje zamówienia 20..28 vs kody towarów 29... / EAN),
 * szybkimi kafelkami dla żywych zwierząt i roślin oraz podsumowaniem stawek PTU do wbicia na kasę fiskalną.
 */
class CounterSalePage extends Page
{
    protected static ?string $title = 'Sprzedaż z lady';

    protected static ?string $slug = 'sprzedaz-z-lady';

    protected static string|UnitEnum|null $navigationGroup = 'Sprzedaż';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static ?int $navigationSort = 2;

    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Skaner kodów EAN, szybki wybór fauny/flory i podsumowanie stawek PTU na kasę fiskalną.';

    protected string $view = 'filament.shop.pages.counter-sale';

    public ?int $locationId = null;

    public string $barcodeInput = '';

    public string $searchQuery = '';

    public string $paymentMethod = 'cash';

    public string $idempotencyKey = '';

    /** @var array<int, array{stock_item_id: int, name: string, variant: string, unit_label: string, vat_rate: string, vat_label: string, qty: int, max_qty: int, price_zl: string}> */
    public array $cart = [];

    /** @var array{id: int, ean13: string|null, state_label: string, total_grosze: int, location_mismatch: bool, view_url: string}|null */
    public ?array $scannedOrder = null;

    /** @var list<array{id: int, name: string, variant: string, sellable_qty: int, price_grosze: int, ean: string|null, internal_ean13: string|null}> */
    public array $ambiguousMatches = [];

    public ?string $scanError = null;

    public ?string $submitError = null;

    public ?int $lastSaleId = null;

    public ?string $lastSaleNo = null;

    public static function canAccess(): bool
    {
        return Support::canReadBackoffice();
    }

    public function mount(): void
    {
        $shop = Support::shop();
        $this->locationId = $shop->locations()->where('active', true)->orderBy('id')->value('id')
            ?? $shop->locations()->orderBy('id')->value('id');
        $this->idempotencyKey = (string) Str::uuid();
    }

    public function updatedLocationId(): void
    {
        $this->cart = [];
        $this->scannedOrder = null;
        $this->ambiguousMatches = [];
        $this->scanError = null;
        $this->submitError = null;
    }

    public function scanBarcode(): void
    {
        $this->scanError = null;
        $this->submitError = null;
        $this->scannedOrder = null;
        $this->ambiguousMatches = [];

        $result = app(ResolveBarcodeScan::class)->handle(
            Support::user(),
            Support::shop(),
            $this->barcodeInput,
            $this->locationId,
        );

        $this->barcodeInput = '';

        if (! $result->found) {
            $this->scanError = $result->message ?? 'Nie znaleziono pozycji ani zamówienia.';

            return;
        }

        if ($result->kind === 'order' && $result->orderId !== null) {
            $this->scannedOrder = [
                'id' => $result->orderId,
                'ean13' => $result->orderEan13,
                'state_label' => $result->orderState?->label() ?? 'brak danych',
                'total_grosze' => (int) $result->orderTotalGrosze,
                'location_mismatch' => $result->locationMismatch,
                'view_url' => OrderResource::getUrl('view', ['record' => $result->orderId]),
            ];

            return;
        }

        if ($result->locationMismatch) {
            $this->scanError = $result->message ?? 'Pozycja należy do innej placówki.';

            return;
        }

        if (count($result->stockItemMatches) > 1) {
            $this->ambiguousMatches = array_map(static fn ($summary): array => [
                'id' => $summary->id,
                'name' => $summary->name,
                'variant' => $summary->variant,
                'sellable_qty' => $summary->sellableQty,
                'price_grosze' => $summary->retailPriceGrosze,
                'ean' => $summary->ean,
                'internal_ean13' => $summary->internalEan13,
            ], $result->stockItemMatches);

            return;
        }

        if ($result->stockItem !== null) {
            $this->addItemById($result->stockItem->id);
        }
    }

    public function addItemById(int $stockItemId): void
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
            $this->scanError = 'Wybrana pozycja nie jest dostępna w tej placówce.';

            return;
        }

        $available = $this->availableNonExpiredQty($item);
        if ($available <= 0) {
            $this->scanError = "Pozycja „{$item->name}” nie ma dostępnego ważnego towaru na sprzedaży.";

            return;
        }

        if (isset($this->cart[$item->id])) {
            $nextQty = $this->cart[$item->id]['qty'] + 1;
            if ($nextQty > $available) {
                $this->scanError = "Maksymalna dostępna ilość dla „{$item->name}” to {$available} {$item->unit->label()}.";

                return;
            }
            $this->cart[$item->id]['qty'] = $nextQty;
            $this->cart[$item->id]['max_qty'] = $available;

            return;
        }

        $this->cart[$item->id] = [
            'stock_item_id' => $item->id,
            'name' => $item->name,
            'variant' => $item->variant,
            'unit_label' => $item->unit->label(),
            'vat_rate' => $item->vat_rate->value,
            'vat_label' => $item->vat_rate->label(),
            'qty' => 1,
            'max_qty' => $available,
            'price_zl' => number_format($item->retail_price_grosze / 100, 2, ',', ''),
        ];
    }

    public function incrementQty(int $stockItemId): void
    {
        if (! isset($this->cart[$stockItemId])) {
            return;
        }

        $max = $this->cart[$stockItemId]['max_qty'];
        if ($this->cart[$stockItemId]['qty'] < $max) {
            $this->cart[$stockItemId]['qty']++;
        }
    }

    public function decrementQty(int $stockItemId): void
    {
        if (! isset($this->cart[$stockItemId])) {
            return;
        }

        if ($this->cart[$stockItemId]['qty'] <= 1) {
            unset($this->cart[$stockItemId]);

            return;
        }

        $this->cart[$stockItemId]['qty']--;
    }

    public function removeFromCart(int $stockItemId): void
    {
        unset($this->cart[$stockItemId]);
    }

    public function clearCart(): void
    {
        $this->cart = [];
        $this->scanError = null;
        $this->submitError = null;
        $this->scannedOrder = null;
        $this->ambiguousMatches = [];
    }

    public function submitSale(): void
    {
        $this->submitError = null;

        if (! Support::canWriteBackoffice()) {
            $this->submitError = Support::backofficeDecision(true)->message ?? 'Brak prawa zapisu w module magazynu.';

            return;
        }

        if ($this->locationId === null || $this->cart === []) {
            $this->submitError = 'Dodaj co najmniej jedną pozycję do koszyka sprzedaży z lady.';

            return;
        }

        $lines = [];
        foreach ($this->cart as $row) {
            $priceGrosze = self::parsePriceGrosze($row['price_zl']);
            if ($priceGrosze === null || $priceGrosze < 0) {
                $this->submitError = "Podaj poprawną cenę dla pozycji „{$row['name']}”.";

                return;
            }

            $lines[] = new CounterSaleLineData(
                stockItemId: (int) $row['stock_item_id'],
                qty: max(1, (int) $row['qty']),
                unitPriceGrossGrosze: $priceGrosze,
            );
        }

        try {
            $sale = app(RecordCounterSale::class)->handle(
                Support::user(),
                Support::shop(),
                new RecordCounterSaleData(
                    locationId: $this->locationId,
                    lines: $lines,
                    paymentMethod: CounterSalePaymentMethod::from($this->paymentMethod),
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

        $this->cart = [];
        $this->idempotencyKey = (string) Str::uuid();
        $this->lastSaleId = $sale->id;
        $this->lastSaleNo = $sale->sale_no;

        Notification::make()
            ->success()
            ->title("Zarejestrowano sprzedaż {$sale->sale_no}")
            ->body('Kwota brutto: '.Support::money($sale->total_gross_grosze))
            ->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Support::shop();
        $locations = $shop->locations()->where('active', true)->orderBy('name')->get(['id', 'name']);

        $quickTiles = collect();
        $searchHits = collect();

        if ($this->locationId !== null) {
            $quickTiles = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $this->locationId)
                ->where('active', true)
                ->where('sellable_qty', '>', 0)
                ->where(function (Builder $q): void {
                    $q->whereIn('area', [Area::Fauna->value, Area::Flora->value])
                        ->orWhereNull('ean');
                })
                ->orderByRaw('CASE WHEN area IN (?, ?) THEN 0 ELSE 1 END', [Area::Fauna->value, Area::Flora->value])
                ->orderBy('name')
                ->limit(12)
                ->get(['id', 'name', 'variant', 'sellable_qty', 'unit', 'retail_price_grosze', 'vat_rate', 'area']);

            $needle = trim($this->searchQuery);
            if (mb_strlen($needle) >= 2) {
                $like = '%'.addcslashes($needle, '%_\\').'%';
                $searchHits = StockItem::query()
                    ->where('shop_id', $shop->id)
                    ->where('location_id', $this->locationId)
                    ->where('active', true)
                    ->where('sellable_qty', '>', 0)
                    ->where(function (Builder $q) use ($like): void {
                        $q->where('name', 'like', $like)
                            ->orWhere('variant', 'like', $like)
                            ->orWhere('sku', 'like', $like)
                            ->orWhere('ean', 'like', $like)
                            ->orWhere('internal_ean13', 'like', $like);
                    })
                    ->orderBy('name')
                    ->limit(10)
                    ->get(['id', 'name', 'variant', 'sellable_qty', 'unit', 'retail_price_grosze', 'vat_rate']);
            }
        }

        $ptuInputs = [];
        $totalGross = 0;
        foreach ($this->cart as $row) {
            $unitGross = self::parsePriceGrosze($row['price_zl']) ?? 0;
            $lineGross = max(0, $unitGross) * max(1, (int) $row['qty']);
            $totalGross += $lineGross;
            $ptuInputs[] = [
                'vat_rate' => VatRate::from($row['vat_rate']),
                'gross_grosze' => $lineGross,
            ];
        }

        $ptuSummary = VatCalculator::summarizePtu($ptuInputs);
        $writeDecision = Support::backofficeDecision(true);

        return [
            'shop' => $shop,
            'locations' => $locations,
            'quickTiles' => $quickTiles,
            'searchHits' => $searchHits,
            'ptuSummary' => $ptuSummary,
            'totalGross' => $totalGross,
            'paymentMethods' => CounterSalePaymentMethod::cases(),
            'canWrite' => $writeDecision->allowed ?? false,
            'writeDecision' => $writeDecision,
            'lastSaleUrl' => $this->lastSaleId !== null ? CounterSaleResource::getUrl('view', ['record' => $this->lastSaleId], tenant: $shop) : null,
            'dpaUrl' => ShopDpa::getUrl(tenant: $shop),
        ];
    }

    private function availableNonExpiredQty(StockItem $item): int
    {
        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');
        $today = now()->setTimezone($timezone)->toDateString();

        $expiredQty = (int) StockBatch::query()
            ->where('shop_id', $item->shop_id)
            ->where('stock_item_id', $item->id)
            ->where('remaining_sellable_qty', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $today)
            ->sum('remaining_sellable_qty');

        return max(0, $item->sellable_qty - $expiredQty);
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
