<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\AdjustStockItemData;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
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
 * Zmienia stan dostępny (`sellable_qty`) i opcjonalnie kwarantannowy (`quarantine_qty`) na pozycji magazynowej.
 * Atomowo synchronizuje powiązaną ofertę (`free_qty`, `stock_synced_at`, `version`) i zapisuje `StockMovement`.
 * Porządek blokad: `Shop` → `StockItem` → `Offer`. Obsługuje optymistyczne wersjonowanie i `idempotency_key`.
 */
class AdjustStockItem
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
    ) {}

    public function handle(User $actor, StockItem $stockItem, AdjustStockItemData $data): StockItem
    {
        $shop = Shop::findOrFail($stockItem->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $this->validateInput($data);

        return DB::transaction(function () use ($actor, $shop, $stockItem, $data): StockItem {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $item = StockItem::where('shop_id', $lockedShop->id)->lockForUpdate()->findOrFail($stockItem->id);
            $offer = Offer::where('stock_item_id', $item->id)->lockForUpdate()->first();

            return $this->adjustLocked($actor, $lockedShop, $item, $offer, $data);
        });
    }

    /**
     * Realizuje korektę stanu wewnątrz już otwartej transakcji z zablokowanymi wierszami `Shop` → `StockItem` → `Offer`.
     * Wykorzystywane przez `AdjustStockItem::handle` oraz `CloseStocktake` (ruchy korekty typu `INW`).
     */
    public function adjustLocked(
        User $actor,
        Shop $shop,
        StockItem $item,
        ?Offer $offer,
        AdjustStockItemData $data,
        ?Carbon $at = null,
    ): StockItem {
        [$maxQty, $reason, $idempotencyKey, $kind] = $this->validateInput($data);

        if ($idempotencyKey !== null) {
            $existing = StockMovement::where('shop_id', $shop->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if ($existing->kind !== $kind || $existing->stock_item_id !== $item->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Ten klucz operacji został już użyty dla innej operacji magazynowej.',
                    ]);
                }

                return $item;
            }
        }

        if ($item->version !== $data->expectedVersion) {
            throw ValidationException::withMessages([
                'version' => "Stan pozycji magazynowej został w międzyczasie zmieniony (teraz na sprzedaży: {$item->sellable_qty}). Sprawdź i spróbuj ponownie.",
            ]);
        }

        $newQuarantine = $data->newQuarantineQty ?? $item->quarantine_qty;
        if ($data->newSellableQty + $item->reserved_qty > $maxQty) {
            throw ValidationException::withMessages([
                'sellable_qty' => "Ilość na sprzedaży wraz z zarezerwowaną ({$item->reserved_qty}) musi mieścić się w zakresie 0–{$maxQty}.",
            ]);
        }

        $now = $at ?? now();
        $deltaSellable = $data->newSellableQty - $item->sellable_qty;
        $deltaQuarantine = $newQuarantine - $item->quarantine_qty;

        $item->forceFill([
            'sellable_qty' => $data->newSellableQty,
            'quarantine_qty' => $newQuarantine,
            'version' => $item->version + 1,
        ])->save();

        if ($offer !== null && ($deltaSellable !== 0 || $offer->free_qty !== $item->sellable_qty)) {
            $offer->forceFill([
                'free_qty' => $item->sellable_qty,
                'stock_source' => StockSource::Backoffice,
                'stock_synced_at' => $now,
                'version' => $offer->version + 1,
            ])->save();
        }

        StockMovement::create([
            'shop_id' => $shop->id,
            'offer_id' => $offer?->id,
            'stock_item_id' => $item->id,
            'kind' => $kind,
            'delta_free' => $deltaSellable,
            'delta_reserved' => 0,
            'delta_quarantine' => $deltaQuarantine,
            'free_after' => $item->sellable_qty,
            'reserved_after' => $item->reserved_qty,
            'quarantine_after' => $item->quarantine_qty,
            'actor_id' => $actor->id,
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey,
            'occurred_at' => $now,
        ]);

        return $item->refresh();
    }

    /**
     * @return array{0: int, 1: string|null, 2: string|null, 3: string}
     */
    private function validateInput(AdjustStockItemData $data): array
    {
        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxQty = (int) $bounds['max_qty'];

        $reason = $data->reason === null ? null : trim($data->reason);
        $reason = $reason === '' ? null : $reason;
        $idempotencyKey = $data->idempotencyKey === null ? null : trim($data->idempotencyKey);
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;
        $kind = trim($data->kind);

        Validator::make([
            'sellable_qty' => $data->newSellableQty,
            'quarantine_qty' => $data->newQuarantineQty,
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey,
            'kind' => $kind,
        ], [
            'sellable_qty' => ['required', 'integer', 'min:0', 'max:'.$maxQty],
            'quarantine_qty' => ['nullable', 'integer', 'min:0', 'max:'.$maxQty],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
            'kind' => ['required', 'string', 'in:'.StockMovement::KIND_ADJUST.','.StockMovement::KIND_STOCKTAKE],
        ], [], [
            'sellable_qty' => 'ilość na sprzedaży',
            'quarantine_qty' => 'ilość w kwarantannie',
            'reason' => 'powód korekty',
        ])->validate();

        return [$maxQty, $reason, $idempotencyKey, $kind];
    }
}
