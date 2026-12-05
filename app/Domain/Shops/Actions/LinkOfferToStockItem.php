<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Powiązuje ofertę sklepu `1:1` z pozycją kartoteki magazynowej (`stock_source = backoffice`).
 * Porządek blokad: `Shop` → `StockItem` → `Offer`. Powtórzenie dla już spiętej pary jest idempotentne.
 */
class LinkOfferToStockItem
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
    ) {}

    public function handle(User $actor, StockItem $stockItem, Offer $offer): Offer
    {
        if ($stockItem->shop_id !== $offer->shop_id) {
            throw new AuthorizationException('Oferta należy do innego sklepu.');
        }

        $shop = Shop::findOrFail($stockItem->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        return DB::transaction(function () use ($actor, $shop, $stockItem, $offer): Offer {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $shop);

            $item = StockItem::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($stockItem->id);
            $lockedOffer = Offer::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($offer->id);

            return $this->linkLocked($actor, $shop, $item, $lockedOffer);
        });
    }

    /**
     * Spina już zablokowane wiersze `Shop` → `StockItem` → `Offer` wewnątrz otwartej transakcji.
     */
    public function linkLocked(User $actor, Shop $shop, StockItem $item, Offer $offer): Offer
    {
        if ($offer->stock_item_id === $item->id && $offer->stock_source === StockSource::Backoffice) {
            return $offer;
        }

        if ($item->isPrivate()) {
            throw ValidationException::withMessages([
                'stock_item_id' => 'Prywatna pozycja magazynowa spoza katalogu nie może zostać powiązana z ofertą publiczną.',
            ]);
        }
        if (! $item->active) {
            throw ValidationException::withMessages([
                'stock_item_id' => 'Nieaktywna pozycja magazynowa nie może zostać powiązana z ofertą.',
            ]);
        }
        if ($offer->location_id !== $item->location_id) {
            throw ValidationException::withMessages([
                'offer_id' => 'Oferta i pozycja magazynowa muszą należeć do tej samej placówki.',
            ]);
        }
        if ($offer->area !== $item->area || $offer->legacy_id !== $item->legacy_id) {
            throw ValidationException::withMessages([
                'offer_id' => 'Oferta i pozycja magazynowa muszą dotyczyć tego samego rekordu katalogu.',
            ]);
        }
        if ($offer->stock_item_id !== null && $offer->stock_item_id !== $item->id) {
            throw ValidationException::withMessages([
                'offer_id' => 'Ta oferta jest już powiązana z inną pozycją magazynową.',
            ]);
        }
        if (Offer::where('stock_item_id', $item->id)->where('id', '!=', $offer->id)->exists()) {
            throw ValidationException::withMessages([
                'stock_item_id' => 'Ta pozycja magazynowa jest już powiązana z inną ofertą.',
            ]);
        }
        if ($offer->reserved_qty > 0 || $item->reserved_qty > 0) {
            throw ValidationException::withMessages([
                'offer_id' => 'Nie można powiązać oferty z magazynem, dopóki istnieją aktywne rezerwacje.',
            ]);
        }

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxQty = (int) $bounds['max_qty'];
        if ($item->sellable_qty + $offer->reserved_qty > $maxQty) {
            throw ValidationException::withMessages([
                'sellable_qty' => "Ilość na sprzedaży wraz z zarezerwowaną ({$offer->reserved_qty}) przekracza limit {$maxQty}.",
            ]);
        }

        $now = now();
        $deltaFree = $item->sellable_qty - $offer->free_qty;

        $updates = [
            'stock_item_id' => $item->id,
            'stock_source' => StockSource::Backoffice,
            'stock_synced_at' => $now,
            'free_qty' => $item->sellable_qty,
            'version' => $offer->version + 1,
        ];

        $inheritedEan = EanNumber::normalizeBarcode($item->ean);
        if ($offer->ean === null && $inheritedEan !== null && EanNumber::isValidBarcode($inheritedEan)) {
            $updates['ean'] = $inheritedEan;
        }

        $offer->forceFill($updates)->save();

        StockMovement::create([
            'shop_id' => $shop->id,
            'offer_id' => $offer->id,
            'stock_item_id' => $item->id,
            'kind' => 'link',
            'delta_free' => $deltaFree,
            'delta_reserved' => 0,
            'delta_quarantine' => 0,
            'free_after' => $offer->free_qty,
            'reserved_after' => $offer->reserved_qty,
            'quarantine_after' => $item->quarantine_qty,
            'actor_id' => $actor->id,
            'reason' => "Powiązanie z pozycją magazynową #{$item->id}",
            'occurred_at' => $now,
        ]);

        return $offer->refresh();
    }
}
