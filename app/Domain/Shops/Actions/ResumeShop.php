<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Events\LocationActivated;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\OfferAvailability;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Wznowienie wraca do aktywnego (po pierwszej aktywacji) albo do przygotowania. */
class ResumeShop
{
    public function __construct(private EvaluateShop $evaluate) {}

    public function handle(User $admin, Shop $shop, string $reason): Shop
    {
        Gate::forUser($admin)->authorize('manage-users');

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Podaj powód wznowienia.']);
        }

        return DB::transaction(function () use ($admin, $shop, $reason) {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            if ($shop->state !== ShopState::Suspended) {
                throw ValidationException::withMessages(['shop' => 'Ten sklep nie jest wstrzymany.']);
            }
            if (! $shop->members()->where('role', MemberRole::Owner)->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['shop' => 'Przed wznowieniem przypisz sklepowi właściciela.']);
            }

            $resumedActive = $shop->activated_at !== null;
            $shop->forceFill(['state' => $resumedActive ? ShopState::Active : ShopState::Preparation])->save();
            activity()->performedOn($shop)->causedBy($admin)->withProperties(['reason' => $reason])->log('Wznowiono działalność sklepu.');

            if ($resumedActive) {
                $activeLocations = Location::query()
                    ->where('shop_id', $shop->id)
                    ->where('active', true)
                    ->get(['id', 'city']);

                foreach ($activeLocations as $location) {
                    $cityKey = OfferAvailability::cityKey($location->city);
                    if ($cityKey === null) {
                        continue;
                    }
                    $event = new LocationActivated(
                        shopId: $shop->id,
                        shopName: $shop->name,
                        shopSlug: $shop->slug,
                        locationId: $location->id,
                        city: trim($location->city),
                        cityKey: $cityKey,
                    );
                    DB::afterCommit(static fn () => event($event));
                }
            }

            return $this->evaluate->handle($shop);
        });
    }
}
