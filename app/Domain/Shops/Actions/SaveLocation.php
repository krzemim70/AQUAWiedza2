<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\LocationData;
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

/** Placówki odbioru i dowozu lokalnego prowadzi właściciel. Po zmianie sklep w przygotowaniu jest oceniany ponownie. */
class SaveLocation
{
    public function __construct(
        private Access $access,
        private EvaluateShop $evaluate,
        private ?Settings $settings = null,
        private ?ShippingMethodPolicy $shippingPolicy = null,
    ) {}

    public function handle(User $actor, Shop $shop, LocationData $data, ?Location $location = null): Location
    {
        $this->access->authorizeOwner($actor, $shop->id);

        /** @var array<string, mixed> $deliveryBounds */
        $deliveryBounds = ($this->settings ?? app(Settings::class))->get(SettingKey::ShopLocalDelivery);
        $maxRadiusKm = (int) ($deliveryBounds['max_radius_km'] ?? 100);
        $maxFeeGrosze = (int) ($deliveryBounds['max_fee_grosze'] ?? 50000);
        $maxFreeFromGrosze = (int) ($deliveryBounds['max_free_from_grosze'] ?? 1000000);

        Validator::make([
            'name' => $data->name,
            'address' => $data->address,
            'city' => $data->city,
            'phone' => $data->phone,
            'latitude' => $data->latitude,
            'longitude' => $data->longitude,
            'delivery_enabled' => $data->deliveryEnabled,
            'delivery_radius_km' => $data->deliveryRadiusKm,
            'delivery_fee_grosze' => $data->deliveryFeeGrosze,
            'delivery_free_from_grosze' => $data->deliveryFreeFromGrosze,
            'hide_street_address' => $data->hideStreetAddress,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'delivery_enabled' => ['boolean'],
            'delivery_radius_km' => ['nullable', 'integer', 'min:1', "max:{$maxRadiusKm}"],
            'delivery_fee_grosze' => ['required', 'integer', 'min:0', "max:{$maxFeeGrosze}"],
            'delivery_free_from_grosze' => ['nullable', 'integer', 'min:1', "max:{$maxFreeFromGrosze}"],
            'hide_street_address' => ['boolean'],
        ], [
            'latitude.required_with' => 'Podaj obie współrzędne geograficzne placówki (szerokość i długość).',
            'longitude.required_with' => 'Podaj obie współrzędne geograficzne placówki (szerokość i długość).',
            'delivery_radius_km.max' => "Maksymalny dopuszczalny promień dowozu to {$maxRadiusKm} km.",
        ], [
            'latitude' => 'szerokość geograficzna',
            'longitude' => 'długość geograficzna',
            'delivery_radius_km' => 'promień dowozu',
            'delivery_fee_grosze' => 'opłata za dowóz',
            'delivery_free_from_grosze' => 'próg darmowego dowozu',
        ])->validate();

        if ($data->deliveryEnabled) {
            $deliveryErrors = [];
            if ($data->latitude === null || $data->longitude === null) {
                $deliveryErrors['latitude'] = ['Aby włączyć dowóz lokalny, podaj współrzędne geograficzne placówki.'];
            }
            if ($data->deliveryRadiusKm === null || $data->deliveryRadiusKm < 1) {
                $deliveryErrors['delivery_radius_km'] = ['Aby włączyć dowóz lokalny, podaj promień dowozu w kilometrach.'];
            }
            if ($deliveryErrors !== []) {
                throw ValidationException::withMessages($deliveryErrors);
            }
        }

        $normalizedShipping = null;
        if ($data->shippingMethods !== null) {
            $decision = ($this->shippingPolicy ?? app(ShippingMethodPolicy::class))->manage($actor, $shop);
            if ($decision->denied()) {
                throw new AuthorizationException($decision->message() ?? 'Brak uprawnień do zarządzania metodami wysyłki.');
            }
            $normalizedShipping = $this->validateShippingMethods($data->shippingMethods);
        }

        return DB::transaction(function () use ($shop, $data, $location, $normalizedShipping) {
            $location = $location === null ? new Location(['shop_id' => $shop->id]) : Location::where('shop_id', $shop->id)->findOrFail($location->id);
            $location->forceFill(['shop_id' => $shop->id])->fill([
                'name' => $data->name,
                'address' => $data->address,
                'city' => $data->city,
                'phone' => $data->phone,
                'opening_hours' => $data->openingHours,
                'active' => $data->active,
                'latitude' => $data->latitude,
                'longitude' => $data->longitude,
                'delivery_enabled' => $data->deliveryEnabled,
                'delivery_radius_km' => $data->deliveryRadiusKm,
                'delivery_fee_grosze' => $data->deliveryFeeGrosze,
                'delivery_free_from_grosze' => $data->deliveryFreeFromGrosze,
                'hide_street_address' => $data->hideStreetAddress,
            ])->save();

            if ($normalizedShipping !== null) {
                $this->syncShippingMethods($shop, $location, $normalizedShipping);
            }

            $this->evaluate->handle($shop);

            return $location;
        });
    }

