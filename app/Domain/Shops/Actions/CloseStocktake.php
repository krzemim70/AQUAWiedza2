<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\AdjustStockItemData;
use App\Domain\Shops\Data\CloseStocktakeData;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeLine;
use App\Domain\Shops\Models\StocktakeState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Zamyka otwarty spis z natury i rozlicza różnice ruchami korekty `INW` przez `AdjustStockItem::adjustLocked`.
 * Uwzględnia ruchy magazynowe zaszłe w trakcie trwania spisu (sprzedaż z lady, dostawy, zamówienia):
 * `korekta = policzono − (ilość przy otwarciu + ruchy od otwarcia)`.
 * Globalny porządek blokad: `Shop` → `Stocktake` → `StocktakeLine` (asc) → `StockItem` (asc) → `Offer` (asc).
 */
class CloseStocktake
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private AdjustStockItem $adjustStockItem,
    ) {}

    public function handle(User $actor, Stocktake $stocktake, ?CloseStocktakeData $data = null): Stocktake
    {
        $data ??= new CloseStocktakeData;

        $shop = Shop::findOrFail($stocktake->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $note = self::nullableTrim($data->note);
        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        Validator::make([
            'note' => $note,
            'idempotency_key' => $idempotencyKey,
        ], [
            'note' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'note' => 'uwagi końcowe',
        ])->validate();

        return DB::transaction(function () use ($actor, $shop, $stocktake, $data, $note, $idempotencyKey): Stocktake {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            if ($idempotencyKey !== null) {
                $byKey = Stocktake::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('close_idempotency_key', $idempotencyKey)
                    ->first();

                if ($byKey !== null) {
                    if ($byKey->id !== $stocktake->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'Ten klucz operacji został już użyty do zamknięcia innego spisu.',
                        ]);
                    }

                    return $byKey->refresh()->load(['lines.stockItem', 'location', 'opener', 'closer']);
                }
            }

            $lockedStocktake = Stocktake::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($stocktake->id);

            if ($lockedStocktake->state === StocktakeState::Closed) {
                throw ValidationException::withMessages([
                    'stocktake' => 'Ten spis z natury został już zamknięty.',
                ]);
            }

            if ($lockedStocktake->state === StocktakeState::Cancelled) {
                throw ValidationException::withMessages([
                    'stocktake' => 'Anulowanego spisu z natury nie można zamknąć.',
                ]);
            }

            $lines = StocktakeLine::query()
                ->where('shop_id', $lockedShop->id)
                ->where('stocktake_id', $lockedStocktake->id)
                ->orderBy('stock_item_id')
                ->lockForUpdate()
                ->get();

            $uncountedCount = $lines->filter(static fn (StocktakeLine $line): bool => $line->counted_qty === null)->count();
            if ($uncountedCount > 0 && ! $data->treatUncountedAsZero) {
                throw ValidationException::withMessages([
                    'stocktake' => "Nie można zamknąć spisu — pozostało niepoliczonych pozycji: {$uncountedCount}. Policz je albo włącz opcję wyzerowania niepoliczonych.",
                ]);
            }

            $stockItemIds = $lines
                ->pluck('stock_item_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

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

            $movementsByItem = $lockedStocktake->movementsSinceSnapshot($stockItemIds);
            $now = now();
            $adjustedCount = 0;
            $totalValuationNet = 0;
            $reasonText = mb_substr("Inwentaryzacja #{$lockedStocktake->id}: {$lockedStocktake->name}", 0, 255);

            foreach ($lines as $line) {
                $countedQty = $line->counted_qty ?? 0;
                $movementsQty = $movementsByItem[$line->stock_item_id] ?? 0;
                $expectedAtClose = $line->expected_qty + $movementsQty;
                $diffQty = $countedQty - $expectedAtClose;
                $valuationNet = $countedQty * $line->unit_cost_net_grosze;
                $totalValuationNet += $valuationNet;

                $line->forceFill([
                    'counted_qty' => $countedQty,
                    'movements_qty' => $movementsQty,
                    'diff_qty' => $diffQty,
                    'valuation_net_grosze' => $valuationNet,
                    'counted_by' => $line->counted_by ?? $actor->id,
                    'counted_at' => $line->counted_at ?? $now,
                ])->save();

                if ($diffQty === 0) {
                    continue;
                }

                $item = $stockItems[$line->stock_item_id] ?? null;
                if ($item === null) {
                    continue;
                }

                $newSellableQty = $item->sellable_qty + $diffQty;
                if ($newSellableQty < 0) {
                    throw ValidationException::withMessages([
                        'stocktake' => "Korekta dla pozycji „{$item->name}” doprowadziłaby do ujemnego stanu ({$newSellableQty}). Zweryfikuj policzoną ilość i ruchy magazynowe.",
                    ]);
                }

                $this->adjustStockItem->adjustLocked(
                    actor: $actor,
                    shop: $lockedShop,
                    item: $item,
                    offer: $offersByItem[$item->id] ?? null,
                    data: new AdjustStockItemData(
                        expectedVersion: $item->version,
                        newSellableQty: $newSellableQty,
                        newQuarantineQty: $item->quarantine_qty,
                        reason: $reasonText,
                        idempotencyKey: "inw-{$lockedStocktake->id}-item-{$item->id}",
                        kind: StockMovement::KIND_STOCKTAKE,
                    ),
                    at: $now,
                );

                $adjustedCount++;
            }

            $lockedStocktake->forceFill([
                'state' => StocktakeState::Closed,
                'open_shop_id' => null,
                'closed_by' => $actor->id,
                'closed_at' => $now,
                'close_idempotency_key' => $idempotencyKey,
                'note' => $note ?? $lockedStocktake->note,
            ])->save();

            activity()
                ->causedBy($actor)
                ->performedOn($lockedStocktake)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'stocktake_id' => $lockedStocktake->id,
                    'name' => $lockedStocktake->name,
                    'lines_count' => $lines->count(),
                    'adjusted_count' => $adjustedCount,
                    'total_valuation_net_grosze' => $totalValuationNet,
                ])
                ->log("Zamknięto spis z natury „{$lockedStocktake->name}” (skorygowano pozycji: {$adjustedCount}).");

            return $lockedStocktake->refresh()->load(['lines.stockItem', 'location', 'opener', 'closer']);
        });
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
