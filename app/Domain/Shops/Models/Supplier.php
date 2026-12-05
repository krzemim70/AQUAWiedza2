<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Kartoteka hurtowni lub hodowcy sklepu (dane w reżimie powierzenia art. 28 RODO).
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property string|null $nip
 * @property string|null $email
 * @property string|null $phone
 * @property int $default_payment_days
 * @property bool $active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 */
#[Table('shop_suppliers')]
class Supplier extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'default_payment_days' => 14,
        'active' => true,
    ];

    protected function casts(): array
    {
        return [
            'default_payment_days' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'supplier_id')->latest('received_at');
    }

    /** @return HasMany<SupplierItemMapping, $this> */
    public function itemMappings(): HasMany
    {
        return $this->hasMany(SupplierItemMapping::class, 'supplier_id');
    }
}
