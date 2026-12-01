<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\OfferImport\ImportRow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy lub aktualizuje metadane pozycji kartoteki magazynowej placówki (katalogowej albo prywatnej z `area = null`).
 * Nadaje bezkolizyjny kod wewnętrzny EAN-13 (`29...`) i opcjonalnie spina pozycję z ofertą w tej samej transakcji.
 * Porządek blokad: `Shop` → `StockItem` → `Offer`.
 */
class SaveStockItem
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private Catalog $catalog,
        private LinkOfferToStockItem $linker,
    ) {}

    public function handle(User $actor, Shop $shop, StockItemData $data, ?StockItem $stockItem = null): StockItem
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        if ($stockItem !== null && $stockItem->shop_id !== $shop->id) {
            throw new AuthorizationException('Pozycja magazynowa należy do innego sklepu.');
        }

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxPrice = (int) $bounds['max_price_grosze'];
        $maxQty = (int) $bounds['max_qty'];

        $name = trim($data->name);
        $variant = trim($data->variant);
        $sku = $data->sku === null ? null : trim($data->sku);
        $sku = $sku === '' ? null : $sku;
        $ean = $data->ean === null ? null : trim($data->ean);
        $ean = $ean === '' ? null : $ean;
        $legacyId = $data->legacyId === null ? null : trim($data->legacyId);
        $legacyId = $legacyId === '' ? null : $legacyId;
        $idempotencyKey = $data->idempotencyKey === null ? null : trim($data->idempotencyKey);
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        Validator::make([
            'name' => $name,
            'variant' => $variant,
            'sku' => $sku,
            'ean' => $ean,
            'retail_price_grosze' => $data->retailPriceGrosze,
            'last_cost_net_grosze' => $data->lastCostNetGrosze,
            'last_cost_gross_grosze' => $data->lastCostGrossGrosze,
            'sellable_qty' => $data->sellableQty,
            'quarantine_qty' => $data->quarantineQty,
            'min_qty' => $data->minQty,
            'idempotency_key' => $idempotencyKey,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'variant' => ['nullable', 'string', 'max:120'],
            'sku' => ['nullable', 'string', 'max:64'],
            'ean' => ['nullable', 'string', 'regex:/^[0-9]{8,14}$/'],
            'retail_price_grosze' => ['required', 'integer', 'min:0', 'max:'.$maxPrice],
            'last_cost_net_grosze' => ['nullable', 'integer', 'min:0', 'max:'.$maxPrice],
            'last_cost_gross_grosze' => ['nullable', 'integer', 'min:0', 'max:'.$maxPrice],
            'sellable_qty' => ['required', 'integer', 'min:0', 'max:'.$maxQty],
            'quarantine_qty' => ['required', 'integer', 'min:0', 'max:'.$maxQty],
            'min_qty' => ['required', 'integer', 'min:0', 'max:'.$maxQty],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [
            'ean.regex' => 'Kod EAN producenta musi składać się z 8 do 14 cyfr.',
        ], [
            'name' => 'nazwa pozycji',
            'variant' => 'wariant',
            'retail_price_grosze' => 'cena detaliczna',
            'sellable_qty' => 'ilość na sprzedaży',
            'quarantine_qty' => 'ilość w kwarantannie',
            'min_qty' => 'stan minimalny',
        ])->validate();

        if (($data->area === null) !== ($legacyId === null)) {
            throw ValidationException::withMessages([
                'legacy_id' => 'Podaj jednocześnie obszar i identyfikator katalogu albo pozostaw oba puste dla pozycji prywatnej.',
            ]);
        }

        if ($stockItem === null && $data->sellableQty + $data->quarantineQty > $maxQty) {
            throw ValidationException::withMessages([
                'sellable_qty' => "Łączna początkowa ilość na sprzedaży i w kwarantannie nie może przekraczać {$maxQty}.",
            ]);
        }

        $variantKey = ImportRow::variantKey($variant);

        return DB::transaction(function () use (
            $actor,
            $shop,
            $data,
            $stockItem,
            $name,
            $variant,
            $variantKey,
            $sku,
            $ean,
            $legacyId,
            $idempotencyKey,
        ): StockItem {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $shop);

            if ($stockItem === null) {
                if ($idempotencyKey !== null) {
                    $existing = StockMovement::where('shop_id', $shop->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();
                    if ($existing !== null) {
                        if ($existing->kind !== 'opening' || $existing->stock_item_id === null) {
                            throw ValidationException::withMessages([
                                'idempotency_key' => 'Ten klucz operacji został już użyty dla innej operacji magazynowej.',
                            ]);
                        }

                        return StockItem::where('shop_id', $shop->id)->findOrFail($existing->stock_item_id);
                    }
                }

                if (! Location::where('shop_id', $shop->id)->whereKey($data->locationId)->where('active', true)->exists()) {
                    throw ValidationException::withMessages(['location_id' => 'Wybierz czynną placówkę swojego sklepu.']);
                }

                if ($data->area !== null && $legacyId !== null && $this->catalog->labels($data->area, [$legacyId]) === []) {
                    throw ValidationException::withMessages(['legacy_id' => 'Wybierz aktywną pozycję z katalogu.']);
                }

                $now = now();
                $item = StockItem::create([
                    'shop_id' => $shop->id,
                    'location_id' => $data->locationId,
                    'area' => $data->area,
                    'legacy_id' => $legacyId,
                    'variant' => $variant,
                    'variant_key' => $variantKey,
                    'name' => $name,
                    'sku' => $sku,
                    'ean' => $ean,
                    'unit' => $data->unit,
                    'vat_rate' => $data->vatRate,
                    'retail_price_grosze' => $data->retailPriceGrosze,
                    'last_cost_net_grosze' => $data->lastCostNetGrosze,
                    'last_cost_gross_grosze' => $data->lastCostGrossGrosze,
                    'sellable_qty' => $data->sellableQty,
                    'quarantine_qty' => $data->quarantineQty,
                    'reserved_qty' => 0,
                    'min_qty' => $data->minQty,
                    'tracks_batches' => $data->tracksBatches,
                    'version' => 1,
                    'active' => $data->active,
                ]);

                $item->forceFill(['internal_ean13' => EanNumber::forStockItem($item->id)])->save();

                StockMovement::create([
                    'shop_id' => $shop->id,
                    'offer_id' => null,
                    'stock_item_id' => $item->id,
                    'kind' => 'opening',
                    'delta_free' => $item->sellable_qty,
                    'delta_reserved' => 0,
                    'delta_quarantine' => $item->quarantine_qty,
                    'free_after' => $item->sellable_qty,
                    'reserved_after' => 0,
                    'quarantine_after' => $item->quarantine_qty,
                    'actor_id' => $actor->id,
                    'reason' => 'Otwarcie pozycji w kartotece magazynowej',
                    'idempotency_key' => $idempotencyKey,
                    'occurred_at' => $now,
                ]);

                if ($data->linkOfferId !== null) {
                    $offer = Offer::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($data->linkOfferId);
                    $this->linker->linkLocked($actor, $shop, $item, $offer);
                }

                return $item->refresh();
            }

            $item = StockItem::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($stockItem->id);
            $linkedOffer = Offer::where('stock_item_id', $item->id)->lockForUpdate()->first();

            if ($linkedOffer !== null) {
                if ($data->area !== $linkedOffer->area || $legacyId !== $linkedOffer->legacy_id) {
                    throw ValidationException::withMessages([
                        'legacy_id' => 'Nie można zmienić powiązania katalogowego pozycji spiętej z ofertą. Najpierw odepnij ofertę.',
                    ]);
                }
                if (! $data->active) {
                    throw ValidationException::withMessages([
                        'active' => 'Nie można dezaktywować pozycji spiętej z ofertą. Najpierw odepnij ofertę.',
                    ]);
                }
            } elseif ($data->area !== null && $legacyId !== null && $this->catalog->labels($data->area, [$legacyId]) === []) {
                throw ValidationException::withMessages(['legacy_id' => 'Wybierz aktywną pozycję z katalogu.']);
            }

            $item->forceFill([
                'area' => $data->area,
                'legacy_id' => $legacyId,
                'variant' => $variant,
                'variant_key' => $variantKey,
                'name' => $name,
                'sku' => $sku,
                'ean' => $ean,
                'internal_ean13' => $item->internal_ean13 ?? EanNumber::forStockItem($item->id),
                'unit' => $data->unit,
                'vat_rate' => $data->vatRate,
                'retail_price_grosze' => $data->retailPriceGrosze,
                'last_cost_net_grosze' => $data->lastCostNetGrosze,
                'last_cost_gross_grosze' => $data->lastCostGrossGrosze,
                'min_qty' => $data->minQty,
                'tracks_batches' => $data->tracksBatches,
                'active' => $data->active,
                'version' => $item->version + 1,
            ])->save();

            if ($data->linkOfferId !== null && $linkedOffer === null) {
                $offer = Offer::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($data->linkOfferId);
                $this->linker->linkLocked($actor, $shop, $item, $offer);
            }

            return $item->refresh();
        });
    }
}
