<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Data\StaleSourceSnapshotException;
use App\Domain\Shops\Data\SyncShopStockBatchData;
use App\Domain\Shops\Data\SyncShopStockBatchResult;
use App\Domain\Shops\Data\SyncShopStockItemData;
use App\Domain\Shops\Data\SyncShopStockItemResult;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\EffectivePrice;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\PriceHistory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Wsadowa synchronizacja stanów magazynowych i cen regularnych ofert przez publiczne API sklepu.
 *
 * - Blokuje oferty rosnąco po `offer_id` (globalny porządek blokad).
 * - Obsługuje tryby `physical_minus_reserved` oraz `explicit_free`.
 * - Waliduje świeżość `source_captured_at`, chroni oferty magazynowe (`stock_source = 'backoffice'`),
 *   utrzymuje historię cen Omnibus (`PriceHistory`) i zapisuje częściowy raport wyników per pozycja.
 */
class SyncShopStockBatch
{
    public function __construct(
        private Settings $settings,
        private PriceHistory $priceHistory,
        private InStockEligibility $inStockEligibility,
        private MerchantVerification $merchants,
        private Catalog $catalog,
        private ?Campaigns $campaigns = null,
    ) {}

    public function handle(ShopApiActor $actor, Shop $shop, SyncShopStockBatchData $data): SyncShopStockBatchResult
    {
        if ($actor->shopId !== $shop->id) {
            throw new AuthorizationException('Token API nie należy do tego sklepu.');
        }

        if (! in_array($data->quantityMode, [
            SyncShopStockBatchData::MODE_PHYSICAL_MINUS_RESERVED,
            SyncShopStockBatchData::MODE_EXPLICIT_FREE,
        ], true)) {
            throw ValidationException::withMessages([
                'quantity_mode' => 'Dozwolone tryby ilości to physical_minus_reserved oraz explicit_free.',
            ]);
        }

        /** @var array<string, mixed> $apiConfig */
        $apiConfig = $this->settings->get(SettingKey::ShopIntegrationApi);
        $maxItems = max(1, (int) ($apiConfig['stock_batch_max_items'] ?? 500));

        if ($data->items === [] || count($data->items) > $maxItems) {
            throw ValidationException::withMessages([
                'items' => "Wsad musi zawierać od 1 do {$maxItems} pozycji.",
            ]);
        }

        $now = now();
        $freshnessMinutes = $this->inStockEligibility->policy()['integration_freshness_minutes'];
        $capturedAt = $data->sourceCapturedAt !== null ? Carbon::instance($data->sourceCapturedAt)->utc() : null;

        if ($capturedAt !== null) {
            if ($capturedAt->lt($now->copy()->subMinutes($freshnessMinutes))) {
                throw new StaleSourceSnapshotException(
                    "Znacznik source_captured_at jest starszy niż próg świeżości ({$freshnessMinutes} min).",
                );
            }
            if ($capturedAt->gt($now->copy()->addSeconds(60))) {
                throw new StaleSourceSnapshotException(
                    'Znacznik source_captured_at wybiega zbyt daleko w przyszłość (maksymalne odchylenie to 60 s).',
                );
            }
        }

        $effectiveSyncedAt = ($capturedAt !== null && $capturedAt->lt($now)) ? $capturedAt : $now;
        $freshUntil = $effectiveSyncedAt->copy()->addMinutes($freshnessMinutes);

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxQty = (int) ($bounds['max_qty'] ?? 1000);
        $maxPrice = (int) ($bounds['max_price_grosze'] ?? 10000000);
        $minPrice = max(1, (int) $this->settings->get(SettingKey::ShopMinPrice));

        return DB::transaction(function () use (
            $actor,
            $shop,
            $data,
            $now,
            $effectiveSyncedAt,
            $freshUntil,
            $maxQty,
            $maxPrice,
            $minPrice,
        ): SyncShopStockBatchResult {
            $lockedShop = Shop::findOrFail($shop->id);
            $merchantVerified = $this->merchants->verifiedByShopIds([$lockedShop->id])[$lockedShop->id] ?? false;
            $shopInStockEligible = $lockedShop->state === ShopState::Active
                && $lockedShop->in_stock_suspended_at === null
                && $merchantVerified;

            $resolvedIds = $this->resolveCandidateOfferIds($lockedShop->id, $data->items);
            $uniqueOfferIds = array_values(array_unique(array_filter($resolvedIds, static fn (?int $id): bool => $id !== null)));
            sort($uniqueOfferIds);

            /** @var array<int, Offer> $lockedOffers */
            $lockedOffers = $uniqueOfferIds === []
                ? []
                : Offer::query()
                    ->with('location')
                    ->where('shop_id', $lockedShop->id)
                    ->whereIn('id', $uniqueOfferIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id')
                    ->all();

            $catalogPresent = $this->loadCatalogPresence($lockedOffers);

            /** @var array<int, true> $processedOfferIds */
            $processedOfferIds = [];
            $results = [];
            $updatedCount = 0;
            $unchangedCount = 0;
            $failedCount = 0;

            foreach ($data->items as $item) {
                $offerId = $resolvedIds[$item->index] ?? null;
                $offer = $offerId !== null ? ($lockedOffers[$offerId] ?? null) : null;

                if ($offer === null) {
                    $failedCount++;
                    $results[] = new SyncShopStockItemResult(
                        index: $item->index,
                        offerId: null,
                        externalSku: $item->externalSku,
                        status: 'failed',
                        errorCode: 'offer_mapping_not_found',
                        message: $item->offerId !== null
                            ? 'Nie znaleziono oferty o podanym offer_id w tym sklepie.'
                            : 'Nie znaleziono oferty dla podanego location_id i external_sku.',
                    );

                    continue;
                }

                $offer->setRelation('shop', $lockedShop);

                if (isset($processedOfferIds[$offer->id])) {
                    $failedCount++;
                    $results[] = new SyncShopStockItemResult(
                        index: $item->index,
                        offerId: $offer->id,
                        externalSku: $offer->external_sku,
                        status: 'failed',
                        errorCode: 'duplicate_offer_in_batch',
                        message: 'Ta oferta występuje wielokrotnie w jednym żądaniu wsadowym.',
                    );

                    continue;
                }

                if ($offer->isManagedByBackoffice()) {
                    $failedCount++;
                    $results[] = new SyncShopStockItemResult(
                        index: $item->index,
                        offerId: $offer->id,
                        externalSku: $offer->external_sku,
                        status: 'failed',
                        errorCode: 'managed_by_backoffice',
                        message: 'Oferta jest powiązana z magazynem Aikwarium (stock_source = backoffice) i nie może być nadpisana przez API.',
                    );

                    continue;
                }

                $qtyResolution = $this->resolveFreeQty($data->quantityMode, $item, $offer, $maxQty);
                if ($qtyResolution['error_code'] !== null) {
                    $failedCount++;
                    $results[] = new SyncShopStockItemResult(
                        index: $item->index,
                        offerId: $offer->id,
                        externalSku: $offer->external_sku,
                        status: 'failed',
                        errorCode: $qtyResolution['error_code'],
                        message: $qtyResolution['message'],
                    );

                    continue;
                }

                $newFreeQty = $qtyResolution['free_qty'];

                if ($item->priceGrosze !== null) {
                    $priceError = $this->validatePrice($offer, $item->priceGrosze, $minPrice, $maxPrice, $now);
                    if ($priceError !== null) {
                        $failedCount++;
                        $results[] = new SyncShopStockItemResult(
                            index: $item->index,
                            offerId: $offer->id,
                            externalSku: $offer->external_sku,
                            status: 'failed',
                            errorCode: $priceError['code'],
                            message: $priceError['message'],
                        );

                        continue;
                    }
                }

                $normalizedEan = null;
                if ($item->hasEan) {
                    $normalizedEan = EanNumber::normalizeBarcode($item->ean);
                    if ($normalizedEan !== null && ! EanNumber::isValidBarcode($normalizedEan)) {
                        $failedCount++;
                        $results[] = new SyncShopStockItemResult(
                            index: $item->index,
                            offerId: $offer->id,
                            externalSku: $offer->external_sku,
                            status: 'failed',
                            errorCode: 'invalid_ean',
                            message: EanNumber::barcodeValidationMessage(),
                        );

                        continue;
                    }
                }

                $processedOfferIds[$offer->id] = true;

                $previousFree = $offer->free_qty;
                $previousPrice = $offer->price_grosze;
                $qtyChanged = $previousFree !== $newFreeQty;
                $priceChanged = $item->priceGrosze !== null && $previousPrice !== $item->priceGrosze;
                $eanChanged = $item->hasEan && $offer->ean !== $normalizedEan;
                $sourceChanged = $offer->stock_source !== StockSource::Integration;

                $updates = [
                    'stock_source' => StockSource::Integration,
                    'stock_synced_at' => $effectiveSyncedAt,
                ];

                if ($qtyChanged) {
                    $updates['free_qty'] = $newFreeQty;
                }

                if ($priceChanged) {
                    $updates['price_grosze'] = $item->priceGrosze;
                    $updates['terms_version'] = $offer->terms_version + 1;
                }

                if ($eanChanged) {
                    $updates['ean'] = $normalizedEan;
                }

                if ($qtyChanged || $priceChanged || $eanChanged || $sourceChanged) {
                    $updates['version'] = $offer->version + 1;
                }

                $offer->forceFill($updates)->save();

                if ($qtyChanged) {
                    StockMovement::create([
                        'shop_id' => $lockedShop->id,
                        'offer_id' => $offer->id,
                        'stock_item_id' => null,
                        'kind' => 'api_sync',
                        'delta_free' => $newFreeQty - $previousFree,
                        'delta_reserved' => 0,
                        'delta_quarantine' => 0,
                        'free_after' => $newFreeQty,
                        'reserved_after' => $offer->reserved_qty,
                        'quarantine_after' => null,
                        'actor_id' => null,
                        'reason' => "Synchronizacja API ({$actor->auditLabel()})",
                        'occurred_at' => $now,
                    ]);
                }

                if ($priceChanged && $offer->state === OfferState::Published) {
                    $this->priceHistory->changeRegular($offer);
                }

                $catalogActive = isset($catalogPresent[$offer->area->value][$offer->legacy_id]);
                $inStock = $this->inStockEligibility->evaluate(
                    offer: $offer,
                    at: $now,
                    catalogActive: $catalogActive,
                    merchantVerified: $merchantVerified,
                )->eligible;

                $status = ($qtyChanged || $priceChanged || $eanChanged) ? 'updated' : 'unchanged';
                if ($status === 'updated') {
                    $updatedCount++;
                } else {
                    $unchangedCount++;
                }

                $results[] = new SyncShopStockItemResult(
                    index: $item->index,
                    offerId: $offer->id,
                    externalSku: $offer->external_sku,
                    status: $status,
                    freeQty: $offer->free_qty,
                    reservedQty: $offer->reserved_qty,
                    priceGrosze: $offer->price_grosze,
                    inStock: $inStock,
                    ean: $offer->ean,
                );
            }

            return new SyncShopStockBatchResult(
                syncedAt: $now,
                freshUntil: $freshUntil,
                shopInStockEligible: $shopInStockEligible,
                updatedCount: $updatedCount,
                unchangedCount: $unchangedCount,
                failedCount: $failedCount,
                results: $results,
            );
        });
    }

    /**
     * @param  list<SyncShopStockItemData>  $items
     * @return array<int, int|null> mapa `item.index => offer_id|null`
     */
    private function resolveCandidateOfferIds(int $shopId, array $items): array
    {
        $directIds = [];
        $skuLocationIds = [];
        $skus = [];

        foreach ($items as $item) {
            if ($item->offerId !== null) {
                $directIds[] = $item->offerId;
            } elseif ($item->locationId !== null && $item->externalSku !== null && trim($item->externalSku) !== '') {
                $skuLocationIds[] = $item->locationId;
                $skus[] = trim($item->externalSku);
            }
        }

        /** @var array<int, int> $validDirectIds */
        $validDirectIds = $directIds === []
            ? []
            : Offer::query()
                ->where('shop_id', $shopId)
                ->whereIn('id', array_values(array_unique($directIds)))
                ->pluck('id', 'id')
                ->all();

        /** @var array<string, int> $byLocationAndSku */
        $byLocationAndSku = [];
        if ($skuLocationIds !== [] && $skus !== []) {
            $rows = Offer::query()
                ->where('shop_id', $shopId)
                ->whereIn('location_id', array_values(array_unique($skuLocationIds)))
                ->whereIn('external_sku', array_values(array_unique($skus)))
                ->get(['id', 'location_id', 'external_sku']);

            foreach ($rows as $row) {
                if ($row->external_sku !== null) {
                    $byLocationAndSku["{$row->location_id}:{$row->external_sku}"] = $row->id;
                }
            }
        }

        $resolved = [];
        foreach ($items as $item) {
            if ($item->offerId !== null) {
                $resolved[$item->index] = $validDirectIds[$item->offerId] ?? null;
            } elseif ($item->locationId !== null && $item->externalSku !== null && trim($item->externalSku) !== '') {
                $key = $item->locationId.':'.trim($item->externalSku);
                $resolved[$item->index] = $byLocationAndSku[$key] ?? null;
            } else {
                $resolved[$item->index] = null;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<int, Offer>  $offers
     * @return array<string, array<string, string>>
     */
    private function loadCatalogPresence(array $offers): array
    {
        $byArea = [];
        foreach ($offers as $offer) {
            $byArea[$offer->area->value][] = $offer->legacy_id;
        }

        $present = [];
        foreach ($byArea as $areaValue => $legacyIds) {
            $present[$areaValue] = $this->catalog->labels(
                Area::from($areaValue),
                array_values(array_unique($legacyIds)),
            );
        }

        return $present;
    }

    /**
     * @return array{free_qty: int, error_code: string|null, message: string|null}
     */
    private function resolveFreeQty(string $mode, SyncShopStockItemData $item, Offer $offer, int $maxQty): array
    {
        if ($mode === SyncShopStockBatchData::MODE_PHYSICAL_MINUS_RESERVED) {
            if ($item->physicalQty === null || $item->physicalQty < 0) {
                return [
                    'free_qty' => 0,
                    'error_code' => 'missing_physical_qty',
                    'message' => 'Tryb physical_minus_reserved wymaga nieujemnego pola physical_qty.',
                ];
            }

            $freeQty = max(0, $item->physicalQty - $offer->reserved_qty);
        } else {
            if ($item->freeQty === null || $item->freeQty < 0) {
                return [
                    'free_qty' => 0,
                    'error_code' => 'missing_free_qty',
                    'message' => 'Tryb explicit_free wymaga nieujemnego pola free_qty.',
                ];
            }

            $freeQty = $item->freeQty;
        }

        if ($freeQty + $offer->reserved_qty > $maxQty) {
            return [
                'free_qty' => 0,
                'error_code' => 'qty_out_of_bounds',
                'message' => "Dostępna ilość wraz z zarezerwowaną ({$offer->reserved_qty}) przekracza limit {$maxQty}.",
            ];
        }

        return ['free_qty' => $freeQty, 'error_code' => null, 'message' => null];
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private function validatePrice(Offer $offer, int $priceGrosze, int $minPrice, int $maxPrice, Carbon $now): ?array
    {
        if ($priceGrosze < $minPrice || $priceGrosze > $maxPrice) {
            return [
                'code' => 'price_out_of_bounds',
                'message' => "Cena musi mieścić się w zakresie od {$minPrice} do {$maxPrice} groszy.",
            ];
        }

        $promoRunningOrScheduled = EffectivePrice::promoActive($offer, $now)
            || ($offer->promo_price_grosze !== null && $offer->promo_to !== null && $offer->promo_to->gt($now));

        if ($promoRunningOrScheduled && $offer->promo_price_grosze !== null && $priceGrosze <= $offer->promo_price_grosze) {
            return [
                'code' => 'price_below_active_promo',
                'message' => 'Cena regularna musi być wyższa od aktywnej ceny promocyjnej oferty.',
            ];
        }

        if ($promoRunningOrScheduled && $offer->promo_price_grosze !== null && $offer->campaign_id !== null) {
            $campaign = ($this->campaigns ?? app(Campaigns::class))->findForShop($offer->campaign_id);
            if ($campaign !== null
                && $campaign->minDiscountPercent !== null
                && ($priceGrosze - $offer->promo_price_grosze) * 100 < $campaign->minDiscountPercent * $priceGrosze
            ) {
                return [
                    'code' => 'price_below_campaign_discount',
                    'message' => "Nowa cena regularna nie spełnia minimalnej obniżki wymaganej przez kampanię ({$campaign->minDiscountPercent}%).",
                ];
            }
        }

        return null;
    }
}
