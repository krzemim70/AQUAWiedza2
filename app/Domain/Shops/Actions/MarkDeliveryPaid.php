<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Oznacza fakturę dostawy PZ jako opłaconą (idempotentnie).
 * Porządek blokad: `Shop` → `Delivery`.
 */
class MarkDeliveryPaid
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    public function handle(User $actor, Delivery $delivery): Delivery
    {
        $shop = Shop::findOrFail($delivery->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        return DB::transaction(function () use ($actor, $shop, $delivery): Delivery {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $locked = Delivery::where('shop_id', $lockedShop->id)->lockForUpdate()->findOrFail($delivery->id);
            if ($locked->paid_at !== null) {
                return $locked;
            }

            $locked->forceFill(['paid_at' => now()])->save();

            ($this->cashflow ?? app(CashflowRecorder::class))->markDeliveryPaid($locked, $actor->id);

            activity()
                ->causedBy($actor)
                ->performedOn($locked)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'doc_number' => $locked->doc_number,
                ])
                ->log("Oznaczono dostawę PZ {$locked->doc_number} jako opłaconą.");

            return $locked->refresh();
        });
    }
}
