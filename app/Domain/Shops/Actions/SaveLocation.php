<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Events\LocationActivated;
use App\Domain\Shops\LocationAddress;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\OfferAvailability;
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

        $postalCode = LocationAddress::normalizePostalCode($data->postalCode);

        Validator::make([
            'name' => $data->name,
            'address' => $data->address,
            'postal_code' => $postalCode,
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
            'postal_code' => ['nullable', 'string', 'regex:/^\d{2}-\d{3}$/'],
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
            'postal_code.regex' => 'Podaj kod pocztowy w formacie NN-NNN (np. 31-019).',
            'latitude.required_with' => 'Podaj obie współrzędne geograficzne placówki (szerokość i długość).',
            'longitude.required_with' => 'Podaj obie współrzędne geograficzne placówki (szerokość i długość).',
            'delivery_radius_km.max' => "Maksymalny dopuszczalny promień dowozu to {$maxRadiusKm} km.",
        ], [
            'postal_code' => 'kod pocztowy',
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

        if ($data->active && $location !== null && $this->hasPickupOnlyOffers($location, $normalizedShipping)) {
            $pickupErrors = [];
            if (! LocationAddress::hasBuildingNumber($data->address)) {
                $pickupErrors['address'] = ['Placówka z ofertami tylko do odbioru musi mieć pełny adres z numerem budynku.'];
            }
            if (! LocationAddress::isValidPostalCode($postalCode)) {
                $pickupErrors['postal_code'] = ['Placówka z ofertami tylko do odbioru wymaga kodu pocztowego w formacie NN-NNN.'];
            }
            if ($data->latitude === null || $data->longitude === null) {
                $pickupErrors['latitude'] = ['Placówka z ofertami tylko do odbioru wymaga podania współrzędnych geograficznych.'];
            }
            if ($pickupErrors !== []) {
                throw ValidationException::withMessages($pickupErrors);
            }
        }

        return DB::transaction(function () use ($shop, $data, $location, $normalizedShipping, $postalCode) {
            $wasShopActive = $shop->state === ShopState::Active;
            $existing = $location === null ? null : Location::where('shop_id', $shop->id)->findOrFail($location->id);
            $wasActive = $existing !== null && $existing->active;
            $previousCityKey = $existing !== null ? OfferAvailability::cityKey($existing->city) : null;

            $location = $existing ?? new Location(['shop_id' => $shop->id]);
            $location->forceFill(['shop_id' => $shop->id])->fill([
                'name' => $data->name,
                'address' => $data->address,
                'postal_code' => $postalCode,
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

            $evaluatedShop = $this->evaluate->handle($shop);
            $cityKey = OfferAvailability::cityKey($location->city);

            if (
                $wasShopActive
                && $evaluatedShop->state === ShopState::Active
                && $location->active
                && $cityKey !== null
                && (! $wasActive || $previousCityKey !== $cityKey)
            ) {
                $event = new LocationActivated(
                    shopId: $evaluatedShop->id,
                    shopName: $evaluatedShop->name,
                    shopSlug: $evaluatedShop->slug,
                    locationId: $location->id,
                    city: trim($location->city),
                    cityKey: $cityKey,
                );
                DB::afterCommit(static fn () => event($event));
            }

            return $location;
        });
    }

    /**
     * @param  list<array{id: int|null, name: string, fee_grosze: int, free_from_grosze: int|null, active: bool, sort_order: int}>|null  $normalizedShipping
     */
    private function hasPickupOnlyOffers(Location $location, ?array $normalizedShipping): bool
    {
        $offers = Offer::query()
            ->where('location_id', $location->id)
            ->where('state', '!=', OfferState::Withdrawn->value)
            ->where('valid_to', '>', now())
            ->get(['id', 'area', 'shippable']);

        if ($offers->isEmpty()) {
            return false;
        }

        $willOfferShipping = $normalizedShipping !== null
            ? collect($normalizedShipping)->contains(static fn (array $row): bool => $row['active'])
            : $location->offersShipping();

        if (! $willOfferShipping) {
            return true;
        }

        return $offers->contains(static fn (Offer $offer): bool => ! $offer->canBeShipped());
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
