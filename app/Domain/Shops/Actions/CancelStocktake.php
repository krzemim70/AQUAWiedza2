<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\CancelStocktakeData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Anuluje otwarty spis z natury bez modyfikacji stanów magazynowych i ofert.
 * Zwalnia blokadę jednego otwartego spisu na sklep (`open_shop_id = null`).
 */
class CancelStocktake
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Stocktake $stocktake, ?CancelStocktakeData $data = null): Stocktake
    {
        $data ??= new CancelStocktakeData;

        $shop = Shop::findOrFail($stocktake->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $reason = $data->reason === null ? null : trim($data->reason);
        $reason = $reason === '' ? null : $reason;

        Validator::make([
            'reason' => $reason,
        ], [
            'reason' => ['nullable', 'string', 'max:500'],
        ], [], [
            'reason' => 'powód anulowania',
        ])->validate();

        return DB::transaction(function () use ($actor, $shop, $stocktake, $reason): Stocktake {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $lockedStocktake = Stocktake::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($stocktake->id);

            if ($lockedStocktake->state === StocktakeState::Cancelled) {
                return $lockedStocktake->refresh();
            }

            if ($lockedStocktake->state === StocktakeState::Closed) {
                throw ValidationException::withMessages([
                    'stocktake' => 'Zamkniętego spisu z natury nie można anulować.',
                ]);
            }

            $lockedStocktake->forceFill([
                'state' => StocktakeState::Cancelled,
                'open_shop_id' => null,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'note' => $reason ?? $lockedStocktake->note,
            ])->save();

            activity()
                ->causedBy($actor)
                ->performedOn($lockedStocktake)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'stocktake_id' => $lockedStocktake->id,
                    'name' => $lockedStocktake->name,
                    'reason' => $reason,
                ])
                ->log("Anulowano spis z natury „{$lockedStocktake->name}”.");

            return $lockedStocktake->refresh();
        });
    }
}
