<?php

namespace App\Domain\Shops;

use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\Models\VatRate;

/**
 * Idempotentnie rejestruje automatyczne wpisy przepływów pieniężnych (`shop_cashflow_entries`)
 * dla zdarzeń sprzedaży z lady, zamówień, zwrotów, prowizji, dostaw PZ oraz strat magazynowych RW.
 * Wszystkie operacje polegają na `UNIQUE(shop_id, source_type, source_id)` i powinny działać w otwartej transakcji.
 */
class CashflowRecorder
{
    public function recordCounterSale(CounterSale $sale, ?int $actorId = null): CashflowEntry
    {
        $existing = $this->findExisting($sale->shop_id, CashflowEntry::SOURCE_COUNTER_SALE, $sale->id);
        if ($existing !== null) {
            return $existing;
        }

        $vatInfo = $this->extractSummaryInfo($sale->vat_summary);
        $tz = $this->timezone();

        return CashflowEntry::create([
            'shop_id' => $sale->shop_id,
            'location_id' => $sale->location_id,
            'direction' => CashflowDirection::Income,
            'category' => CashflowCategory::CounterSale,
            'amount_gross_grosze' => $sale->total_gross_grosze,
            'amount_net_grosze' => $vatInfo['net_grosze'],
            'vat_rate' => $vatInfo['single_rate'],
            'vat_summary' => $vatInfo['summary'],
            'occurred_on' => $sale->sold_at->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $sale->sold_at,
            'source_type' => CashflowEntry::SOURCE_COUNTER_SALE,
            'source_id' => $sale->id,
            'description' => mb_substr("Sprzedaż z lady {$sale->sale_no} ({$sale->payment_method->label()})", 0, 255),
            'created_by' => $actorId ?? $sale->sold_by,
        ]);
    }

    public function recordCounterSaleVoid(CounterSale $sale, ?int $actorId = null): CashflowEntry
    {
        $existing = $this->findExisting($sale->shop_id, CashflowEntry::SOURCE_COUNTER_SALE_VOID, $sale->id);
        if ($existing !== null) {
            return $existing;
        }

        $vatInfo = $this->extractSummaryInfo($sale->vat_summary);
        $voidedAt = $sale->voided_at ?? now();
        $tz = $this->timezone();
        $reasonSuffix = $sale->void_reason !== null && $sale->void_reason !== '' ? ": {$sale->void_reason}" : '';

        return CashflowEntry::create([
            'shop_id' => $sale->shop_id,
            'location_id' => $sale->location_id,
            'direction' => CashflowDirection::Expense,
            'category' => CashflowCategory::CounterSaleVoid,
            'amount_gross_grosze' => $sale->total_gross_grosze,
            'amount_net_grosze' => $vatInfo['net_grosze'],
            'vat_rate' => $vatInfo['single_rate'],
            'vat_summary' => $vatInfo['summary'],
            'occurred_on' => $voidedAt->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $voidedAt,
            'source_type' => CashflowEntry::SOURCE_COUNTER_SALE_VOID,
            'source_id' => $sale->id,
            'description' => mb_substr("Storno sprzedaży z lady {$sale->sale_no}{$reasonSuffix}", 0, 255),
            'created_by' => $actorId ?? $sale->voided_by,
        ]);
    }

    public function recordOrderPaid(Order $order, ?int $actorId = null): CashflowEntry
    {
        $existing = $this->findExisting($order->shop_id, CashflowEntry::SOURCE_ONLINE_ORDER, $order->id);
        if ($existing !== null) {
            if ($order->commission_grosze > 0) {
                $this->recordPlatformCommission($order, $actorId);
            }

            return $existing;
        }

        $paidAt = $order->paid_at ?? now();
        $gross = $order->paid_grosze > 0 ? $order->paid_grosze : $order->total_grosze;
        $vat = $this->resolveOrderVat($order, $gross);
        $tz = $this->timezone();
        $ref = $order->ean13 !== null ? "{$order->ean13} (#{$order->id})" : "#{$order->id}";

        $entry = CashflowEntry::create([
            'shop_id' => $order->shop_id,
            'location_id' => $order->location_id,
            'direction' => CashflowDirection::Income,
            'category' => CashflowCategory::OnlineOrder,
            'amount_gross_grosze' => $gross,
            'amount_net_grosze' => $vat['net_grosze'],
            'vat_rate' => $vat['single_rate'],
            'vat_summary' => $vat['summary'],
            'occurred_on' => $paidAt->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $paidAt,
            'source_type' => CashflowEntry::SOURCE_ONLINE_ORDER,
            'source_id' => $order->id,
            'description' => mb_substr("Zamówienie online {$ref}", 0, 255),
            'created_by' => $actorId,
        ]);

        if ($order->commission_grosze > 0) {
            $this->recordPlatformCommission($order, $actorId);
        }

        return $entry;
    }

