<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Placówka odbioru i opcjonalnego dowozu lokalnego.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string $address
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
 */
#[Table('shop_locations')]
#[Fillable([
    'name',
    'address',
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

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
