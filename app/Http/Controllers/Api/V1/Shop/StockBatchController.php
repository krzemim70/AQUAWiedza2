<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\SyncShopStockBatch;
use App\Domain\Shops\Data\StaleSourceSnapshotException;
use App\Domain\Shops\Data\SyncShopStockBatchData;
use App\Domain\Shops\Data\SyncShopStockItemData;
use App\Domain\Shops\Data\SyncShopStockItemResult;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StockBatchController
{
    public function __construct(
        private SyncShopStockBatch $syncBatch,
        private Settings $settings,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);

        /** @var array<string, mixed> $apiConfig */
        $apiConfig = $this->settings->get(SettingKey::ShopIntegrationApi);
        $maxItems = max(1, (int) ($apiConfig['stock_batch_max_items'] ?? 500));

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'quantity_mode' => ['required', 'string', Rule::in([
                SyncShopStockBatchData::MODE_PHYSICAL_MINUS_RESERVED,
                SyncShopStockBatchData::MODE_EXPLICIT_FREE,
            ])],
            'source_captured_at' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1', "max:{$maxItems}"],
            'items.*' => ['required', 'array'],
            'items.*.offer_id' => ['nullable', 'integer', 'min:1'],
            'items.*.location_id' => ['nullable', 'integer', 'min:1'],
            'items.*.external_sku' => ['nullable', 'string', 'max:64'],
            'items.*.physical_qty' => ['nullable', 'integer', 'min:0'],
            'items.*.free_qty' => ['nullable', 'integer', 'min:0'],
            'items.*.price_grosze' => ['nullable', 'integer', 'min:0'],
            'items.*.ean' => ['nullable', 'string', 'max:32'],
        ]);

        /** @var array<int, array<string, mixed>> $validatedItems */
        $validatedItems = $validated['items'];
        ksort($validatedItems, SORT_NUMERIC);
        $rawItems = array_values($validatedItems);
        $items = [];
        foreach ($rawItems as $index => $row) {
            $items[] = new SyncShopStockItemData(
                index: $index,
                offerId: isset($row['offer_id']) ? (int) $row['offer_id'] : null,
                locationId: isset($row['location_id']) ? (int) $row['location_id'] : null,
                externalSku: isset($row['external_sku']) ? (string) $row['external_sku'] : null,
                physicalQty: array_key_exists('physical_qty', $row) && $row['physical_qty'] !== null ? (int) $row['physical_qty'] : null,
                freeQty: array_key_exists('free_qty', $row) && $row['free_qty'] !== null ? (int) $row['free_qty'] : null,
                priceGrosze: array_key_exists('price_grosze', $row) && $row['price_grosze'] !== null ? (int) $row['price_grosze'] : null,
                ean: array_key_exists('ean', $row) && $row['ean'] !== null ? (string) $row['ean'] : null,
                hasEan: array_key_exists('ean', $row),
            );
        }

        $capturedAt = isset($validated['source_captured_at']) && is_string($validated['source_captured_at'])
            ? Carbon::parse($validated['source_captured_at'])->utc()
            : null;

        try {
            $result = $this->syncBatch->handle(
                actor: $actor,
                shop: $shop,
                data: new SyncShopStockBatchData(
                    quantityMode: (string) $validated['quantity_mode'],
                    sourceCapturedAt: $capturedAt,
                    items: $items,
                ),
            );
        } catch (StaleSourceSnapshotException $e) {
            throw new ShopApiException(422, 'stale_source_snapshot', $e->getMessage());
        }

        return new JsonResponse([
            'data' => [
                'synced_at' => $result->syncedAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'fresh_until' => $result->freshUntil->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'shop_in_stock_eligible' => $result->shopInStockEligible,
                'updated_count' => $result->updatedCount,
                'unchanged_count' => $result->unchangedCount,
                'failed_count' => $result->failedCount,
                'results' => array_map(
                    static fn (SyncShopStockItemResult $item): array => $item->toArray(),
                    $result->results,
                ),
            ],
        ]);
    }
}
