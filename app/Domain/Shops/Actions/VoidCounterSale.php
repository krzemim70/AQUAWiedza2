<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Data\VoidCounterSaleData;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Storno omyłkowej sprzedaży z lady (`VoidCounterSale`):
 * jednorazowo i idempotentnie przywraca ilości na oryginalne partie `StockBatch`, `StockItem.sellable_qty`
 * oraz powiązaną ofertę `Offer.free_qty`.
 * Globalny porządek blokad: `Shop` → `CounterSale` → `StockItem` (rosnąco po id) → `StockBatch` (rosnąco po id) → `Offer` (rosnąco po id).
 */
class VoidCounterSale
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private NotifyRecordWatchers $notifyWatchers,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    public function handle(User $actor, CounterSale $sale, VoidCounterSaleData $data): CounterSale
    {
        $shop = Shop::findOrFail($sale->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $reason = trim($data->reason);
        $idempotencyKey = $data->idempotencyKey === null ? null : trim($data->idempotencyKey);
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        Validator::make([
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey,
        ], [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'reason' => 'powód storna',
        ])->validate();

        return DB::transaction(function () use ($actor, $shop, $sale, $reason, $idempotencyKey): CounterSale {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            if ($idempotencyKey !== null) {
                $byKey = CounterSale::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('void_idempotency_key', $idempotencyKey)
                    ->first();

                if ($byKey !== null) {
                    if ($byKey->id !== $sale->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Ten klucz operacji został już użyty dla storna innej sprzedaży.',
                        ]);
                    }

                    return $byKey->refresh()->load(['items', 'location', 'seller', 'voider']);
                }
            }

            $lockedSale = CounterSale::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($sale->id);

            if ($lockedSale->isVoided()) {
                return $lockedSale->refresh()->load(['items', 'location', 'seller', 'voider']);
            }

            $saleItems = $lockedSale->items()->get();
            $stockItemIds = $saleItems->pluck('stock_item_id')->unique()->sort()->values()->all();

            $batchIds = [];
            foreach ($saleItems as $saleItem) {
                foreach ($saleItem->batch_allocations ?? [] as $alloc) {
                    $batchId = $alloc['batch_id'] ?? null;
                    if ($batchId !== null) {
                        $batchIds[] = $batchId;
                    }
                }
            }
            $batchIds = array_values(array_unique($batchIds));
            sort($batchIds);

            /** @var array<int, StockItem> $stockItems */
            $stockItems = $stockItemIds === []
                ? []
                : StockItem::query()
                    ->where('shop_id', $lockedShop->id)
                    ->whereIn('id', $stockItemIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id')
                    ->all();

            /** @var array<int, StockBatch> $batches */
            $batches = $batchIds === []
                ? []
                : StockBatch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->whereIn('id', $batchIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id')
                    ->all();

            /** @var array<int, Offer> $offersByItem */
            $offersByItem = [];
            if ($stockItemIds !== []) {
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
            }

            $now = now();
            $shouldNotifyWatchers = false;

            foreach ($saleItems as $saleItem) {
                foreach ($saleItem->batch_allocations ?? [] as $alloc) {
                    $batchId = $alloc['batch_id'] ?? null;
                    $allocQty = $alloc['qty'];
                    if ($batchId === null || $allocQty <= 0) {
                        continue;
                    }

                    $batch = $batches[$batchId] ?? null;
                    if ($batch !== null) {
                        $batch->forceFill([
                            'remaining_sellable_qty' => $batch->remaining_sellable_qty + $allocQty,
                        ])->save();
                    }
                }

                $item = $stockItems[$saleItem->stock_item_id] ?? null;
                if ($item === null) {
                    continue;
                }

                $item->forceFill([
                    'sellable_qty' => $item->sellable_qty + $saleItem->qty,
                    'version' => $item->version + 1,
                ])->save();

                $offer = $offersByItem[$item->id] ?? null;
                if ($offer !== null) {
                    $wasOutOfStock = $offer->free_qty <= 0;
                    $offer->forceFill([
                        'free_qty' => $item->sellable_qty,
                        'stock_source' => StockSource::Backoffice,
                        'stock_synced_at' => $now,
                        'version' => $offer->version + 1,
                    ])->save();

                    if ($wasOutOfStock && $item->sellable_qty > 0 && $offer->state === OfferState::Published) {
                        $shouldNotifyWatchers = true;
                    }
                }

                StockMovement::create([
                    'shop_id' => $lockedShop->id,
                    'offer_id' => $offer?->id,
                    'stock_item_id' => $item->id,
                    'kind' => 'counter_sale_void',
                    'delta_free' => $saleItem->qty,
                    'delta_reserved' => 0,
                    'delta_quarantine' => 0,
                    'free_after' => $item->sellable_qty,
                    'reserved_after' => $item->reserved_qty,
                    'quarantine_after' => $item->quarantine_qty,
                    'actor_id' => $actor->id,
                    'reason' => "Storno {$lockedSale->sale_no}: {$reason}",
                    'idempotency_key' => null,
                    'occurred_at' => $now,
                ]);
            }

            $lockedSale->forceFill([
                'voided_at' => $now,
                'voided_by' => $actor->id,
                'void_reason' => $reason,
                'void_idempotency_key' => $idempotencyKey,
            ])->save();

            ($this->cashflow ?? app(CashflowRecorder::class))->recordCounterSaleVoid($lockedSale, $actor->id);

            activity()
                ->causedBy($actor)
                ->performedOn($lockedSale)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'sale_no' => $lockedSale->sale_no,
                    'void_reason' => $reason,
                ])
                ->log("Anulowano (storno) sprzedaż z lady {$lockedSale->sale_no}.");

            if ($shouldNotifyWatchers) {
                $this->notifyWatchers->handle();
            }

            return $lockedSale->refresh()->load(['items', 'location', 'seller', 'voider']);
        });
    }
}
