<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\RecordStocktakeCountData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeCountMode;
use App\Domain\Shops\Models\StocktakeLine;
use App\Domain\Shops\Models\StocktakeState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Zapisuje policzoną ilość pozycji w otwartym spisie z natury (ustawienie ręczne lub dodanie o N, np. +1 po skanie).
 * Porządek blokad: `Shop` → `Stocktake` → `StocktakeLine`.
 */
class RecordStocktakeCount
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
    ) {}

    public function handle(User $actor, Stocktake $stocktake, RecordStocktakeCountData $data): StocktakeLine
    {
        $shop = Shop::findOrFail($stocktake->shop_id);
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxQty = (int) $bounds['max_qty'];

        $note = $data->note === null ? null : trim($data->note);
        $note = $note === '' ? null : $note;
        $minQty = $data->mode === StocktakeCountMode::Increment ? 1 : 0;

        Validator::make([
            'stock_item_id' => $data->stockItemId,
            'qty' => $data->qty,
            'note' => $note,
        ], [
            'stock_item_id' => ['required', 'integer', 'min:1'],
            'qty' => ['required', 'integer', 'min:'.$minQty, 'max:'.$maxQty],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], [
            'qty' => 'ilość policzona',
            'note' => 'uwaga',
        ])->validate();

        return DB::transaction(function () use ($actor, $shop, $stocktake, $data, $maxQty, $note): StocktakeLine {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $lockedStocktake = Stocktake::query()
                ->where('shop_id', $lockedShop->id)
                ->lockForUpdate()
                ->findOrFail($stocktake->id);

            if ($lockedStocktake->state !== StocktakeState::Open) {
                throw ValidationException::withMessages([
                    'stocktake' => 'Można zapisywać ilości wyłącznie w otwartym spisie z natury.',
                ]);
            }

            $line = StocktakeLine::query()
                ->where('shop_id', $lockedShop->id)
                ->where('stocktake_id', $lockedStocktake->id)
                ->where('stock_item_id', $data->stockItemId)
                ->lockForUpdate()
                ->first();

            if ($line === null) {
                throw ValidationException::withMessages([
                    'stock_item_id' => 'Wybrana pozycja kartoteki nie należy do zakresu tego spisu z natury.',
                ]);
            }

            $newQty = $data->mode === StocktakeCountMode::Increment
                ? ($line->counted_qty ?? 0) + $data->qty
                : $data->qty;

            if ($newQty > $maxQty) {
                throw ValidationException::withMessages([
                    'qty' => "Ilość policzona nie może przekraczać limitu {$maxQty}.",
                ]);
            }

            $updates = [
                'counted_qty' => $newQty,
                'valuation_net_grosze' => $newQty * $line->unit_cost_net_grosze,
                'counted_by' => $actor->id,
                'counted_at' => now(),
            ];

            if ($data->updateNote || $data->note !== null) {
                $updates['note'] = $note;
            }

            $line->forceFill($updates)->save();

            return $line->refresh()->load('stockItem');
        });
    }
}
