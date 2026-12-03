<?php

namespace App\Domain\Shops\Actions;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\CancelInStockOrderData;
use App\Domain\Shops\Data\CancelInStockOrderResult;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Jobs\ProcessPaymentRefundJob;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\InStockCancelReason;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentAllocation;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Anulowanie opłaconego zamówienia „Na stanie” przez sklep (przed wydaniem: `Paid`, `Preparing`, `Ready`):
 * 1) rozlicza rezerwację — dla strat żywych zwierząt/uszkodzeń z magazynu zapisuje protokół strat `shop_stock_losses` (`source_pool = 'reserved'`)
 *    bez zwracania utraconych sztuk do `Offer.free_qty`, dla rozjazdu i integracji zeruje `Offer.free_qty`,
 * 2) zleca automatyczny zwrot 100% (`shop_payment_refunds` → `ProcessPaymentRefundJob` po `DB::afterCommit`),
 * 3) oznacza `cancelled_by_shop = true`, powiadamia klienta i przelicza wskaźnik anulowań (`EvaluateShopInStockStanding`).
 *
 * Globalny porządek blokad: `Shop` → `Order` → `StockItem` (asc) → `StockBatch` (asc) → `Offer` (asc) → `Reservation` (asc).
 */
class CancelInStockOrder
{
    public function __construct(
        private Access $access,
        private Orders $orders,
        private RecordStockLoss $recordStockLoss,
        private EvaluateShopInStockStanding $evaluateStanding,
        private Settings $settings,
    ) {}

