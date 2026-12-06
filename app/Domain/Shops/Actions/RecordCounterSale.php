<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\FefoAllocator;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\FefoBatch;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\CounterSaleItem;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Rejestruje sprzedaż stacjonarną „z lady” bez danych osobowych klientów:
 * rozlicza partie wg FEFO (z pominięciem przeterminowanych), zdejmuje `StockItem.sellable_qty`,
 * aktualizuje powiązane `Offer.free_qty` (bez naruszania `reserved_qty`) i wylicza sumy PTU do wbicia na kasę fiskalną.
 * Globalny porządek blokad: `Shop` → `StockItem` (rosnąco po id) → `StockBatch` (rosnąco po id) → `Offer` (rosnąco po id).
 */
class RecordCounterSale
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    public function handle(User $actor, Shop $shop, RecordCounterSaleData $data): CounterSale
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxPrice = (int) $bounds['max_price_grosze'];
        $maxQty = (int) $bounds['max_qty'];

        $idempotencyKey = self::nullableTrim($data->idempotencyKey);
        $this->validateInput($data, $idempotencyKey, $maxPrice, $maxQty);

        return DB::transaction(function () use ($actor, $shop, $data, $idempotencyKey, $maxPrice, $maxQty): CounterSale {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            if ($idempotencyKey !== null) {
                $existing = CounterSale::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->with(['items', 'location', 'seller'])
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            if (! Location::where('shop_id', $lockedShop->id)->whereKey($data->locationId)->where('active', true)->exists()) {
                throw ValidationException::withMessages([
                    'location_id' => 'Wybierz czynną placówkę swojego sklepu.',
                ]);
            }

            $stockItemIds = array_values(array_unique(array_map(
                static fn (CounterSaleLineData $line): int => $line->stockItemId,
                $data->lines,
            )));
            sort($stockItemIds);

            /** @var array<int, StockItem> $stockItems */
            $stockItems = StockItem::query()
                ->where('shop_id', $lockedShop->id)
                ->whereIn('id', $stockItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id')
                ->all();

            /** @var array<int, list<StockBatch>> $batchesByItem */
            $batchesByItem = [];
            foreach (StockBatch::query()
                ->where('shop_id', $lockedShop->id)
                ->whereIn('stock_item_id', $stockItemIds)
                ->where('remaining_sellable_qty', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get() as $batch) {
                $batchesByItem[$batch->stock_item_id][] = $batch;
            }

            /** @var array<int, Offer> $offersByItem */
            $offersByItem = [];
            foreach (Offer::query()
                ->where('shop_id', $lockedShop->id)
                ->whereIn('stock_item_id', $stockItemIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get() as $offer) {
                if ($offer->stock_item_id !== null) {
                    $offersByItem[$offer->stock_item_id] = $offer;
                }
            }

            $now = now();
            $soldAt = $data->soldAt !== null ? Carbon::instance($data->soldAt) : $now;
            $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');

            /** @var array<int, int> $requestedByItem */
            $requestedByItem = [];
            foreach ($data->lines as $index => $line) {
                $item = $stockItems[$line->stockItemId] ?? null;
                if ($item === null) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.stock_item_id" => 'Wybrana pozycja kartoteki magazynowej nie istnieje w tym sklepie.',
                    ]);
                }
                if ($item->location_id !== $data->locationId) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.stock_item_id" => "Pozycja „{$item->name}” należy do innej placówki niż sprzedaż z lady.",
                    ]);
                }
                if (! $item->active) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.stock_item_id" => "Nieaktywna pozycja „{$item->name}” nie może zostać sprzedana.",
                    ]);
                }

                $unitPrice = $line->unitPriceGrossGrosze ?? $item->retail_price_grosze;
                if ($unitPrice < 0 || $unitPrice > $maxPrice) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.unit_price_gross_grosze" => "Cena sprzedaży brutto musi mieścić się w zakresie 0-{$maxPrice} gr.",
                    ]);
                }

                $requestedByItem[$item->id] = ($requestedByItem[$item->id] ?? 0) + $line->qty;
            }

            foreach ($requestedByItem as $itemId => $totalQty) {
                $item = $stockItems[$itemId];
                if ($totalQty > $maxQty) {
                    throw ValidationException::withMessages([
                        'lines' => "Łączna ilość pozycji „{$item->name}” na jednym paragonie przekracza limit {$maxQty}.",
                    ]);
                }
                if ($item->sellable_qty < $totalQty) {
                    $reservedInfo = $item->reserved_qty > 0
                        ? " (w rezerwacji pod zamówienia: {$item->reserved_qty} szt.)"
                        : '';

                    throw ValidationException::withMessages([
                        'lines' => "Na sali sprzedaży dla „{$item->name}” dostępne są tylko {$item->sellable_qty} szt.{$reservedInfo}.",
                    ]);
                }

                $expiredQty = 0;
                foreach ($batchesByItem[$itemId] ?? [] as $batch) {
                    if ($batch->isExpired($soldAt)) {
                        $expiredQty += $batch->remaining_sellable_qty;
                    }
                }

                $availableNonExpired = max(0, $item->sellable_qty - $expiredQty);
                if ($availableNonExpired < $totalQty) {
                    throw ValidationException::withMessages([
                        'lines' => "Pozycja „{$item->name}” zawiera przeterminowane partie w puli sprzedaży (ważnego towaru: {$availableNonExpired} szt.). Wycofaj przeterminowane partie do protokołu strat RW.",
                    ]);
                }
            }

            $saleNo = $this->nextSaleNumber($lockedShop->id, $soldAt, $timezone);

            $preparedLines = [];
            $ptuInputs = [];
            $totalGross = 0;
            $totalCostNet = 0;
            $totalCostGross = 0;

            foreach ($data->lines as $line) {
                $item = $stockItems[$line->stockItemId];
                $unitPrice = $line->unitPriceGrossGrosze ?? $item->retail_price_grosze;
                $lineTotalGross = $line->qty * $unitPrice;

                $batchesById = [];
                $fefoBatches = [];
                foreach ($batchesByItem[$item->id] ?? [] as $batch) {
                    $batchesById[$batch->id] = $batch;
                    $fefoBatches[] = FefoBatch::fromStockBatch($batch);
                }

                $fallbackNet = $item->last_cost_net_grosze ?? 0;
                $fallbackGross = $item->last_cost_gross_grosze ?? VatCalculator::grossFromNet($fallbackNet, $item->vat_rate);

                $plan = FefoAllocator::allocate(
                    batches: $fefoBatches,
                    qty: $line->qty,
                    pool: 'sellable',
                    includeExpired: false,
                    at: $soldAt,
                    fallbackUnitCostNetGrosze: $fallbackNet,
                    fallbackUnitCostGrossGrosze: $fallbackGross,
                    timezone: $timezone,
                );

                $allocations = [];
                foreach ($plan['allocations'] as $allocation) {
                    $batch = $allocation['batch_id'] !== null ? ($batchesById[$allocation['batch_id']] ?? null) : null;
                    if ($batch !== null) {
                        $batch->remaining_sellable_qty -= $allocation['qty'];
                    }

                    $allocations[] = [
                        'batch_id' => $allocation['batch_id'],
                        'batch_code' => $allocation['batch_code'],
                        'qty' => $allocation['qty'],
                        'unit_cost_net_grosze' => $allocation['unit_cost_net_grosze'],
                        'unit_cost_gross_grosze' => $allocation['unit_cost_gross_grosze'],
                        'total_cost_net_grosze' => $allocation['total_cost_net_grosze'],
                        'total_cost_gross_grosze' => $allocation['total_cost_gross_grosze'],
                    ];
                }

                $totalGross += $lineTotalGross;
                $totalCostNet += $plan['total_cost_net_grosze'];
                $totalCostGross += $plan['total_cost_gross_grosze'];

                $ptuInputs[] = [
                    'vat_rate' => $item->vat_rate,
                    'gross_grosze' => $lineTotalGross,
                ];

                $preparedLines[] = [
                    'item' => $item,
                    'qty' => $line->qty,
                    'unit_price_gross_grosze' => $unitPrice,
                    'line_total_gross_grosze' => $lineTotalGross,
                    'cost_net_grosze' => $plan['total_cost_net_grosze'],
                    'cost_gross_grosze' => $plan['total_cost_gross_grosze'],
                    'allocations' => $allocations,
                ];
            }

            foreach ($batchesByItem as $itemBatches) {
                foreach ($itemBatches as $batch) {
                    if ($batch->isDirty('remaining_sellable_qty')) {
                        $batch->save();
                    }
                }
            }

            $vatSummary = VatCalculator::summarizePtu($ptuInputs);

            $sale = CounterSale::create([
                'shop_id' => $lockedShop->id,
                'location_id' => $data->locationId,
                'sale_no' => $saleNo,
                'payment_method' => $data->paymentMethod,
                'total_gross_grosze' => $totalGross,
                'vat_summary' => $vatSummary,
                'cost_net_grosze' => $totalCostNet,
                'cost_gross_grosze' => $totalCostGross,
                'sold_by' => $actor->id,
                'sold_at' => $soldAt,
                'idempotency_key' => $idempotencyKey,
            ]);

            foreach ($preparedLines as $entry) {
                /** @var StockItem $item */
                $item = $entry['item'];
                $qty = (int) $entry['qty'];

                CounterSaleItem::create([
                    'shop_id' => $lockedShop->id,
                    'counter_sale_id' => $sale->id,
                    'stock_item_id' => $item->id,
                    'name_snapshot' => $item->name,
                    'variant_snapshot' => $item->variant,
                    'unit_snapshot' => $item->unit,
                    'qty' => $qty,
                    'unit_price_gross_grosze' => $entry['unit_price_gross_grosze'],
                    'line_total_gross_grosze' => $entry['line_total_gross_grosze'],
                    'vat_rate' => $item->vat_rate,
                    'cost_net_grosze' => $entry['cost_net_grosze'],
                    'cost_gross_grosze' => $entry['cost_gross_grosze'],
                    'batch_allocations' => $entry['allocations'],
                ]);

                $item->forceFill([
                    'sellable_qty' => $item->sellable_qty - $qty,
                    'version' => $item->version + 1,
                ])->save();

                $offer = $offersByItem[$item->id] ?? null;
                if ($offer !== null) {
                    $offer->forceFill([
                        'free_qty' => $item->sellable_qty,
                        'stock_source' => StockSource::Backoffice,
                        'stock_synced_at' => $soldAt,
                        'version' => $offer->version + 1,
                    ])->save();
                }

                StockMovement::create([
                    'shop_id' => $lockedShop->id,
                    'offer_id' => $offer?->id,
                    'stock_item_id' => $item->id,
                    'kind' => 'counter_sale',
                    'delta_free' => -$qty,
                    'delta_reserved' => 0,
                    'delta_quarantine' => 0,
                    'free_after' => $item->sellable_qty,
                    'reserved_after' => $item->reserved_qty,
                    'quarantine_after' => $item->quarantine_qty,
                    'actor_id' => $actor->id,
                    'reason' => "Sprzedaż z lady {$sale->sale_no}",
                    'idempotency_key' => null,
                    'occurred_at' => $soldAt,
                ]);
            }

            ($this->cashflow ?? app(CashflowRecorder::class))->recordCounterSale($sale, $actor->id);

            activity()
                ->causedBy($actor)
                ->performedOn($sale)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'location_id' => $sale->location_id,
                    'sale_no' => $sale->sale_no,
                    'payment_method' => $sale->payment_method->value,
                    'total_gross_grosze' => $sale->total_gross_grosze,
                    'items_count' => count($preparedLines),
                ])
                ->log("Zarejestrowano sprzedaż z lady {$sale->sale_no}.");

            return $sale->refresh()->load(['items', 'location', 'seller']);
        });
    }

    private function validateInput(RecordCounterSaleData $data, ?string $idempotencyKey, int $maxPrice, int $maxQty): void
    {
        $linesPayload = [];
        foreach ($data->lines as $line) {
            $linesPayload[] = [
                'stock_item_id' => $line->stockItemId,
                'qty' => $line->qty,
                'unit_price_gross_grosze' => $line->unitPriceGrossGrosze,
            ];
        }

        Validator::make([
            'location_id' => $data->locationId,
            'idempotency_key' => $idempotencyKey,
            'lines' => $linesPayload,
        ], [
            'location_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.stock_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:'.$maxQty],
            'lines.*.unit_price_gross_grosze' => ['nullable', 'integer', 'min:0', 'max:'.$maxPrice],
        ], [], [
            'location_id' => 'placówka',
            'lines' => 'pozycje paragonu',
        ])->validate();
    }

    private function nextSaleNumber(int $shopId, Carbon $soldAt, string $timezone): string
    {
        $local = $soldAt->copy()->setTimezone($timezone);
        $prefix = sprintf('SL/%s/%s/', $local->format('Y'), $local->format('m'));

        $latest = CounterSale::query()
            ->where('shop_id', $shopId)
            ->where('sale_no', 'like', $prefix.'%')
            ->max('sale_no');

        $nextSeq = 1;
        if (is_string($latest) && str_starts_with($latest, $prefix)) {
            $tail = substr($latest, strlen($prefix));
            if (ctype_digit($tail)) {
                $nextSeq = (int) $tail + 1;
            }
        }

        return $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
