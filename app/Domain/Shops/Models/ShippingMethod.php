<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Metoda wysyłki kurierskiej skonfigurowana przy placówce sklepu (np. Kurier, Paczkomat).
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property string $name
 * @property int $fee_grosze
 * @property int|null $free_from_grosze
 * @property bool $active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location $location
 */
#[Table('shop_shipping_methods')]
#[Fillable([
    'name',
    'fee_grosze',
    'free_from_grosze',
    'active',
    'sort_order',
])]
class ShippingMethod extends Model
{
    protected $attributes = [
        'fee_grosze' => 0,
        'active' => true,
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'fee_grosze' => 'integer',
            'free_from_grosze' => 'integer',
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** Opłata za wysyłkę (w groszach) dla podanej sumy pozycji grupy sklepu. */
    public function feeFor(int $itemsSubtotalGrosze): int
    {
        if ($this->free_from_grosze !== null && $itemsSubtotalGrosze >= $this->free_from_grosze) {
            return 0;
        }

        return max(0, $this->fee_grosze);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