    public function handle(User|ShopApiActor $actor, Order $order, CancelInStockOrderData $data): CancelInStockOrderResult
    {
        $this->authorize($actor, $order->shop_id);

        $note = self::nullableTrim($data->note);
        $disposalNote = self::nullableTrim($data->disposalNote);
        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        Validator::make([
            'note' => $note,
            'disposal_note' => $disposalNote,
            'idempotency_key' => $idempotencyKey,
        ], [
            'note' => $data->reason === InStockCancelReason::Other
                ? ['required', 'string', 'max:255']
                : ['nullable', 'string', 'max:255'],
            'disposal_note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'note' => 'opis powodu anulowania',
            'disposal_note' => 'opis utylizacji',
        ])->validate();

        return DB::transaction(function () use ($actor, $order, $data, $note, $disposalNote, $idempotencyKey): CancelInStockOrderResult {
            // 1. Shop → Order (globalny porządek blokad)
            $shop = Shop::lockForUpdate()->findOrFail($order->shop_id);
            $lockedOrder = Order::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($order->id);

            $this->authorize($actor, $shop->id);
            $user = $actor instanceof User ? $actor : null;
            $apiActor = $actor instanceof ShopApiActor ? $actor : null;

            if ($lockedOrder->fulfilment_mode !== FulfilmentMode::InStock) {
                throw ValidationException::withMessages([
                    'order' => 'Ta akcja dotyczy wyłącznie zamówień „Na stanie”.',
                ]);
            }

            // Idempotencja powtórnego wywołania anulowanego już zamówienia przez sklep
            if ($lockedOrder->state === OrderState::Closed && $lockedOrder->cancelled_by_shop) {
                return new CancelInStockOrderResult(
                    order: $lockedOrder,
                    refund: $lockedOrder->refunds()->latest('id')->first(),
                    losses: $lockedOrder->stockLosses()->get()->all(),
                    standing: $this->evaluateStanding->inspect($shop),
                );
            }

            if ($lockedOrder->state === OrderState::Confirmed) {
                throw ValidationException::withMessages([
                    'order' => 'Zamówienie „Na stanie” nie zostało jeszcze opłacone — zamknij je zwykłą akcją lub poczekaj na wygaśnięcie terminu płatności.',
                ]);
            }

            if (! in_array($lockedOrder->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)) {
                throw ValidationException::withMessages([
                    'order' => "Zamówienie w stanie „{$lockedOrder->state->label()}” nie może zostać anulowane przez sklep.",
                ]);
            }

            $items = $lockedOrder->items()->orderBy('id')->get();
            if ($data->reason === InStockCancelReason::LivestockMortalityOrIllness) {
                $hasLiving = $items->contains(static fn (OrderItem $i): bool => in_array($i->area, [Area::Fauna, Area::Flora], true));
                if (! $hasLiving) {
                    throw ValidationException::withMessages([
                        'reason' => 'Powód „śnięcie lub choroba” można wybrać wyłącznie dla zamówień obejmujących żywe zwierzęta lub rośliny.',
                    ]);
                }
            }

            // 2. StockItem (asc) → StockBatch (asc) → Offer (asc) → Reservation (asc)
            $offerIds = $items->pluck('offer_id')->unique()->sort()->values()->all();
            $stockItemIds = Offer::whereIn('id', $offerIds)
                ->whereNotNull('stock_item_id')
                ->pluck('stock_item_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            /** @var array<int, StockItem> $stockItems */
            $stockItems = $stockItemIds === []
                ? []
                : StockItem::whereIn('id', $stockItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();

            /** @var array<int, list<StockBatch>> $batchesByItem */
            $batchesByItem = [];
            if ($stockItemIds !== []) {
                foreach (StockBatch::whereIn('stock_item_id', $stockItemIds)
                    ->where('remaining_sellable_qty', '>', 0)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get() as $batch) {
                    $batchesByItem[$batch->stock_item_id][] = $batch;
                }
            }

            /** @var array<int, Offer> $offers */
            $offers = Offer::whereIn('id', $offerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();

            /** @var array<int, Reservation> $reservationsByOrderItem */
            $reservationsByOrderItem = Reservation::whereIn('order_item_id', $items->pluck('id')->all())
                ->where('state', 'held')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('order_item_id')
                ->all();

            $now = now();
            /** @var list<StockLoss> $losses */
            $losses = [];
            $backofficeItemsCount = 0;
            $totalBackofficeLossQty = 0;

            foreach ($items->sortBy(static fn (OrderItem $i): array => [$i->offer_id, $i->id]) as $item) {
                $reservation = $reservationsByOrderItem[$item->id] ?? null;
                $offer = $offers[$item->offer_id] ?? null;
                if ($offer === null || $reservation === null) {
                    continue;
                }

                $qty = $reservation->qty;
                $stockItem = $offer->stock_item_id !== null ? ($stockItems[$offer->stock_item_id] ?? null) : null;

                if ($stockItem !== null && $offer->stock_source === StockSource::Backoffice) {
                    $backofficeItemsCount++;
                    if ($data->reason->recordsStockLoss()) {
                        $lossQty = $this->resolveLossQty($item, $qty, $data);
                        $totalBackofficeLossQty += $lossQty;
                        $healthyQty = $qty - $lossQty;

                        if ($lossQty > 0) {
                            $lossKey = $idempotencyKey !== null
                                ? mb_substr($idempotencyKey, 0, 48)."-i{$item->id}"
                                : "cancel-ord-{$lockedOrder->id}-i{$item->id}";

                            $losses[] = $this->recordStockLoss->recordReservedLossLocked(
                                actor: $user,
                                shop: $shop,
                                order: $lockedOrder,
                                item: $stockItem,
                                offer: $offer,
                                reservation: $reservation,
                                lockedBatches: $batchesByItem[$stockItem->id] ?? [],
                                data: new RecordStockLossData(
                                    sourcePool: StockLossPool::Reserved,
                                    qty: $lossQty,
                                    reason: $data->reason->toStockLossReason($item->area),
                                    orderId: $lockedOrder->id,
                                    note: $note,
                                    disposalNote: $disposalNote,
                                    occurredAt: $now,
                                    idempotencyKey: $lossKey,
                                ),
                            );
                        }

                        if ($healthyQty > 0) {
                            $stockItem->forceFill([
                                'sellable_qty' => $stockItem->sellable_qty + $healthyQty,
                                'reserved_qty' => max(0, $stockItem->reserved_qty - $healthyQty),
                                'version' => $stockItem->version + 1,
                            ])->save();

                            $offer->forceFill([
                                'free_qty' => $stockItem->sellable_qty,
                                'reserved_qty' => $stockItem->reserved_qty,
                                'stock_synced_at' => $now,
                                'version' => $offer->version + 1,
                            ])->save();

                            StockMovement::create([
                                'shop_id' => $shop->id,
                                'offer_id' => $offer->id,
                                'stock_item_id' => $stockItem->id,
                                'kind' => 'release',
                                'delta_free' => $healthyQty,
                                'delta_reserved' => -$healthyQty,
                                'delta_quarantine' => 0,
                                'free_after' => $offer->free_qty,
                                'reserved_after' => $offer->reserved_qty,
                                'quarantine_after' => $stockItem->quarantine_qty,
                                'actor_id' => $user?->id,
                                'reason' => "Zwrot zdrowych sztuk po anulowaniu zamówienia #{$lockedOrder->id}",
                                'occurred_at' => $now,
                            ]);

                            $reservation->forceFill(['state' => 'released', 'resolved_at' => $now])->save();
                        }
                    } elseif ($data->reason === InStockCancelReason::StockDiscrepancy) {
                        $prevSellable = $stockItem->sellable_qty;
                        $stockItem->forceFill([
                            'sellable_qty' => 0,
                            'reserved_qty' => max(0, $stockItem->reserved_qty - $qty),
                            'version' => $stockItem->version + 1,
                        ])->save();

                        $offer->forceFill([
                            'free_qty' => 0,
                            'reserved_qty' => $stockItem->reserved_qty,
                            'stock_synced_at' => $now,
                            'version' => $offer->version + 1,
                        ])->save();

                        StockMovement::create([
                            'shop_id' => $shop->id,
                            'offer_id' => $offer->id,
                            'stock_item_id' => $stockItem->id,
                            'kind' => 'discrepancy_zero',
                            'delta_free' => -$prevSellable,
                            'delta_reserved' => -$qty,
                            'delta_quarantine' => 0,
                            'free_after' => 0,
                            'reserved_after' => $offer->reserved_qty,
                            'quarantine_after' => $stockItem->quarantine_qty,
                            'actor_id' => $user?->id,
                            'reason' => "Rozjazd stanu przy anulowaniu zamówienia #{$lockedOrder->id}",
                            'occurred_at' => $now,
                        ]);

                        $reservation->forceFill(['state' => 'released', 'resolved_at' => $now])->save();
                    } else {
                        $stockItem->forceFill([
                            'sellable_qty' => $stockItem->sellable_qty + $qty,
                            'reserved_qty' => max(0, $stockItem->reserved_qty - $qty),
                            'version' => $stockItem->version + 1,
                        ])->save();

                        $offer->forceFill([
                            'free_qty' => $stockItem->sellable_qty,
                            'reserved_qty' => $stockItem->reserved_qty,
                            'stock_synced_at' => $now,
                            'version' => $offer->version + 1,
                        ])->save();

                        StockMovement::create([
                            'shop_id' => $shop->id,
                            'offer_id' => $offer->id,
                            'stock_item_id' => $stockItem->id,
                            'kind' => 'release',
                            'delta_free' => $qty,
                            'delta_reserved' => -$qty,
                            'delta_quarantine' => 0,
                            'free_after' => $offer->free_qty,
                            'reserved_after' => $offer->reserved_qty,
                            'quarantine_after' => $stockItem->quarantine_qty,
                            'actor_id' => $user?->id,
                            'reason' => "Anulowanie zamówienia #{$lockedOrder->id}",
                            'occurred_at' => $now,
                        ]);

                        $reservation->forceFill(['state' => 'released', 'resolved_at' => $now])->save();
                    }
                } else {
                    // Oferta z integracji zewnętrznej (lub odpięta): przy stracie/uszkodzeniu/rozjeździe zerujemy free_qty do kolejnego wsadu.
                    $prevFree = $offer->free_qty;
                    $zeroFree = $data->reason->zerosIntegrationStock();
                    $newFree = $zeroFree ? 0 : $prevFree + $qty;
                    $newReserved = max(0, $offer->reserved_qty - $qty);

                    $offer->forceFill([
                        'free_qty' => $newFree,
                        'reserved_qty' => $newReserved,
                        'version' => $offer->version + 1,
                    ])->save();

                    StockMovement::create([
                        'shop_id' => $shop->id,
                        'offer_id' => $offer->id,
                        'stock_item_id' => null,
                        'kind' => $zeroFree ? 'cancel_zero' : 'release',
                        'delta_free' => $newFree - $prevFree,
                        'delta_reserved' => -$qty,
                        'delta_quarantine' => 0,
                        'free_after' => $newFree,
                        'reserved_after' => $newReserved,
                        'quarantine_after' => null,
                        'actor_id' => $user?->id,
                        'reason' => "Anulowanie zamówienia Na stanie #{$lockedOrder->id}: {$data->reason->label()}",
                        'occurred_at' => $now,
                    ]);

                    $reservation->forceFill(['state' => 'released', 'resolved_at' => $now])->save();
                }
            }

            if ($data->reason->recordsStockLoss() && $backofficeItemsCount > 0 && $totalBackofficeLossQty === 0) {
                throw ValidationException::withMessages([
                    'loss_quantities' => 'Podaj co najmniej 1 utraconą sztukę dla wybranego powodu anulowania.',
                ]);
            }

            // 3. Automatyczny zwrot 100% przez PaymentGateway (po zatwierdzeniu transakcji)
            $refund = null;
            $refundable = max(0, $lockedOrder->paid_grosze - $lockedOrder->refunded_grosze);
            if ($refundable > 0) {
                $allocation = PaymentAllocation::where('order_id', $lockedOrder->id)->latest('id')->first();
                if ($allocation !== null) {
                    $refundKey = "cancel-in-stock-order-{$lockedOrder->id}";
                    $refund = PaymentRefund::where('idempotency_key', $refundKey)->first();
                    if ($refund === null) {
                        /** @var array<string, mixed> $billing */
                        $billing = $this->settings->get(SettingKey::ShopBilling);
                        $reverseCommission = (bool) ($billing['refund_reverses_commission'] ?? true);
                        $commissionRefund = $reverseCommission
                            ? max(0, $lockedOrder->commission_grosze - $lockedOrder->refunded_commission_grosze)
                            : 0;

                        $refund = PaymentRefund::create([
                            'order_id' => $lockedOrder->id,
                            'payment_intent_id' => $allocation->payment_intent_id,
                            'shop_id' => $shop->id,
                            'idempotency_key' => $refundKey,
                            'amount_grosze' => $refundable,
                            'commission_refund_grosze' => $commissionRefund,
                            'reason_code' => $data->reason->value,
                            'note' => $note,
                            'status' => PaymentRefund::STATUS_PENDING,
                            'initiated_by' => $user?->id,
                            'requested_at' => $now,
                        ]);

                        $refundId = $refund->id;
                        DB::afterCommit(static fn () => ProcessPaymentRefundJob::dispatch($refundId));
                    }
                }
            }

            // 4. Zamknięcie zamówienia z flagą `cancelled_by_shop = true` i powiadomieniem klienta
            $eventReason = $data->reason->label().($note !== null ? ": {$note}" : '');
            $lockedOrder->forceFill([
                'cancelled_by_shop' => true,
                'cancel_reason_code' => $data->reason,
                'cancelled_at' => $now,
                'note' => mb_substr($eventReason, 0, 255),
            ]);
            $this->orders->move($lockedOrder, OrderState::Closed, $user, $eventReason, $apiActor);
            $this->orders->notify($lockedOrder, 'cancelled_by_shop');

            // 5. Przeliczenie wskaźnika anulowań pod blokadą `Shop` (i ewentualne zawieszenie statusu „Na stanie”)
            $standing = $this->evaluateStanding->evaluateLocked($shop, $now);

            return new CancelInStockOrderResult(
                order: $lockedOrder->refresh(),
                refund: $refund?->refresh(),
                losses: $losses,
                standing: $standing,
            );
        });
    }

    private function authorize(User|ShopApiActor $actor, int $shopId): void
    {
        if ($actor instanceof User) {
            if (! $actor->is_admin && ! $this->access->isMember($actor, $shopId)) {
                throw new AuthorizationException('Brak dostępu do anulowania zamówienia tego sklepu.');
            }

            return;
        }

        if ($actor->shopId !== $shopId) {
            throw new AuthorizationException('Brak dostępu do anulowania zamówienia tego sklepu.');
        }
    }

    private function resolveLossQty(OrderItem $item, int $heldQty, CancelInStockOrderData $data): int
    {
        if (array_key_exists($item->id, $data->lossQuantities)) {
            $provided = $data->lossQuantities[$item->id];
            if ($provided < 0 || $provided > $heldQty) {
                throw ValidationException::withMessages([
                    "loss_quantities.{$item->id}" => "Liczba utraconych sztuk dla „{$item->name}” musi wynosić od 0 do {$heldQty}.",
                ]);
            }

            return $provided;
        }

        if ($data->reason === InStockCancelReason::LivestockMortalityOrIllness) {
            return in_array($item->area, [Area::Fauna, Area::Flora], true) ? $heldQty : 0;
        }

        return $heldQty;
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
