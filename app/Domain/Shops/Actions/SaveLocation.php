<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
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

        return DB::transaction(function () use ($shop, $data, $location) {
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
            $this->evaluate->handle($shop);

            return $location;
        });
    }
}
