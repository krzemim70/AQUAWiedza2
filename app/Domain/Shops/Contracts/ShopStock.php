<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\BuildCashflowReport;
use App\Domain\Shops\Data\CashflowEntrySummary;
use App\Domain\Shops\Data\CashflowPeriodReport;
use App\Domain\Shops\Data\CounterSaleItemSummary;
use App\Domain\Shops\Data\CounterSaleSummary;
use App\Domain\Shops\Data\DeliverySummary;
use App\Domain\Shops\Data\InStockDecision;
use App\Domain\Shops\Data\StockBatchSummary;
use App\Domain\Shops\Data\StockItemSummary;
use App\Domain\Shops\Data\StockLossSummary;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\CounterSaleItem;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Kontrakt odczytu kartoteki magazynowej i kwalifikacji „Na stanie” dla innych modułów (bez zapytań do cudzych tabel).
 */
class ShopStock
{
    public function __construct(
        private ResolveAccess $resolveAccess,
        private Access $access,
        private InStockEligibility $inStock,
    ) {}

    public function findForShop(User $actor, int $shopId, int $stockItemId): ?StockItemSummary
    {
        $this->authorizeRead($actor, $shopId);

        $item = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId)
            ->whereKey($stockItemId)
            ->first();

        return $item === null ? null : $this->toSummary($item);
    }

    /**
     * Wyszukuje pozycję kartoteki sklepu po wewnętrznym kodzie EAN `29...` lub fabrycznym kodzie `ean`.
     */
    public function findByBarcode(User $actor, int $shopId, string $code): ?StockItemSummary
    {
        $this->authorizeRead($actor, $shopId);

        $trimmed = trim($code);
        if ($trimmed === '') {
            return null;
        }

        $query = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId);

        $parsedId = EanNumber::parseStockItemId($trimmed);
        if ($parsedId !== null) {
            $item = $query->whereKey($parsedId)->where('internal_ean13', $trimmed)->first();
        } else {
            $item = $query->where('ean', $trimmed)->orderBy('id')->first();
        }

        return $item === null ? null : $this->toSummary($item);
    }

    /**
     * @return list<StockItemSummary>
     */
    public function listForShop(User $actor, int $shopId, ?int $locationId = null, bool $onlyActive = true): array
    {
        $this->authorizeRead($actor, $shopId);

        $query = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }
        if ($onlyActive) {
            $query->where('active', true);
        }

        $items = $query->orderBy('id')->get();

        return $items->map(fn (StockItem $item): StockItemSummary => $this->toSummary($item))->values()->all();
    }

    public function inStockStatusForOffer(int $offerId): InStockDecision
    {
        $offer = Offer::query()->with(['shop', 'location'])->find($offerId);
        if ($offer === null) {
            return new InStockDecision(false, 'offer_not_found');
        }

        return $this->inStock->evaluate($offer);
    }

    /**
     * Partie na sprzedaży z datą ważności upływającą w ciągu `$withinDays` dni (lub już przeterminowane), w kolejności FEFO.
     *
     * @return list<StockBatchSummary>
     */
    public function expiringBatchesForShop(User $actor, int $shopId, int $withinDays = 30, ?int $locationId = null): array
    {
        $this->authorizeRead($actor, $shopId);

        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');
        $cutoff = now()->setTimezone($timezone)->addDays(max(0, $withinDays))->toDateString();

        $query = StockBatch::query()
            ->with('stockItem:id,location_id,name,variant')
            ->where('shop_id', $shopId)
            ->where('remaining_sellable_qty', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff);

        if ($locationId !== null) {
            $query->whereHas('stockItem', fn ($q) => $q->where('location_id', $locationId));
        }

        return $query->fefo()->get()->map(fn (StockBatch $batch): StockBatchSummary => $this->toBatchSummary($batch))->values()->all();
    }

    /**
     * Partie przebywające aktualnie w kwarantannie (`remaining_quarantine_qty > 0`).
     *
     * @return list<StockBatchSummary>
     */
    public function quarantineBatchesForShop(User $actor, int $shopId, ?int $locationId = null): array
    {
        $this->authorizeRead($actor, $shopId);

        $query = StockBatch::query()
            ->with('stockItem:id,location_id,name,variant')
            ->where('shop_id', $shopId)
            ->where('remaining_quarantine_qty', '>', 0);

        if ($locationId !== null) {
            $query->whereHas('stockItem', fn ($q) => $q->where('location_id', $locationId));
        }

        return $query->fefo()->get()->map(fn (StockBatch $batch): StockBatchSummary => $this->toBatchSummary($batch))->values()->all();
    }

    /**
     * Ostatnie dostawy PZ sklepu (dla raportów i panelu bez bezpośrednich zapytań SQL).
     *
     * @return list<DeliverySummary>
     */
    public function deliveriesForShop(User $actor, int $shopId, ?int $locationId = null, int $limit = 50): array
    {
        $this->authorizeRead($actor, $shopId);

        $query = Delivery::query()
            ->with('supplier:id,name')
            ->withCount('items')
            ->where('shop_id', $shopId);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 200)))
            ->get()
            ->map(static fn (Delivery $delivery): DeliverySummary => new DeliverySummary(
                id: $delivery->id,
                shopId: $delivery->shop_id,
                locationId: $delivery->location_id,
                supplierId: $delivery->supplier_id,
                supplierName: $delivery->supplier?->name,
                docNumber: $delivery->doc_number,
                issuedOn: $delivery->issued_on->toDateString(),
                receivedAt: CarbonImmutable::instance($delivery->received_at),
                dueOn: $delivery->due_on?->toDateString(),
                paidAt: $delivery->paid_at !== null ? CarbonImmutable::instance($delivery->paid_at) : null,
                totalNetGrosze: $delivery->total_net_grosze,
                totalGrossGrosze: $delivery->total_gross_grosze,
                source: $delivery->source,
                itemsCount: (int) ($delivery->getAttribute('items_count') ?? 0),
            ))
            ->values()
            ->all();
    }

    /**
     * Zarejestrowane straty magazynowe (RW) sklepu z opcjonalnym filtrem placówki i numeru protokołu.
     *
     * @return list<StockLossSummary>
     */
    public function lossesForShop(
        User $actor,
        int $shopId,
        ?int $locationId = null,
        ?string $protocolNo = null,
        int $limit = 100,
    ): array {
        $this->authorizeRead($actor, $shopId);

        $query = StockLoss::query()
            ->with('stockItem:id,name')
            ->where('shop_id', $shopId);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }
        if ($protocolNo !== null) {
            $query->where('protocol_no', $protocolNo);
        }

        return $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 500)))
            ->get()
            ->map(static fn (StockLoss $loss): StockLossSummary => new StockLossSummary(
                id: $loss->id,
                shopId: $loss->shop_id,
                locationId: $loss->location_id,
                orderId: $loss->order_id,
                protocolNo: $loss->protocol_no,
                stockItemId: $loss->stock_item_id,
                stockItemName: $loss->stockItem->name,
                batchId: $loss->batch_id,
                sourcePool: $loss->source_pool,
                qty: $loss->qty,
                reason: $loss->reason_code,
                unitCostNetGrosze: $loss->unit_cost_net_grosze,
                totalCostNetGrosze: $loss->total_cost_net_grosze,
                note: $loss->note,
                disposalNote: $loss->disposal_note,
                occurredAt: CarbonImmutable::instance($loss->occurred_at),
            ))
            ->values()
            ->all();
    }

    /**
     * Aktywne pozycje kartoteki ze stanem poniżej progu minimalnego (`min_qty > 0 && sellable_qty < min_qty`).
     *
     * @return list<StockItemSummary>
     */
    public function lowStockItemsForShop(User $actor, int $shopId, ?int $locationId = null): array
    {
        $this->authorizeRead($actor, $shopId);

        $query = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId)
            ->where('active', true)
            ->where('min_qty', '>', 0)
            ->whereColumn('sellable_qty', '<', 'min_qty');

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query->orderBy('sellable_qty')->orderBy('id')->get()
            ->map(fn (StockItem $item): StockItemSummary => $this->toSummary($item))
            ->values()
            ->all();
    }

    /**
     * Ostatnie sprzedaże z lady sklepu dla innych modułów i raportów.
     *
     * @return list<CounterSaleSummary>
     */
    public function counterSalesForShop(User $actor, int $shopId, ?int $locationId = null, int $limit = 50): array
    {
        $this->authorizeRead($actor, $shopId);

        $query = CounterSale::query()
            ->with('items')
            ->where('shop_id', $shopId);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 200)))
            ->get()
            ->map(fn (CounterSale $sale): CounterSaleSummary => $this->toCounterSaleSummary($sale))
            ->values()
            ->all();
    }

    public function findCounterSaleForShop(User $actor, int $shopId, int $counterSaleId): ?CounterSaleSummary
    {
        $this->authorizeRead($actor, $shopId);

        $sale = CounterSale::query()
            ->with('items')
            ->where('shop_id', $shopId)
            ->whereKey($counterSaleId)
            ->first();

        return $sale === null ? null : $this->toCounterSaleSummary($sale);
    }

    /**
     * Wpisy operacyjnego rejestru przychodów i rozchodów sklepu w zadanym zakresie dat.
     *
     * @return list<CashflowEntrySummary>
     */
    public function cashflowEntriesForShop(
        User $actor,
        int $shopId,
        string $fromDate,
        string $toDate,
        ?int $locationId = null,
        int $limit = 500,
    ): array {
        $this->authorizeRead($actor, $shopId);

        $query = CashflowEntry::query()
            ->where('shop_id', $shopId)
            ->whereDate('occurred_on', '>=', $fromDate)
            ->whereDate('occurred_on', '<=', $toDate);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 2000)))
            ->get()
            ->map(static fn (CashflowEntry $entry): CashflowEntrySummary => new CashflowEntrySummary(
                id: $entry->id,
                shopId: $entry->shop_id,
                locationId: $entry->location_id,
                direction: $entry->direction,
                category: $entry->category,
                amountGrossGrosze: $entry->amount_gross_grosze,
                amountNetGrosze: $entry->amount_net_grosze,
                vatRate: $entry->vat_rate,
                vatSummary: $entry->vat_summary,
                occurredOn: $entry->occurred_on->toDateString(),
                dueOn: $entry->due_on?->toDateString(),
                paidAt: $entry->paid_at !== null ? CarbonImmutable::instance($entry->paid_at) : null,
                sourceType: $entry->source_type,
                sourceId: $entry->source_id,
                description: $entry->description,
            ))
            ->values()
            ->all();
    }

    /**
     * Zbiorcze zestawienie operacyjne przychodów, rozchodów, VAT oraz szacunkowej marży sklepu za okres.
     */
    public function cashflowReportForShop(
        User $actor,
        int $shopId,
        string $fromDate,
        string $toDate,
        ?int $locationId = null,
    ): CashflowPeriodReport {
        $shop = Shop::findOrFail($shopId);

        return app(BuildCashflowReport::class)->handle(
            actor: $actor,
            shop: $shop,
            fromDate: CarbonImmutable::parse($fromDate),
            toDate: CarbonImmutable::parse($toDate),
            locationId: $locationId,
        );
    }

    private function toCounterSaleSummary(CounterSale $sale): CounterSaleSummary
    {
        return new CounterSaleSummary(
            id: $sale->id,
            shopId: $sale->shop_id,
            locationId: $sale->location_id,
            saleNo: $sale->sale_no,
            paymentMethod: $sale->payment_method,
            totalGrossGrosze: $sale->total_gross_grosze,
            vatSummary: $sale->vat_summary,
            costNetGrosze: $sale->cost_net_grosze,
            costGrossGrosze: $sale->cost_gross_grosze,
            soldAt: CarbonImmutable::instance($sale->sold_at),
            voidedAt: $sale->voided_at !== null ? CarbonImmutable::instance($sale->voided_at) : null,
            voidReason: $sale->void_reason,
            items: $sale->items->map(static fn (CounterSaleItem $item): CounterSaleItemSummary => new CounterSaleItemSummary(
                id: $item->id,
                stockItemId: $item->stock_item_id,
                nameSnapshot: $item->name_snapshot,
                variantSnapshot: $item->variant_snapshot,
                unitSnapshot: $item->unit_snapshot,
                qty: $item->qty,
                unitPriceGrossGrosze: $item->unit_price_gross_grosze,
                lineTotalGrossGrosze: $item->line_total_gross_grosze,
                vatRate: $item->vat_rate,
                costNetGrosze: $item->cost_net_grosze,
                costGrossGrosze: $item->cost_gross_grosze,
            ))->values()->all(),
        );
    }

    private function toBatchSummary(StockBatch $batch): StockBatchSummary
    {
        return new StockBatchSummary(
            id: $batch->id,
            shopId: $batch->shop_id,
            stockItemId: $batch->stock_item_id,
            stockItemName: $batch->stockItem->name,
            variant: $batch->stockItem->variant,
            locationId: $batch->stockItem->location_id,
            deliveryItemId: $batch->delivery_item_id,
            batchCode: $batch->batch_code,
            originDocRef: $batch->origin_doc_ref,
            receivedAt: CarbonImmutable::instance($batch->received_at),
            expiresAt: $batch->expires_at?->toDateString(),
            initialQty: $batch->initial_qty,
            remainingSellableQty: $batch->remaining_sellable_qty,
            remainingQuarantineQty: $batch->remaining_quarantine_qty,
            unitCostNetGrosze: $batch->unit_cost_net_grosze,
            unitCostGrossGrosze: $batch->unit_cost_gross_grosze,
            expired: $batch->isExpired(),
        );
    }

    private function authorizeRead(User $actor, int $shopId): void
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeRead, ['shop_id' => $shopId]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do odczytu modułu magazynu.');

        $shop = Shop::findOrFail($shopId);
        if ($actor->is_admin) {
            return;
        }

        $this->access->authorizeBackofficeRead($actor, $shop);
    }

    private function toSummary(StockItem $item): StockItemSummary
    {
        return new StockItemSummary(
            id: $item->id,
            shopId: $item->shop_id,
            locationId: $item->location_id,
            area: $item->area,
            legacyId: $item->legacy_id,
            variant: $item->variant,
            name: $item->name,
            sku: $item->sku,
            ean: $item->ean,
            internalEan13: $item->internal_ean13,
            unit: $item->unit,
            vatRate: $item->vat_rate,
            retailPriceGrosze: $item->retail_price_grosze,
            lastCostNetGrosze: $item->last_cost_net_grosze,
            lastCostGrossGrosze: $item->last_cost_gross_grosze,
            sellableQty: $item->sellable_qty,
            quarantineQty: $item->quarantine_qty,
            reservedQty: $item->reserved_qty,
            minQty: $item->min_qty,
            tracksBatches: $item->tracks_batches,
            version: $item->version,
            active: $item->active,
            offerId: $item->offer?->id,
        );
    }
}