    public function recordPickupOrderPaid(Order $order, ?int $actorId = null): CashflowEntry
    {
        $existing = $this->findExisting($order->shop_id, CashflowEntry::SOURCE_PICKUP_ORDER, $order->id);
        if ($existing !== null) {
            return $existing;
        }

        $paidAt = $order->finished_at ?? now();
        $gross = $order->total_grosze;
        $vat = $this->resolveOrderVat($order, $gross);
        $tz = $this->timezone();
        $ref = $order->ean13 !== null ? "{$order->ean13} (#{$order->id})" : "#{$order->id}";

        return CashflowEntry::create([
            'shop_id' => $order->shop_id,
            'location_id' => $order->location_id,
            'direction' => CashflowDirection::Income,
            'category' => CashflowCategory::PickupOrder,
            'amount_gross_grosze' => $gross,
            'amount_net_grosze' => $vat['net_grosze'],
            'vat_rate' => $vat['single_rate'],
            'vat_summary' => $vat['summary'],
            'occurred_on' => $paidAt->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $paidAt,
            'source_type' => CashflowEntry::SOURCE_PICKUP_ORDER,
            'source_id' => $order->id,
            'description' => mb_substr("Zamówienie opłacone przy odbiorze {$ref}", 0, 255),
            'created_by' => $actorId,
        ]);
    }

    public function recordPlatformCommission(Order $order, ?int $actorId = null): ?CashflowEntry
    {
        if ($order->commission_grosze <= 0) {
            return null;
        }

        $existing = $this->findExisting($order->shop_id, CashflowEntry::SOURCE_PLATFORM_COMMISSION, $order->id);
        if ($existing !== null) {
            return $existing;
        }

        $paidAt = $order->paid_at ?? now();
        $tz = $this->timezone();
        $ref = $order->ean13 !== null ? "{$order->ean13} (#{$order->id})" : "#{$order->id}";

        return CashflowEntry::create([
            'shop_id' => $order->shop_id,
            'location_id' => $order->location_id,
            'direction' => CashflowDirection::Expense,
            'category' => CashflowCategory::PlatformCommission,
            'amount_gross_grosze' => $order->commission_grosze,
            'amount_net_grosze' => null,
            'vat_rate' => null,
            'vat_summary' => null,
            'occurred_on' => $paidAt->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $paidAt,
            'source_type' => CashflowEntry::SOURCE_PLATFORM_COMMISSION,
            'source_id' => $order->id,
            'description' => mb_substr("Prowizja platformy od zamówienia {$ref} ({$order->commission_bps} bps)", 0, 255),
            'created_by' => $actorId,
        ]);
    }

    public function recordPaymentRefund(Order $order, PaymentRefund $refund): CashflowEntry
    {
        $existing = $this->findExisting($refund->shop_id, CashflowEntry::SOURCE_PAYMENT_REFUND, $refund->id);
        if ($existing !== null) {
            if ($refund->commission_refund_grosze > 0) {
                $this->recordPlatformCommissionRefund($order, $refund);
            }

            return $existing;
        }

        $completedAt = $refund->completed_at ?? now();
        $tz = $this->timezone();
        $ref = $order->ean13 !== null ? "{$order->ean13} (#{$order->id})" : "#{$order->id}";
        $vat = $this->resolveRefundVat($order, $refund->amount_grosze);

        $entry = CashflowEntry::create([
            'shop_id' => $refund->shop_id,
            'location_id' => $order->location_id,
            'direction' => CashflowDirection::Expense,
            'category' => CashflowCategory::Refund,
            'amount_gross_grosze' => $refund->amount_grosze,
            'amount_net_grosze' => $vat['net_grosze'],
            'vat_rate' => $vat['single_rate'],
            'vat_summary' => $vat['summary'],
            'occurred_on' => $completedAt->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $completedAt,
            'source_type' => CashflowEntry::SOURCE_PAYMENT_REFUND,
            'source_id' => $refund->id,
            'description' => mb_substr("Zwrot płatności online dla zamówienia {$ref}", 0, 255),
            'created_by' => $refund->initiated_by,
        ]);

        if ($refund->commission_refund_grosze > 0) {
            $this->recordPlatformCommissionRefund($order, $refund);
        }

        return $entry;
    }

