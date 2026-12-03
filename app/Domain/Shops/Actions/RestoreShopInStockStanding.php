<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Ręczne przywrócenie statusu ofert „Na stanie” przez operatora (`/admin`) po przeglądzie przyczyn anulowań.
 * Ustawia `in_stock_restored_at = now()`, dzięki czemu sklep nie zostaje ponownie zawieszony przed kolejnym nowym anulowaniem.
 */
class RestoreShopInStockStanding
{
    public function handle(User $admin, Shop $shop, string $reason): Shop
    {
        Gate::forUser($admin)->authorize('manage-users');

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Podaj uzasadnienie przywrócenia statusu „Na stanie” (do 255 znaków).']);
        }

        return DB::transaction(function () use ($admin, $shop, $reason): Shop {
            $locked = Shop::lockForUpdate()->findOrFail($shop->id);
            if ($locked->in_stock_suspended_at === null) {
                throw ValidationException::withMessages(['shop' => 'Ten sklep nie ma zawieszonego statusu ofert „Na stanie”.']);
            }

            $previousReason = $locked->in_stock_suspension_reason;

            $locked->forceFill([
                'in_stock_suspended_at' => null,
                'in_stock_suspension_reason' => null,
                'in_stock_restored_at' => now(),
            ])->save();

            activity()
                ->performedOn($locked)
                ->causedBy($admin)
                ->withProperties([
                    'reason' => $reason,
                    'previous_suspension_reason' => $previousReason,
                ])
                ->log('Przywrócono status ofert „Na stanie” sklepu po przeglądzie operatora.');

            app(EnqueueShopWebhook::class)->forInStockStatusChanged($locked, false, $reason);

            return $locked->refresh();
        });
    }
}
