<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** Unieważnia wybrany token API sklepu albo wszystkie tokeny sklepu (wyłącznie właściciel). */
class RevokeShopApiToken
{
    public function __construct(private Access $access) {}

    public function handle(User $actor, Shop $shop, int $tokenId): void
    {
        $this->access->authorizeOwner($actor, $shop->id);

        DB::transaction(function () use ($actor, $shop, $tokenId): void {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeOwner($actor, $lockedShop->id);

            /** @var PersonalAccessToken|null $token */
            $token = $lockedShop->tokens()->whereKey($tokenId)->first();
            if ($token === null) {
                throw ValidationException::withMessages(['token' => 'Nie znaleziono wskazanego tokenu API dla tego sklepu.']);
            }

            $tokenName = $token->name;
            $token->delete();

            activity()
                ->performedOn($lockedShop)
                ->causedBy($actor)
                ->withProperties([
                    'token_id' => $tokenId,
                    'token_name' => $tokenName,
                ])
                ->log('Unieważniono token API sklepu.');
        });
    }

    public function revokeAll(User $actor, Shop $shop): int
    {
        $this->access->authorizeOwner($actor, $shop->id);

        return DB::transaction(function () use ($actor, $shop): int {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeOwner($actor, $lockedShop->id);

            $count = (int) $lockedShop->tokens()->delete();

            activity()
                ->performedOn($lockedShop)
                ->causedBy($actor)
                ->withProperties(['revoked_count' => $count])
                ->log('Unieważniono wszystkie tokeny API sklepu.');

            return $count;
        });
    }
}