    public function recordDelivery(Delivery $delivery, ?Supplier $supplier = null, ?int $actorId = null): CashflowEntry
    {
        $existing = $this->findExisting($delivery->shop_id, CashflowEntry::SOURCE_DELIVERY, $delivery->id);
        if ($existing !== null) {
            return $existing;
        }

        $vat = $this->resolveDeliveryVat($delivery);
        $tz = $this->timezone();
        $supplierName = ($supplier ?? $delivery->supplier)?->name;
        $suffix = $supplierName !== null && $supplierName !== '' ? " ({$supplierName})" : '';

        return CashflowEntry::create([
            'shop_id' => $delivery->shop_id,
            'location_id' => $delivery->location_id,
            'direction' => CashflowDirection::Expense,
            'category' => CashflowCategory::StockPurchase,
            'amount_gross_grosze' => $delivery->total_gross_grosze,
            'amount_net_grosze' => $delivery->total_net_grosze,
            'vat_rate' => $vat['single_rate'],
            'vat_summary' => $vat['summary'],
            'occurred_on' => $delivery->received_at->copy()->setTimezone($tz)->toDateString(),
            'due_on' => $delivery->due_on?->toDateString(),
            'paid_at' => $delivery->paid_at,
            'source_type' => CashflowEntry::SOURCE_DELIVERY,
            'source_id' => $delivery->id,
            'description' => mb_substr("Dostawa PZ {$delivery->doc_number}{$suffix}", 0, 255),
            'created_by' => $actorId ?? $delivery->received_by,
        ]);
    }

    public function markDeliveryPaid(Delivery $delivery, ?int $actorId = null): CashflowEntry
    {
        $existing = $this->findExisting($delivery->shop_id, CashflowEntry::SOURCE_DELIVERY, $delivery->id, lock: true);
        if ($existing === null) {
            return $this->recordDelivery($delivery, $delivery->supplier, $actorId);
        }

        if ($existing->paid_at === null && $delivery->paid_at !== null) {
            $existing->forceFill(['paid_at' => $delivery->paid_at])->save();
        }

        return $existing->refresh();
    }

    public function recordStockLoss(StockLoss $loss): CashflowEntry
    {
        $existing = $this->findExisting($loss->shop_id, CashflowEntry::SOURCE_STOCK_LOSS, $loss->id);
        if ($existing !== null) {
            return $existing;
        }

        $loss->loadMissing('stockItem');
        $tz = $this->timezone();
        $itemLabel = $loss->stockItem->name.' ('.$loss->qty.' '.$loss->stockItem->unit->label().')';

        return CashflowEntry::create([
            'shop_id' => $loss->shop_id,
            'location_id' => $loss->location_id,
            'direction' => CashflowDirection::Expense,
            'category' => CashflowCategory::StockLoss,
            'amount_gross_grosze' => $loss->total_cost_net_grosze,
            'amount_net_grosze' => $loss->total_cost_net_grosze,
            'vat_rate' => null,
            'vat_summary' => null,
            'occurred_on' => $loss->occurred_at->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $loss->occurred_at,
            'source_type' => CashflowEntry::SOURCE_STOCK_LOSS,
            'source_id' => $loss->id,
            'description' => mb_substr("Strata RW #{$loss->id}: {$itemLabel}, {$loss->reason_code->label()}", 0, 255),
            'created_by' => $loss->recorded_by,
        ]);
    }

    private function recordPlatformCommissionRefund(Order $order, PaymentRefund $refund): CashflowEntry
    {
        $existing = $this->findExisting($refund->shop_id, CashflowEntry::SOURCE_PLATFORM_COMMISSION_REFUND, $refund->id);
        if ($existing !== null) {
            return $existing;
        }

        $completedAt = $refund->completed_at ?? now();
        $tz = $this->timezone();
        $ref = $order->ean13 !== null ? "{$order->ean13} (#{$order->id})" : "#{$order->id}";

        return CashflowEntry::create([
            'shop_id' => $refund->shop_id,
            'location_id' => $order->location_id,
            'direction' => CashflowDirection::Income,
            'category' => CashflowCategory::PlatformCommission,
            'amount_gross_grosze' => $refund->commission_refund_grosze,
            'amount_net_grosze' => null,
            'vat_rate' => null,
            'vat_summary' => null,
            'occurred_on' => $completedAt->copy()->setTimezone($tz)->toDateString(),
            'due_on' => null,
            'paid_at' => $completedAt,
            'source_type' => CashflowEntry::SOURCE_PLATFORM_COMMISSION_REFUND,
            'source_id' => $refund->id,
            'description' => mb_substr("Korekta prowizji platformy po zwrocie {$ref}", 0, 255),
            'created_by' => $refund->initiated_by,
        ]);
    }

