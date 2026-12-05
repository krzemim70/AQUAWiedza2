<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\OpenStocktakeData;
use App\Domain\Shops\Models\DeliveryItem;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeLine;
use App\Domain\Shops\Models\StocktakeScope;
use App\Domain\Shops\Models\StocktakeState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Otwiera nowy spis z natury w sklepie i utrwala migawkę ilości księgowych (`sellable_qty`)
 * oraz cen zakupu netto z ostatniej partii/dostawy dla pozycji z wybranego zakresu.
 * Wymusza niezmiennik „jeden otwarty spis na sklep” (blokada `Shop` + `UNIQUE(open_shop_id)`).
 * Porządek blokad: `Shop` → `StockItem` (rosnąco po id).
 */
class OpenStocktake
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Shop $shop, OpenStocktakeData $data): Stocktake
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $name = trim($data->name);
        $note = self::nullableTrim($data->note);
        $idempotencyKey = self::nullableTrim($data->idempotencyKey);
        $categories = array_values(array_unique(array_map(
            static fn (string $cat): string => trim($cat),
            $data->categories,
        )));

        Validator::make([
            'name' => $name,
            'location_id' => $data->locationId,
            'categories' => $categories,
            'note' => $note,
            'idempotency_key' => $idempotencyKey,
        ], [
            'name' => ['required', 'string', 'max:120'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'categories' => $data->scope === StocktakeScope::Categories
                ? ['required', 'array', 'min:1']
                : ['array'],
            'categories.*' => ['required', 'string', Rule::in(StocktakeScope::allowedCategoryKeys()), 'distinct'],
            'note' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'name' => 'nazwa spisu',
            'location_id' => 'placówka',
            'categories' => 'kategorie spisu',
            'note' => 'uwagi',
        ])->validate();

        $stocktakeDate = Carbon::instance($data->stocktakeDate)->toDateString();

        return DB::transaction(function () use (
            $actor,
            $shop,
            $data,
            $name,
            $note,
            $idempotencyKey,
            $categories,
            $stocktakeDate,
        ): Stocktake {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            if ($idempotencyKey !== null) {
                $existing = Stocktake::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->with(['lines.stockItem', 'location', 'opener', 'closer'])
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $open = Stocktake::query()
                ->where('shop_id', $lockedShop->id)
                ->where('state', StocktakeState::Open->value)
                ->first();

            if ($open !== null) {
                throw ValidationException::withMessages([
                    'stocktake' => "W tym sklepie jest już otwarty spis z natury („{$open->name}”). Zamknij go lub anuluj przed otwarciem kolejnego.",
                ]);
            }

            if (
                $data->locationId !== null
                && ! Location::where('shop_id', $lockedShop->id)->whereKey($data->locationId)->exists()
            ) {
                throw ValidationException::withMessages([
                    'location_id' => 'Wybrana placówka nie należy do tego sklepu.',
                ]);
            }

            $itemsQuery = StockItem::query()
                ->where('shop_id', $lockedShop->id)
                ->where(static function (Builder $query): void {
                    $query->where('active', true)->orWhere('sellable_qty', '>', 0);
                });

            if ($data->locationId !== null) {
                $itemsQuery->where('location_id', $data->locationId);
            }

            if ($data->scope === StocktakeScope::Categories) {
                $includePrivate = in_array(StocktakeScope::CATEGORY_PRIVATE, $categories, true);
                $areas = array_values(array_diff($categories, [StocktakeScope::CATEGORY_PRIVATE]));

                $itemsQuery->where(static function (Builder $query) use ($areas, $includePrivate): void {
                    if ($areas !== []) {
                        $query->whereIn('area', $areas);
                    }
                    if ($includePrivate) {
                        if ($areas !== []) {
                            $query->orWhereNull('area');
                        } else {
                            $query->whereNull('area');
                        }
                    }
                });
            }

            $items = $itemsQuery->orderBy('id')->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope' => 'Brak pozycji magazynowych w wybranym zakresie spisu.',
                ]);
            }

            $stockItemIds = $items->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();
            $lastMovementId = (int) (StockMovement::where('shop_id', $lockedShop->id)->max('id') ?? 0);
            $unitCosts = $this->resolveUnitCostsNet($lockedShop->id, $stockItemIds);

            $now = now();
            $stocktake = Stocktake::create([
                'shop_id' => $lockedShop->id,
                'location_id' => $data->locationId,
                'name' => $name,
                'state' => StocktakeState::Open,
                'open_shop_id' => $lockedShop->id,
                'stocktake_date' => $stocktakeDate,
                'scope_type' => $data->scope,
                'scope_categories' => $data->scope === StocktakeScope::Categories ? $categories : null,
                'snapshot_at' => $now,
                'snapshot_last_movement_id' => $lastMovementId,
                'opened_by' => $actor->id,
                'opened_at' => $now,
                'note' => $note,
                'idempotency_key' => $idempotencyKey,
            ]);

            foreach ($items as $item) {
                $unitCost = $unitCosts[$item->id] ?? ($item->last_cost_net_grosze ?? 0);

                StocktakeLine::create([
                    'shop_id' => $lockedShop->id,
                    'stocktake_id' => $stocktake->id,
                    'stock_item_id' => $item->id,
                    'expected_qty' => $item->sellable_qty,
                    'counted_qty' => null,
                    'movements_qty' => 0,
                    'diff_qty' => 0,
                    'unit_cost_net_grosze' => max(0, $unitCost),
                    'valuation_net_grosze' => 0,
                ]);
            }

            activity()
                ->causedBy($actor)
                ->performedOn($stocktake)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'location_id' => $stocktake->location_id,
                    'name' => $stocktake->name,
                    'stocktake_date' => $stocktakeDate,
                    'scope_type' => $stocktake->scope_type->value,
                    'scope_categories' => $stocktake->scope_categories,
                    'items_count' => $items->count(),
                ])
                ->log("Otwarto spis z natury „{$stocktake->name}”.");

            return $stocktake->refresh()->load(['lines.stockItem', 'location', 'opener', 'closer']);
        });
    }

    /**
     * Pobiera ostatnią jednostkową cenę zakupu netto dla pozycji: z najnowszej partii, potem z ostatniej dostawy.
     *
     * @param  list<int>  $stockItemIds
     * @return array<int, int>
     */
    private function resolveUnitCostsNet(int $shopId, array $stockItemIds): array
    {
        $costs = [];

        foreach (StockBatch::query()
            ->where('shop_id', $shopId)
            ->whereIn('stock_item_id', $stockItemIds)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get(['stock_item_id', 'unit_cost_net_grosze']) as $batch) {
            if (! array_key_exists($batch->stock_item_id, $costs)) {
                $costs[$batch->stock_item_id] = $batch->unit_cost_net_grosze;
            }
        }

        $missing = array_values(array_diff($stockItemIds, array_keys($costs)));
        if ($missing !== []) {
            foreach (DeliveryItem::query()
                ->where('shop_id', $shopId)
                ->whereIn('stock_item_id', $missing)
                ->orderByDesc('id')
                ->get(['stock_item_id', 'unit_cost_net_grosze']) as $deliveryItem) {
                if (! array_key_exists($deliveryItem->stock_item_id, $costs)) {
                    $costs[$deliveryItem->stock_item_id] = $deliveryItem->unit_cost_net_grosze;
                }
            }
        }

        return $costs;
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