    /**
     * @param  list<ShippingMethodData>  $methods
     * @return list<array{id: int|null, name: string, fee_grosze: int, free_from_grosze: int|null, active: bool, sort_order: int}>
     */
    private function validateShippingMethods(array $methods): array
    {
        /** @var array<string, mixed> $shippingBounds */
        $shippingBounds = ($this->settings ?? app(Settings::class))->get(SettingKey::ShopShipping);
        $maxMethods = (int) ($shippingBounds['max_methods_per_location'] ?? 10);
        $maxFeeGrosze = (int) ($shippingBounds['max_fee_grosze'] ?? 50000);
        $maxFreeFromGrosze = (int) ($shippingBounds['max_free_from_grosze'] ?? 1000000);

        $rows = [];
        foreach ($methods as $index => $method) {
            $rows[] = [
                'id' => $method->id,
                'name' => trim($method->name),
                'fee_grosze' => $method->feeGrosze,
                'free_from_grosze' => $method->freeFromGrosze,
                'active' => $method->active,
                'sort_order' => $method->sortOrder > 0 ? $method->sortOrder : $index,
            ];
        }

        Validator::make(['shipping_methods' => $rows], [
            'shipping_methods' => ['array', "max:{$maxMethods}"],
            'shipping_methods.*.id' => ['nullable', 'integer', 'min:1'],
            'shipping_methods.*.name' => ['required', 'string', 'min:2', 'max:120'],
            'shipping_methods.*.fee_grosze' => ['required', 'integer', 'min:0', "max:{$maxFeeGrosze}"],
            'shipping_methods.*.free_from_grosze' => ['nullable', 'integer', 'min:1', "max:{$maxFreeFromGrosze}"],
            'shipping_methods.*.active' => ['boolean'],
            'shipping_methods.*.sort_order' => ['required', 'integer', 'min:0', 'max:65535'],
        ], [
            'shipping_methods.max' => "Placówka może mieć maksymalnie {$maxMethods} metod wysyłki.",
            'shipping_methods.*.fee_grosze.max' => 'Cena wysyłki przekracza dopuszczalny limit.',
            'shipping_methods.*.free_from_grosze.max' => 'Próg darmowej wysyłki przekracza dopuszczalny limit.',
        ], [
            'shipping_methods.*.name' => 'nazwa metody wysyłki',
            'shipping_methods.*.fee_grosze' => 'cena wysyłki',
            'shipping_methods.*.free_from_grosze' => 'próg darmowej wysyłki',
            'shipping_methods.*.sort_order' => 'kolejność',
        ])->validate();

        return $rows;
    }

    /**
     * @param  list<array{id: int|null, name: string, fee_grosze: int, free_from_grosze: int|null, active: bool, sort_order: int}>  $rows
     */
    private function syncShippingMethods(Shop $shop, Location $location, array $rows): void
    {
        $existing = ShippingMethod::where('shop_id', $shop->id)
            ->where('location_id', $location->id)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $keptIds = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if ($id !== null && $existing->has($id)) {
                /** @var ShippingMethod $model */
                $model = $existing->get($id);
                $model->fill([
                    'name' => $row['name'],
                    'fee_grosze' => $row['fee_grosze'],
                    'free_from_grosze' => $row['free_from_grosze'],
                    'active' => $row['active'],
                    'sort_order' => $row['sort_order'],
                ])->save();
                $keptIds[] = $model->id;
            } else {
                $model = new ShippingMethod;
                $model->forceFill([
                    'shop_id' => $shop->id,
                    'location_id' => $location->id,
                ])->fill([
                    'name' => $row['name'],
                    'fee_grosze' => $row['fee_grosze'],
                    'free_from_grosze' => $row['free_from_grosze'],
                    'active' => $row['active'],
                    'sort_order' => $row['sort_order'],
                ])->save();
                $keptIds[] = $model->id;
            }
        }

        $deleteIds = $existing->keys()->diff($keptIds)->all();
        if ($deleteIds !== []) {
            ShippingMethod::where('shop_id', $shop->id)
                ->where('location_id', $location->id)
                ->whereIn('id', $deleteIds)
                ->delete();
        }
    }
}
