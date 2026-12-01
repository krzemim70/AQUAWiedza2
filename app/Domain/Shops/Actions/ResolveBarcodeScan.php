<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\BarcodeScanResult;
use App\Domain\Shops\Data\StockItemSummary;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Uniwersalny dekoder skanera na ladzie sklepu:
 * odróżnia kod zamówienia Aikwarium (`20..28`) od wewnętrznej etykiety towaru/akwarium (`29...`) oraz fabrycznego kodu EAN.
 */
class ResolveBarcodeScan
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Shop $shop, string $rawCode, ?int $locationId = null): BarcodeScanResult
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeRead, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do odczytu modułu magazynu.');
        if (! $actor->is_admin) {
            $this->access->authorizeBackofficeRead($actor, $shop);
        }

        $code = trim($rawCode);
        if ($code === '') {
            return new BarcodeScanResult(
                kind: 'unknown',
                code: '',
                found: false,
                message: 'Wpisz lub zeskanuj kod kreskowy.',
            );
        }

        if (EanNumber::isOrderEan($code)) {
            $order = Order::query()
                ->where('shop_id', $shop->id)
                ->where('ean13', $code)
                ->first();

            if ($order === null) {
                return new BarcodeScanResult(
                    kind: 'order',
                    code: $code,
                    found: false,
                    message: "Kod {$code} jest kodem zamówienia Aikwarium, ale nie należy do tego sklepu.",
                );
            }

            return new BarcodeScanResult(
                kind: 'order',
                code: $code,
                found: true,
                message: "Rozpoznano zamówienie #{$order->id} ({$order->state->label()}).",
                orderId: $order->id,
                orderEan13: $order->ean13,
                orderState: $order->state,
                orderLocationId: $order->location_id,
                orderTotalGrosze: $order->total_grosze,
                locationMismatch: $locationId !== null && $order->location_id !== $locationId,
            );
        }

        $stockItemId = EanNumber::parseStockItemId($code);
        if ($stockItemId !== null) {
            $item = StockItem::query()
                ->with('offer:id,stock_item_id')
                ->where('shop_id', $shop->id)
                ->whereKey($stockItemId)
                ->where('internal_ean13', $code)
                ->first();

            if ($item === null) {
                return new BarcodeScanResult(
                    kind: 'internal_ean',
                    code: $code,
                    found: false,
                    message: "Kod wewnętrzny {$code} nie pasuje do żadnej pozycji w kartotece tego sklepu.",
                );
            }

            $mismatch = $locationId !== null && $item->location_id !== $locationId;

            return new BarcodeScanResult(
                kind: 'internal_ean',
                code: $code,
                found: true,
                message: $mismatch
                    ? "Pozycja „{$item->name}” należy do innej placówki niż wybrana."
                    : null,
                stockItem: self::toSummary($item),
                locationMismatch: $mismatch,
            );
        }

        $query = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shop->id)
            ->where('active', true)
            ->where('ean', $code)
            ->orderBy('id');

        if ($locationId !== null) {
            $inLocation = (clone $query)->where('location_id', $locationId)->get();
            if ($inLocation->isNotEmpty()) {
                $matches = $inLocation->map(static fn (StockItem $item): StockItemSummary => self::toSummary($item))->values()->all();

                return new BarcodeScanResult(
                    kind: 'manufacturer_ean',
                    code: $code,
                    found: true,
                    message: count($matches) > 1
                        ? 'Kod EAN pasuje do kilku wariantów w tej placówce — wybierz właściwy.'
                        : null,
                    stockItem: count($matches) === 1 ? $matches[0] : null,
                    stockItemMatches: $matches,
                );
            }

            $inOtherLocation = $query->first();
            if ($inOtherLocation !== null) {
                return new BarcodeScanResult(
                    kind: 'manufacturer_ean',
                    code: $code,
                    found: true,
                    message: "Pozycja „{$inOtherLocation->name}” jest przypisana do innej placówki.",
                    stockItem: self::toSummary($inOtherLocation),
                    locationMismatch: true,
                );
            }
        } else {
            $all = $query->get();
            if ($all->isNotEmpty()) {
                $matches = $all->map(static fn (StockItem $item): StockItemSummary => self::toSummary($item))->values()->all();

                return new BarcodeScanResult(
                    kind: 'manufacturer_ean',
                    code: $code,
                    found: true,
                    message: count($matches) > 1
                        ? 'Kod EAN pasuje do kilku pozycji w sklepie — wybierz właściwą.'
                        : null,
                    stockItem: count($matches) === 1 ? $matches[0] : null,
                    stockItemMatches: $matches,
                );
            }
        }

        return new BarcodeScanResult(
            kind: 'unknown',
            code: $code,
            found: false,
            message: "Nie znaleziono pozycji ani zamówienia dla kodu {$code}.",
        );
    }

    private static function toSummary(StockItem $item): StockItemSummary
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
