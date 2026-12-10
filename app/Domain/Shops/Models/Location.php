<?php

namespace App\Domain\Shops\Models;

use App\Domain\Shops\LocationAddress;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Placówka odbioru i opcjonalnego dowozu lokalnego.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string $address
 * @property string|null $postal_code
 * @property bool $hide_street_address
 * @property string $city
 * @property string|null $phone
 * @property string|null $opening_hours
 * @property bool $active
 * @property float|null $latitude
 * @property float|null $longitude
 * @property bool $delivery_enabled
 * @property int|null $delivery_radius_km
 * @property int $delivery_fee_grosze
 * @property int|null $delivery_free_from_grosze
 * @property-read Collection<int, ShippingMethod> $shippingMethods
 * @property-read Collection<int, ShippingMethod> $activeShippingMethods
 */
#[Table('shop_locations')]
#[Fillable([
    'name',
    'address',
    'postal_code',
    'hide_street_address',
    'city',
    'phone',
    'opening_hours',
    'active',
    'latitude',
    'longitude',
    'delivery_enabled',
    'delivery_radius_km',
    'delivery_fee_grosze',
    'delivery_free_from_grosze',
])]
class Location extends Model
{
    protected $attributes = [
        'hide_street_address' => false,
        'delivery_enabled' => false,
        'delivery_fee_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'hide_street_address' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'delivery_enabled' => 'boolean',
            'delivery_radius_km' => 'integer',
            'delivery_fee_grosze' => 'integer',
            'delivery_free_from_grosze' => 'integer',
        ];
    }

    /** Czy placówka ma komplet danych wymaganych dla ofert tylko do odbioru (ulica z numerem, kod NN-NNN, miasto, współrzędne). */
    public function hasCompletePickupAddress(): bool
    {
        return LocationAddress::hasCompletePickupData(
            $this->address,
            $this->postal_code,
            $this->city,
            $this->latitude,
            $this->longitude,
        );
    }

    /** Dowóz jest możliwy wyłącznie wtedy, gdy placówka ma współrzędne, włączony dowóz i dodatni promień. */
    public function offersDelivery(): bool
    {
        return $this->delivery_enabled
            && $this->latitude !== null
            && $this->longitude !== null
            && $this->delivery_radius_km !== null
            && $this->delivery_radius_km > 0;
    }

    /** Opłata za dowóz (w groszach) dla podanej sumy pozycji koszyka/zamówienia. */
    public function deliveryFeeFor(int $itemsSubtotalGrosze): int
    {
        if ($this->delivery_free_from_grosze !== null && $itemsSubtotalGrosze >= $this->delivery_free_from_grosze) {
            return 0;
        }

        return max(0, $this->delivery_fee_grosze);
    }

    /** Czy placówka ma co najmniej jedną aktywną metodę wysyłki kurierskiej. */
    public function offersShipping(): bool
    {
        if ($this->relationLoaded('activeShippingMethods')) {
            return $this->activeShippingMethods->isNotEmpty();
        }

        return $this->activeShippingMethods()->exists();
    }

    /** Najniższa opłata (w groszach) wśród aktywnych metod wysyłki placówki. */
    public function minShippingFeeGrosze(): ?int
    {
        $methods = $this->relationLoaded('activeShippingMethods')
            ? $this->activeShippingMethods
            : $this->activeShippingMethods()->get();

        if ($methods->isEmpty()) {
            return null;
        }

        return max(0, (int) $methods->min('fee_grosze'));
    }

    /** Najniższy dodatni próg darmowej wysyłki (w groszach) wśród aktywnych metod wysyłki placówki. */
    public function minFreeShippingFromGrosze(): ?int
    {
        $methods = $this->relationLoaded('activeShippingMethods')
            ? $this->activeShippingMethods
            : $this->activeShippingMethods()->get();

        $thresholds = [];
        foreach ($methods as $method) {
            if ($method->free_from_grosze !== null && $method->free_from_grosze > 0) {
                $thresholds[] = $method->free_from_grosze;
            }
        }

        return $thresholds === [] ? null : min($thresholds);
    }

    /** Czy placówka ma dane pozwalające na bezpłatny odbiór osobisty. */
    public function offersPickup(): bool
    {
        return $this->active
            && (trim($this->city) !== '' || trim($this->address) !== '' || trim($this->name) !== '');
    }

    /**
     * Najniższy koszt dostawy (w groszach) spośród dostępnych dla oferty metod wysyłki kurierskiej i dowozu lokalnego,
     * liczony istniejącą logiką opłat (`ShippingMethod::feeFor`, `Location::deliveryFeeFor`) dla ceny 1 szt. oferty.
     * Zwraca null, gdy oferta nie ma dostępnej ani wysyłki, ani dowozu.
     */
    public function lowestDeliveryFeeForOffer(bool $canBeShipped, int $itemPriceGrosze): ?int
    {
        $fees = [];

        if ($this->offersDelivery()) {
            $fees[] = $this->deliveryFeeFor($itemPriceGrosze);
        }

        if ($canBeShipped && $this->offersShipping()) {
            $methods = $this->relationLoaded('activeShippingMethods')
                ? $this->activeShippingMethods
                : $this->activeShippingMethods()->get();

            foreach ($methods as $method) {
                $fees[] = $method->feeFor($itemPriceGrosze);
            }
        }

        return $fees === [] ? null : min($fees);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return HasMany<Offer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class, 'location_id');
    }

    /** @return HasMany<ShippingMethod, $this> */
    public function shippingMethods(): HasMany
    {
        return $this->hasMany(ShippingMethod::class, 'location_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** @return HasMany<ShippingMethod, $this> */
    public function activeShippingMethods(): HasMany
    {
        return $this->hasMany(ShippingMethod::class, 'location_id')
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