    private function findExisting(int $shopId, string $sourceType, int $sourceId, bool $lock = false): ?CashflowEntry
    {
        $query = CashflowEntry::query()
            ->where('shop_id', $shopId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @param  array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null  $summary
     * @return array{net_grosze: int|null, single_rate: VatRate|null, summary: array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null}
     */
    private function extractSummaryInfo(?array $summary): array
    {
        if ($summary === null || $summary === []) {
            return ['net_grosze' => null, 'single_rate' => null, 'summary' => null];
        }

        $net = 0;
        foreach ($summary as $row) {
            $net += $row['net_grosze'];
        }

        $singleRate = null;
        if (count($summary) === 1) {
            foreach ($summary as $row) {
                $singleRate = VatRate::tryFrom($row['rate']);
                break;
            }
        }

        return [
            'net_grosze' => $net,
            'single_rate' => $singleRate,
            'summary' => $summary,
        ];
    }

    /**
     * @return array{net_grosze: int|null, single_rate: VatRate|null, summary: array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null}
     */
    private function resolveOrderVat(Order $order, int $expectedGross): array
    {
        $items = $order->items()->get();
        if ($items->isEmpty()) {
            return ['net_grosze' => null, 'single_rate' => null, 'summary' => null];
        }

        $offerIds = $items->pluck('offer_id')->unique()->values()->all();
        /** @var array<int, Offer> $offers */
        $offers = Offer::query()
            ->with('stockItem:id,vat_rate')
            ->whereIn('id', $offerIds)
            ->get()
            ->keyBy('id')
            ->all();

        $ptuInputs = [];
        $coveredGross = 0;
        $hasUnknown = $order->delivery_fee_grosze > 0 || $order->shipping_fee_grosze > 0;

        foreach ($items as $item) {
            $qty = $item->qty_confirmed ?? $item->qty;
            if ($qty <= 0) {
                continue;
            }
            $lineGross = $item->price_grosze * $qty;
            $offer = $offers[$item->offer_id] ?? null;
            $stockItem = $offer?->stockItem;
            if ($stockItem === null) {
                $hasUnknown = true;

                continue;
            }

            $ptuInputs[] = [
                'vat_rate' => $stockItem->vat_rate,
                'gross_grosze' => $lineGross,
            ];
            $coveredGross += $lineGross;
        }

        if ($ptuInputs === []) {
            return ['net_grosze' => null, 'single_rate' => null, 'summary' => null];
        }

        $summary = VatCalculator::summarizePtu($ptuInputs);
        if ($hasUnknown || $coveredGross !== $expectedGross) {
            return [
                'net_grosze' => null,
                'single_rate' => null,
                'summary' => $summary,
            ];
        }

        return $this->extractSummaryInfo($summary);
    }

    /**
     * @return array{net_grosze: int|null, single_rate: VatRate|null, summary: array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null}
     */
    private function resolveRefundVat(Order $order, int $refundGross): array
    {
        $orderVat = $this->resolveOrderVat($order, $order->total_grosze);
        if ($refundGross === $order->total_grosze) {
            return $orderVat;
        }

        if ($orderVat['net_grosze'] !== null && $orderVat['single_rate'] !== null) {
            $summary = VatCalculator::summarizePtu([[
                'vat_rate' => $orderVat['single_rate'],
                'gross_grosze' => $refundGross,
            ]]);

            return $this->extractSummaryInfo($summary);
        }

        return ['net_grosze' => null, 'single_rate' => null, 'summary' => null];
    }

    /**
     * @return array{single_rate: VatRate|null, summary: array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null}
     */
    private function resolveDeliveryVat(Delivery $delivery): array
    {
        $items = $delivery->items()->get();
        if ($items->isEmpty()) {
            return ['single_rate' => null, 'summary' => null];
        }

        $acc = [];
        foreach ($items as $item) {
            $rate = $item->vat_rate;
            $net = $item->qty * $item->unit_cost_net_grosze;
            $gross = $item->qty * $item->unit_cost_gross_grosze;
            if (! isset($acc[$rate->value])) {
                $acc[$rate->value] = ['gross_grosze' => 0, 'net_grosze' => 0];
            }
            $acc[$rate->value]['net_grosze'] += $net;
            $acc[$rate->value]['gross_grosze'] += $gross;
        }

        $summary = [];
        foreach ([VatRate::Rate23, VatRate::Rate8, VatRate::Rate5, VatRate::Exempt] as $rate) {
            if (! isset($acc[$rate->value])) {
                continue;
            }
            $net = $acc[$rate->value]['net_grosze'];
            $gross = $acc[$rate->value]['gross_grosze'];
            $summary[$rate->value] = [
                'rate' => $rate->value,
                'label' => $rate->label(),
                'gross_grosze' => $gross,
                'net_grosze' => $net,
                'vat_grosze' => $gross - $net,
            ];
        }

        $singleRate = null;
        if (count($summary) === 1) {
            foreach ($summary as $row) {
                $singleRate = VatRate::tryFrom($row['rate']);
                break;
            }
        }

        return [
            'single_rate' => $singleRate,
            'summary' => $summary === [] ? null : $summary,
        ];
    }

    private function timezone(): string
    {
        return (string) config('app.display_timezone', 'Europe/Warsaw');
    }
}
