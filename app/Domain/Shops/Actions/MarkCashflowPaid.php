<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Oznacza wpis przychodu lub kosztu jako opłacony (idempotentnie); dla dostawy PZ synchronizuje `Delivery.paid_at`.
 * Globalny porządek blokad: `Shop` → `Delivery` (jeśli dotyczy) → `CashflowEntry`.
 */
class MarkCashflowPaid
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, CashflowEntry $entry, ?DateTimeInterface $paidAt = null): CashflowEntry
    {
        $shop = Shop::findOrFail($entry->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        return DB::transaction(function () use ($actor, $shop, $entry, $paidAt): CashflowEntry {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $effectivePaidAt = $paidAt !== null ? Carbon::instance($paidAt) : now();

            $delivery = null;
            if ($entry->source_type === CashflowEntry::SOURCE_DELIVERY && $entry->source_id !== null) {
                $delivery = Delivery::where('shop_id', $lockedShop->id)
                    ->lockForUpdate()
                    ->find($entry->source_id);
            }

            $locked = CashflowEntry::where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($entry->id);

            if ($locked->paid_at !== null) {
                return $locked;
            }

            $locked->forceFill(['paid_at' => $effectivePaidAt])->save();

            if ($delivery !== null && $delivery->paid_at === null) {
                $delivery->forceFill(['paid_at' => $effectivePaidAt])->save();
            }

            activity()
                ->causedBy($actor)
                ->performedOn($locked)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'category' => $locked->category->value,
                    'amount_gross_grosze' => $locked->amount_gross_grosze,
                ])
                ->log("Oznaczono wpis przepływów #{$locked->id} jako opłacony.");

            return $locked->refresh();
        });
    }
}
