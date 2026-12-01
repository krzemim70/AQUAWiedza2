<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Odpina ofertę od pozycji magazynowej i przełącza ją z powrotem na ręczne zarządzanie (`stock_source = manual`).
 * Zabronione, dopóki na ofercie lub pozycji magazynowej istnieją aktywne rezerwacje (`reserved_qty > 0`).
 * Porządek blokad: `Shop` → `StockItem` → `Offer`. Powtórzenie na odpiętej ofercie jest idempotentne.
 */
class UnlinkOfferFromStockItem
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Offer $offer): Offer
    {
        $shop = Shop::findOrFail($offer->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        return DB::transaction(function () use ($actor, $shop, $offer): Offer {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $shop);

            $stockItemId = Offer::where('shop_id', $shop->id)->whereKey($offer->id)->value('stock_item_id');
            $stockItem = $stockItemId !== null
                ? StockItem::where('shop_id', $shop->id)->lockForUpdate()->find((int) $stockItemId)
                : null;

            $lockedOffer = Offer::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($offer->id);

            if ($lockedOffer->stock_item_id === null && $lockedOffer->stock_source !== StockSource::Backoffice) {
                return $lockedOffer;
            }

            if ($lockedOffer->reserved_qty > 0 || ($stockItem !== null && $stockItem->reserved_qty > 0)) {
                throw ValidationException::withMessages([
                    'offer' => 'Nie można odpiąć oferty od pozycji magazynowej, dopóki istnieją aktywne rezerwacje.',
                ]);
            }

            $lockedOffer->forceFill([
                'stock_item_id' => null,
                'stock_source' => StockSource::Manual,
                'stock_synced_at' => null,
                'version' => $lockedOffer->version + 1,
            ])->save();

            return $lockedOffer->refresh();
        });
    }
}
