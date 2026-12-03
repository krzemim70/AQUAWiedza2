<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\FefoAllocator;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Data\FefoBatch;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Rejestruje stratę magazynową (śnięcie, przeterminowanie, uszkodzenie) z wyceną netto po cenie zakupu partii FEFO.
 * Obsługuje pule `quarantine`, `sellable` oraz `reserved` (wyłącznie w ramach powiązanego anulowania zamówienia).
 * Blokuje ciche zdejmowanie sztuk z `reserved_qty` bez powiązanego anulowania zamówienia.
 */
class RecordStockLoss
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    /**
     * Rejestruje stratę z puli `quarantine` lub `sellable` (np. obchód regału / utylizacja przeterminowanej partii).
     * Porządek blokad: `Shop` → `StockItem` → `StockBatch` (rosnąco po id) → `Offer`.
     */
    public function handle(User $actor, StockItem $stockItem, RecordStockLossData $data): StockLoss
    {
        $shop = Shop::findOrFail($stockItem->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $this->validateInput($data);

        if ($data->sourcePool === StockLossPool::Reserved) {
            $orderRefs = $this->heldOrderReferencesFor($stockItem);
            $suffix = $orderRefs === [] ? '' : ' Otwarte zamówienia z rezerwacją: '.implode(', ', $orderRefs).'.';

            throw ValidationException::withMessages([
                'source_pool' => 'Nie można zdjąć sztuk ze stanu zarezerwowanego bez powiązanego anulowania zamówienia.'.$suffix,
            ]);
        }

        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        return DB::transaction(function () use ($actor, $shop, $stockItem, $data, $idempotencyKey): StockLoss {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $item = StockItem::where('shop_id', $lockedShop->id)->lockForUpdate()->findOrFail($stockItem->id);

            if ($idempotencyKey !== null) {
                $existing = StockLoss::where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    if ($existing->stock_item_id !== $item->id || $existing->source_pool !== $data->sourcePool) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Ten klucz operacji został już użyty dla innego wpisu straty.',
                        ]);
                    }

                    return $existing->refresh();
                }
            }

            if ($data->sourcePool === StockLossPool::Quarantine) {
                if ($item->quarantine_qty < $data->qty) {
                    throw ValidationException::withMessages([
                        'qty' => "W kwarantannie znajduje się tylko {$item->quarantine_qty} szt. Nie można odpisać {$data->qty} szt.",
                    ]);
                }
            } elseif ($item->sellable_qty < $data->qty) {
                if ($item->reserved_qty > 0) {
                    $missing = $data->qty - $item->sellable_qty;
                    $orderRefs = $this->heldOrderReferencesFor($item);
                    $ordersInfo = $orderRefs === []
                        ? 'otwartym zamówieniu'
                        : 'zamówieniach oczekujących na kompletację: '.implode(', ', $orderRefs);

                    throw ValidationException::withMessages([
                        'qty' => "Na sali sprzedaży dostępnych jest tylko {$item->sellable_qty} szt. Brakujące sztuki ({$missing}) znajdują się w rezerwacji ({$ordersInfo}). Anuluj powiązane zamówienie zamiast po cichu zdejmować ze stanu zarezerwowanego.",
                    ]);
                }

                throw ValidationException::withMessages([
                    'qty' => "Na sali sprzedaży dostępnych jest tylko {$item->sellable_qty} szt. Nie można odpisać {$data->qty} szt.",
                ]);
            }

            $batchPoolColumn = $data->sourcePool === StockLossPool::Quarantine
                ? 'remaining_quarantine_qty'
                : 'remaining_sellable_qty';

            $batchQuery = StockBatch::query()
                ->where('shop_id', $lockedShop->id)
                ->where('stock_item_id', $item->id);

            if ($data->batchId !== null) {
                $batchQuery->whereKey($data->batchId);
            } else {
                $batchQuery->where($batchPoolColumn, '>', 0);
            }

            /** @var list<StockBatch> $lockedBatches */
            $lockedBatches = $batchQuery->orderBy('id')->lockForUpdate()->get()->all();
            $offer = Offer::where('stock_item_id', $item->id)->lockForUpdate()->first();

            $valuation = $this->deductBatches(
                item: $item,
                lockedBatches: $lockedBatches,
                qty: $data->qty,
                pool: $data->sourcePool === StockLossPool::Quarantine ? 'quarantine' : 'sellable',
                batchId: $data->batchId,
            );

            $now = now();
            $occurredAt = $data->occurredAt !== null ? Carbon::instance($data->occurredAt) : $now;

            if ($data->sourcePool === StockLossPool::Quarantine) {
                $item->forceFill([
                    'quarantine_qty' => $item->quarantine_qty - $data->qty,
                    'version' => $item->version + 1,
                ])->save();
            } else {
                $item->forceFill([
                    'sellable_qty' => $item->sellable_qty - $data->qty,
                    'version' => $item->version + 1,
                ])->save();

                if ($offer !== null) {
                    $offer->forceFill([
                        'free_qty' => $item->sellable_qty,
                        'stock_source' => StockSource::Backoffice,
                        'stock_synced_at' => $now,
                        'version' => $offer->version + 1,
                    ])->save();
                }
            }

            $loss = StockLoss::create([
                'shop_id' => $lockedShop->id,
                'location_id' => $item->location_id,
                'order_id' => null,
                'protocol_no' => null,
                'protocol_generated_at' => null,
                'stock_item_id' => $item->id,
                'batch_id' => $valuation['single_batch_id'],
                'source_pool' => $data->sourcePool,
                'qty' => $data->qty,
                'reason_code' => $data->reason,
                'note' => self::nullableTrim($data->note),
                'disposal_note' => self::nullableTrim($data->disposalNote),
                'unit_cost_net_grosze' => $valuation['unit_cost_net_grosze'],
                'total_cost_net_grosze' => $valuation['total_cost_net_grosze'],
                'batch_allocations' => $valuation['allocations'],
                'recorded_by' => $actor->id,
                'occurred_at' => $occurredAt,
                'idempotency_key' => $idempotencyKey,
            ]);

            StockMovement::create([
                'shop_id' => $lockedShop->id,
                'offer_id' => $offer?->id,
                'stock_item_id' => $item->id,
                'kind' => $data->sourcePool === StockLossPool::Quarantine ? 'loss_from_quarantine' : 'loss',
                'delta_free' => $data->sourcePool === StockLossPool::Sellable ? -$data->qty : 0,
                'delta_reserved' => 0,
                'delta_quarantine' => $data->sourcePool === StockLossPool::Quarantine ? -$data->qty : 0,
                'free_after' => $item->sellable_qty,
                'reserved_after' => $item->reserved_qty,
                'quarantine_after' => $item->quarantine_qty,
                'actor_id' => $actor->id,
                'reason' => "Strata RW #{$loss->id}: {$data->reason->label()}",
                'idempotency_key' => null,
                'occurred_at' => $occurredAt,
            ]);

            ($this->cashflow ?? app(CashflowRecorder::class))->recordStockLoss($loss);

            return $loss->refresh();
        });
    }

    /**
     * Rejestruje stratę z puli `reserved` powiązaną z anulowaniem wskazanego zamówienia (`order_id`).
     * Zdejmuje `reserved_qty` na `StockItem` i `Offer` bez powiększania `sellable_qty` ani `Offer.free_qty`.
     * Globalny porządek blokad: `Shop` → `Order` → `StockItem` → `StockBatch` (rosnąco po id) → `Offer` → `Reservation`.
     */
    public function handleForOrderCancellation(User $actor, Order $order, StockItem $stockItem, RecordStockLossData $data): StockLoss
    {
        if ($order->shop_id !== $stockItem->shop_id) {
            throw new AuthorizationException('Zamówienie i pozycja magazynowa należą do różnych sklepów.');
        }

        $shop = Shop::findOrFail($stockItem->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $this->validateInput($data);

        if ($data->sourcePool !== StockLossPool::Reserved) {
            throw ValidationException::withMessages([
                'source_pool' => 'Strata z anulowanego zamówienia wymaga puli zarezerwowanej (reserved).',
            ]);
        }

        if ($data->orderId !== null && $data->orderId !== $order->id) {
            throw ValidationException::withMessages([
                'order_id' => 'Wskazany identyfikator zamówienia nie zgadza się z anulowanym zamówieniem.',
            ]);
        }

        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        return DB::transaction(function () use ($actor, $shop, $order, $stockItem, $data, $idempotencyKey): StockLoss {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $lockedOrder = Order::where('shop_id', $lockedShop->id)->lockForUpdate()->findOrFail($order->id);
            $item = StockItem::where('shop_id', $lockedShop->id)->lockForUpdate()->findOrFail($stockItem->id);

            if ($idempotencyKey !== null) {
                $existing = StockLoss::where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    if (
                        $existing->stock_item_id !== $item->id
                        || $existing->source_pool !== StockLossPool::Reserved
                        || $existing->order_id !== $lockedOrder->id
                    ) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Ten klucz operacji został już użyty dla innego wpisu straty.',
                        ]);
                    }

                    return $existing->refresh();
                }
            }

            if (! $lockedOrder->state->holdsReservation() && $lockedOrder->state !== OrderState::Closed) {
                throw ValidationException::withMessages([
                    'order_id' => 'Zamówienie nie znajduje się w stanie utrzymującym aktywną rezerwację magazynową.',
                ]);
            }

            $batchQuery = StockBatch::query()
                ->where('shop_id', $lockedShop->id)
                ->where('stock_item_id', $item->id);
            if ($data->batchId !== null) {
                $batchQuery->whereKey($data->batchId);
            } else {
                $batchQuery->where('remaining_sellable_qty', '>', 0);
            }

            /** @var list<StockBatch> $lockedBatches */
            $lockedBatches = $batchQuery->orderBy('id')->lockForUpdate()->get()->all();
            $offer = Offer::where('shop_id', $lockedShop->id)->where('stock_item_id', $item->id)->lockForUpdate()->first();
            if ($offer === null) {
                throw ValidationException::withMessages([
                    'stock_item_id' => 'Pozycja magazynowa nie jest powiązana z ofertą w tym zamówieniu.',
                ]);
            }

            $orderItemIds = OrderItem::where('order_id', $lockedOrder->id)
                ->where('offer_id', $offer->id)
                ->pluck('id')
                ->all();

            $reservation = $orderItemIds === []
                ? null
                : Reservation::query()
                    ->whereIn('order_item_id', $orderItemIds)
                    ->where('state', 'held')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

            if ($reservation === null) {
                throw ValidationException::withMessages([
                    'order_id' => "Zamówienie #{$lockedOrder->id} nie posiada aktywnej rezerwacji dla pozycji „{$item->name}”.",
                ]);
            }

            return $this->recordReservedLossLocked(
                actor: $actor,
                shop: $lockedShop,
                order: $lockedOrder,
                item: $item,
                offer: $offer,
                reservation: $reservation,
                lockedBatches: $lockedBatches,
                data: $data,
            );
        });
    }

    /**
     * Wariant do wywołania wewnątrz transakcji anulowania zamówienia (np. `CancelInStockOrder`),
     * gdy wiersze `Shop → Order → StockItem → StockBatch → Offer → Reservation` są już zablokowane.
     *
     * @param  list<StockBatch>  $lockedBatches
     */
    public function recordReservedLossLocked(
        ?User $actor,
        Shop $shop,
        Order $order,
        StockItem $item,
        Offer $offer,
        Reservation $reservation,
        array $lockedBatches,
        RecordStockLossData $data,
    ): StockLoss {
        $this->validateInput($data);

        $idempotencyKey = self::nullableTrim($data->idempotencyKey);
        if ($idempotencyKey !== null) {
            $existing = StockLoss::where('shop_id', $shop->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if (
                    $existing->stock_item_id !== $item->id
                    || $existing->source_pool !== StockLossPool::Reserved
                    || $existing->order_id !== $order->id
                ) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Ten klucz operacji został już użyty dla innego wpisu straty.',
                    ]);
                }

                return $existing->refresh();
            }
        }

        if ($reservation->state !== 'held' || $reservation->qty < $data->qty) {
            throw ValidationException::withMessages([
                'qty' => "W rezerwacji zamówienia #{$order->id} pozostało tylko {$reservation->qty} szt.",
            ]);
        }

        if ($item->reserved_qty < $data->qty || $offer->reserved_qty < $data->qty) {
            throw ValidationException::withMessages([
                'qty' => "Stan zarezerwowany pozycji „{$item->name}” ({$item->reserved_qty} szt.) jest mniejszy niż zgłaszana strata ({$data->qty} szt.).",
            ]);
        }

        $valuation = $this->deductBatches(
            item: $item,
            lockedBatches: $lockedBatches,
            qty: $data->qty,
            pool: 'sellable',
            batchId: $data->batchId,
        );

        $now = now();
        $occurredAt = $data->occurredAt !== null ? Carbon::instance($data->occurredAt) : $now;

        $item->forceFill([
            'reserved_qty' => $item->reserved_qty - $data->qty,
            'version' => $item->version + 1,
        ])->save();

        $offer->forceFill([
            'reserved_qty' => $offer->reserved_qty - $data->qty,
            'stock_synced_at' => $now,
            'version' => $offer->version + 1,
        ])->save();

        if ($reservation->qty === $data->qty) {
            $reservation->forceFill([
                'state' => 'lost',
                'resolved_at' => $now,
            ])->save();
        } else {
            $reservation->forceFill([
                'qty' => $reservation->qty - $data->qty,
            ])->save();
        }

        $loss = StockLoss::create([
            'shop_id' => $shop->id,
            'location_id' => $item->location_id,
            'order_id' => $order->id,
            'protocol_no' => null,
            'protocol_generated_at' => null,
            'stock_item_id' => $item->id,
            'batch_id' => $valuation['single_batch_id'],
            'source_pool' => StockLossPool::Reserved,
            'qty' => $data->qty,
            'reason_code' => $data->reason,
            'note' => self::nullableTrim($data->note),
            'disposal_note' => self::nullableTrim($data->disposalNote),
            'unit_cost_net_grosze' => $valuation['unit_cost_net_grosze'],
            'total_cost_net_grosze' => $valuation['total_cost_net_grosze'],
            'batch_allocations' => $valuation['allocations'],
            'recorded_by' => $actor?->id,
            'occurred_at' => $occurredAt,
            'idempotency_key' => $idempotencyKey,
        ]);

        StockMovement::create([
            'shop_id' => $shop->id,
            'offer_id' => $offer->id,
            'stock_item_id' => $item->id,
            'kind' => 'loss_from_reserved',
            'delta_free' => 0,
            'delta_reserved' => -$data->qty,
            'delta_quarantine' => 0,
            'free_after' => $item->sellable_qty,
            'reserved_after' => $item->reserved_qty,
            'quarantine_after' => $item->quarantine_qty,
            'actor_id' => $actor?->id,
            'reason' => "Strata RW #{$loss->id} (Zamówienie #{$order->id}): {$data->reason->label()}",
            'idempotency_key' => null,
            'occurred_at' => $occurredAt,
        ]);

        ($this->cashflow ?? app(CashflowRecorder::class))->recordStockLoss($loss);

        return $loss->refresh();
    }

    /**
     * @param  list<StockBatch>  $lockedBatches
     * @return array{
     *     single_batch_id: int|null,
     *     unit_cost_net_grosze: int,
     *     total_cost_net_grosze: int,
     *     allocations: list<array{batch_id: int|null, batch_code: string|null, origin_doc_ref: string|null, qty: int, unit_cost_net_grosze: int, total_cost_net_grosze: int}>,
     * }
     */
    private function deductBatches(
        StockItem $item,
        array $lockedBatches,
        int $qty,
        string $pool,
        ?int $batchId,
    ): array {
        if ($batchId !== null) {
            $batch = $lockedBatches[0] ?? null;
            if ($batch === null) {
                throw ValidationException::withMessages([
                    'batch_id' => 'Wskazana partia nie istnieje dla tej pozycji magazynowej.',
                ]);
            }

            $available = $pool === 'quarantine'
                ? $batch->remaining_quarantine_qty
                : $batch->remaining_sellable_qty;

            if ($available < $qty) {
                throw ValidationException::withMessages([
                    'qty' => "We wskazanej partii pozostało tylko {$available} szt. w wybranej puli.",
                ]);
            }

            if ($pool === 'quarantine') {
                $batch->forceFill(['remaining_quarantine_qty' => $batch->remaining_quarantine_qty - $qty])->save();
            } else {
                $batch->forceFill(['remaining_sellable_qty' => $batch->remaining_sellable_qty - $qty])->save();
            }

            $totalNet = $qty * $batch->unit_cost_net_grosze;

            return [
                'single_batch_id' => $batch->id,
                'unit_cost_net_grosze' => $batch->unit_cost_net_grosze,
                'total_cost_net_grosze' => $totalNet,
                'allocations' => [[
                    'batch_id' => $batch->id,
                    'batch_code' => $batch->batch_code,
                    'origin_doc_ref' => $batch->origin_doc_ref,
                    'qty' => $qty,
                    'unit_cost_net_grosze' => $batch->unit_cost_net_grosze,
                    'total_cost_net_grosze' => $totalNet,
                ]],
            ];
        }

        $batchesById = [];
        $fefoBatches = [];
        foreach ($lockedBatches as $batch) {
            $batchesById[$batch->id] = $batch;
            $fefoBatches[] = FefoBatch::fromStockBatch($batch);
        }

        $fallbackNet = $item->last_cost_net_grosze ?? 0;
        $fallbackGross = $item->last_cost_gross_grosze ?? $fallbackNet;
        $plan = FefoAllocator::allocate(
            batches: $fefoBatches,
            qty: $qty,
            pool: $pool,
            includeExpired: true,
            fallbackUnitCostNetGrosze: $fallbackNet,
            fallbackUnitCostGrossGrosze: $fallbackGross,
        );

        $serialized = [];
        foreach ($plan['allocations'] as $allocation) {
            $batch = $allocation['batch_id'] !== null ? ($batchesById[$allocation['batch_id']] ?? null) : null;
            if ($batch !== null) {
                if ($pool === 'quarantine') {
                    $batch->forceFill(['remaining_quarantine_qty' => $batch->remaining_quarantine_qty - $allocation['qty']])->save();
                } else {
                    $batch->forceFill(['remaining_sellable_qty' => $batch->remaining_sellable_qty - $allocation['qty']])->save();
                }
            }

            $serialized[] = [
                'batch_id' => $allocation['batch_id'],
                'batch_code' => $allocation['batch_code'],
                'origin_doc_ref' => $allocation['origin_doc_ref'],
                'qty' => $allocation['qty'],
                'unit_cost_net_grosze' => $allocation['unit_cost_net_grosze'],
                'total_cost_net_grosze' => $allocation['total_cost_net_grosze'],
            ];
        }

        $singleBatchId = count($serialized) === 1 ? $serialized[0]['batch_id'] : null;
        $totalNet = $plan['total_cost_net_grosze'];
        $unitNet = count($serialized) === 1
            ? $serialized[0]['unit_cost_net_grosze']
            : (int) round($totalNet / $qty);

        return [
            'single_batch_id' => $singleBatchId,
            'unit_cost_net_grosze' => $unitNet,
            'total_cost_net_grosze' => $totalNet,
            'allocations' => $serialized,
        ];
    }

    /**
     * @return list<string>
     */
    private function heldOrderReferencesFor(StockItem $item): array
    {
        $offerId = Offer::where('stock_item_id', $item->id)->value('id');
        if ($offerId === null) {
            return [];
        }

        $orderItemIds = Reservation::where('offer_id', $offerId)
            ->where('state', 'held')
            ->pluck('order_item_id')
            ->all();

        if ($orderItemIds === []) {
            return [];
        }

        $orderIds = OrderItem::whereIn('id', $orderItemIds)->pluck('order_id')->unique()->values()->all();
        if ($orderIds === []) {
            return [];
        }

        $orders = Order::whereIn('id', $orderIds)->orderBy('id')->get(['id', 'ean13']);
        $refs = [];
        foreach ($orders as $order) {
            $refs[] = $order->ean13 !== null ? "#{$order->id} (EAN {$order->ean13})" : "#{$order->id}";
        }

        return $refs;
    }

    private function validateInput(RecordStockLossData $data): void
    {
        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxQty = (int) $bounds['max_qty'];

        $note = self::nullableTrim($data->note);
        $disposalNote = self::nullableTrim($data->disposalNote);
        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        Validator::make([
            'qty' => $data->qty,
            'batch_id' => $data->batchId,
            'note' => $note,
            'disposal_note' => $disposalNote,
            'idempotency_key' => $idempotencyKey,
        ], [
            'qty' => ['required', 'integer', 'min:1', 'max:'.$maxQty],
            'batch_id' => ['nullable', 'integer', 'min:1'],
            'note' => $data->reason === StockLossReason::Other
                ? ['required', 'string', 'max:255']
                : ['nullable', 'string', 'max:255'],
            'disposal_note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'qty' => 'ilość straty',
            'note' => 'opis powodu straty',
            'disposal_note' => 'opis utylizacji',
        ])->validate();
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
