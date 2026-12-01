<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\FefoAllocator;
use App\Domain\Shops\Data\FefoBatch;
use App\Domain\Shops\Data\ReleaseFromQuarantineData;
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
 * Zwalnia żywe zwierzęta lub rośliny z kwarantanny na salę sprzedaży (`quarantine_qty → sellable_qty`).
 * Atomowo aktualizuje partie (FEFO albo wskazaną partię), przepisuje `Offer.free_qty`, ustawia `stock_synced_at`
 * i wyzwala `NotifyRecordWatchers` po zatwierdzeniu transakcji.
 * Globalny porządek blokad: `Shop` → `StockItem` → `StockBatch` (rosnąco po id) → `Offer`.
 */
class ReleaseFromQuarantine
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private NotifyRecordWatchers $notifyWatchers,
    ) {}

    public function handle(User $actor, StockItem $stockItem, ReleaseFromQuarantineData $data): StockItem
    {
        $shop = Shop::findOrFail($stockItem->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxQty = (int) $bounds['max_qty'];

        $note = $data->note === null ? null : trim($data->note);
        $note = $note === '' ? null : $note;
        $idempotencyKey = $data->idempotencyKey === null ? null : trim($data->idempotencyKey);
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        Validator::make([
            'qty' => $data->qty,
            'batch_id' => $data->batchId,
            'note' => $note,
            'idempotency_key' => $idempotencyKey,
        ], [
            'qty' => ['required', 'integer', 'min:1', 'max:'.$maxQty],
            'batch_id' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'qty' => 'ilość zwalniana z kwarantanny',
            'note' => 'notatka',
        ])->validate();

        return DB::transaction(function () use ($actor, $shop, $stockItem, $data, $maxQty, $note, $idempotencyKey): StockItem {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $item = StockItem::where('shop_id', $lockedShop->id)->lockForUpdate()->findOrFail($stockItem->id);

            if ($idempotencyKey !== null) {
                $existing = StockMovement::where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    if ($existing->kind !== 'quarantine_release' || $existing->stock_item_id !== $item->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Ten klucz operacji został już użyty dla innej operacji magazynowej.',
                        ]);
                    }

                    return $item->refresh();
                }
            }

            if ($item->quarantine_qty < $data->qty) {
                throw ValidationException::withMessages([
                    'qty' => "W kwarantannie znajduje się tylko {$item->quarantine_qty} szt. Nie można zwolnić {$data->qty} szt.",
                ]);
            }

            if ($item->sellable_qty + $data->qty + $item->reserved_qty > $maxQty) {
                throw ValidationException::withMessages([
                    'qty' => "Po zwolnieniu z kwarantanny łączna ilość na sprzedaży i w rezerwacji przekroczyłaby limit {$maxQty}.",
                ]);
            }

            $batchQuery = StockBatch::query()
                ->where('shop_id', $lockedShop->id)
                ->where('stock_item_id', $item->id);

            if ($data->batchId !== null) {
                $batchQuery->whereKey($data->batchId);
            } else {
                $batchQuery->where('remaining_quarantine_qty', '>', 0);
            }

            $lockedBatches = $batchQuery->orderBy('id')->lockForUpdate()->get();
            $offer = Offer::where('stock_item_id', $item->id)->lockForUpdate()->first();

            if ($data->batchId !== null) {
                $batch = $lockedBatches->first();
                if ($batch === null) {
                    throw ValidationException::withMessages([
                        'batch_id' => 'Wskazana partia nie istnieje dla tej pozycji magazynowej.',
                    ]);
                }
                if ($batch->remaining_quarantine_qty < $data->qty) {
                    throw ValidationException::withMessages([
                        'qty' => "We wskazanej partii w kwarantannie pozostało tylko {$batch->remaining_quarantine_qty} szt.",
                    ]);
                }

                $batch->forceFill([
                    'remaining_quarantine_qty' => $batch->remaining_quarantine_qty - $data->qty,
                    'remaining_sellable_qty' => $batch->remaining_sellable_qty + $data->qty,
                ])->save();
            } elseif ($lockedBatches->isNotEmpty()) {
                $batchesById = [];
                $fefoBatches = [];
                foreach ($lockedBatches as $batch) {
                    $batchesById[$batch->id] = $batch;
                    $fefoBatches[] = FefoBatch::fromStockBatch($batch);
                }

                $plan = FefoAllocator::allocate($fefoBatches, $data->qty, 'quarantine', includeExpired: true);
                foreach ($plan['allocations'] as $allocation) {
                    $batch = $allocation['batch_id'] !== null ? ($batchesById[$allocation['batch_id']] ?? null) : null;
                    if ($batch === null) {
                        continue;
                    }
                    $batch->forceFill([
                        'remaining_quarantine_qty' => $batch->remaining_quarantine_qty - $allocation['qty'],
                        'remaining_sellable_qty' => $batch->remaining_sellable_qty + $allocation['qty'],
                    ])->save();
                }
            }

            $now = now();
            $item->forceFill([
                'quarantine_qty' => $item->quarantine_qty - $data->qty,
                'sellable_qty' => $item->sellable_qty + $data->qty,
                'version' => $item->version + 1,
            ])->save();

            $shouldNotifyWatchers = false;
            if ($offer !== null) {
                $offer->forceFill([
                    'free_qty' => $item->sellable_qty,
                    'stock_source' => StockSource::Backoffice,
                    'stock_synced_at' => $now,
                    'version' => $offer->version + 1,
                ])->save();

                if ($offer->state === OfferState::Published && $item->sellable_qty > 0) {
                    $shouldNotifyWatchers = true;
                }
            }

            StockMovement::create([
                'shop_id' => $lockedShop->id,
                'offer_id' => $offer?->id,
                'stock_item_id' => $item->id,
                'kind' => 'quarantine_release',
                'delta_free' => $data->qty,
                'delta_reserved' => 0,
                'delta_quarantine' => -$data->qty,
                'free_after' => $item->sellable_qty,
                'reserved_after' => $item->reserved_qty,
                'quarantine_after' => $item->quarantine_qty,
                'actor_id' => $actor->id,
                'reason' => $note ?? 'Zwolnienie z kwarantanny na salę sprzedaży',
                'idempotency_key' => $idempotencyKey,
                'occurred_at' => $now,
            ]);

            if ($shouldNotifyWatchers) {
                $this->notifyWatchers->handle();
            }

            return $item->refresh();
        });
    }
}
