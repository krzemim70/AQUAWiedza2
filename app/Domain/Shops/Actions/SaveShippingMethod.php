<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Policies\ShippingMethodPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Zapisuje (tworzy lub aktualizuje) metodę wysyłki kurierskiej przy wskazanej placówce sklepu. */
class SaveShippingMethod
{
    public function __construct(
        private ShippingMethodPolicy $policy,
        private Settings $settings,
    ) {}

    public function handle(
        User $actor,
        Shop $shop,
        Location $location,
        ShippingMethodData $data,
        ?ShippingMethod $method = null,
    ): ShippingMethod {
        $decision = $method === null
            ? $this->policy->manage($actor, $shop)
            : $this->policy->update($actor, $method);
        if ($decision->denied()) {
            throw new AuthorizationException($decision->message() ?? 'Brak uprawnień do zarządzania metodami wysyłki.');
        }

        if ($location->shop_id !== $shop->id) {
            throw new AuthorizationException('Placówka nie należy do wskazanego sklepu.');
        }
        if ($method !== null && ($method->shop_id !== $shop->id || $method->location_id !== $location->id)) {
            throw new AuthorizationException('Metoda wysyłki nie należy do wskazanej placówki.');
        }

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopShipping);
        $maxMethods = (int) ($bounds['max_methods_per_location'] ?? 10);
        $maxFeeGrosze = (int) ($bounds['max_fee_grosze'] ?? 50000);
        $maxFreeFromGrosze = (int) ($bounds['max_free_from_grosze'] ?? 1000000);

        $name = trim($data->name);
        Validator::make([
            'name' => $name,
            'fee_grosze' => $data->feeGrosze,
            'free_from_grosze' => $data->freeFromGrosze,
            'active' => $data->active,
            'sort_order' => $data->sortOrder,
        ], [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'fee_grosze' => ['required', 'integer', 'min:0', "max:{$maxFeeGrosze}"],
            'free_from_grosze' => ['nullable', 'integer', 'min:1', "max:{$maxFreeFromGrosze}"],
            'active' => ['boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:65535'],
        ], [
            'fee_grosze.max' => 'Cena wysyłki przekracza dopuszczalny limit.',
            'free_from_grosze.max' => 'Próg darmowej wysyłki przekracza dopuszczalny limit.',
        ], [
            'name' => 'nazwa metody wysyłki',
            'fee_grosze' => 'cena wysyłki',
            'free_from_grosze' => 'próg darmowej wysyłki',
            'sort_order' => 'kolejność',
        ])->validate();

        return DB::transaction(function () use ($shop, $location, $name, $data, $method, $maxMethods): ShippingMethod {
            $lockedLocation = Location::where('shop_id', $shop->id)->lockForUpdate()->findOrFail($location->id);

            if ($method === null) {
                $existingCount = ShippingMethod::where('location_id', $lockedLocation->id)->count();
                if ($existingCount >= $maxMethods) {
                    throw ValidationException::withMessages([
                        'shipping_methods' => "Placówka może mieć maksymalnie {$maxMethods} metod wysyłki.",
                    ]);
                }

                $target = new ShippingMethod;
                $target->forceFill([
                    'shop_id' => $shop->id,
                    'location_id' => $lockedLocation->id,
                ]);
            } else {
                $target = ShippingMethod::where('shop_id', $shop->id)
                    ->where('location_id', $lockedLocation->id)
                    ->lockForUpdate()
                    ->findOrFail($method->id);
            }

            $target->fill([
                'name' => $name,
                'fee_grosze' => $data->feeGrosze,
                'free_from_grosze' => $data->freeFromGrosze,
                'active' => $data->active,
                'sort_order' => $data->sortOrder,
            ])->save();

            return $target->refresh();
        });
    }
}
