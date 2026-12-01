<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Nagłówek dokumentu przyjęcia dostawy (PZ) w magazynie placówki sklepu.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property int|null $supplier_id
 * @property string $doc_number
 * @property string|null $ksef_ref
 * @property Carbon $issued_on
 * @property Carbon $received_at
 * @property Carbon|null $due_on
 * @property Carbon|null $paid_at
 * @property int $total_net_grosze
 * @property int $total_gross_grosze
 * @property DeliverySource $source
 * @property string|null $note
 * @property int|null $received_by
 * @property string|null $idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read Supplier|null $supplier
 * @property-read User|null $receiver
 * @property-read Collection<int, DeliveryItem> $items
 */
#[Table('shop_deliveries')]
class Delivery extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'total_net_grosze' => 0,
        'total_gross_grosze' => 0,
        'source' => 'manual',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'received_at' => 'datetime:Y-m-d H:i:s.u',
            'due_on' => 'date',
            'paid_at' => 'datetime:Y-m-d H:i:s.u',
            'total_net_grosze' => 'integer',
            'total_gross_grosze' => 'integer',
            'source' => DeliverySource::class,
        ];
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

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<DeliveryItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(DeliveryItem::class, 'delivery_id')->orderBy('id');
    }
}
