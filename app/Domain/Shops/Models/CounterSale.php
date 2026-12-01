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
 * Dokument sprzedaży stacjonarnej z lady (bez danych osobowych klientów),
 * z wyliczonym podsumowaniem stawek PTU do nabicia na fizyczną kasę fiskalną.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property string $sale_no
 * @property CounterSalePaymentMethod $payment_method
 * @property int $total_gross_grosze
 * @property array<string, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}> $vat_summary
 * @property int $cost_net_grosze
 * @property int $cost_gross_grosze
 * @property int|null $sold_by
 * @property Carbon $sold_at
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $void_reason
 * @property string|null $void_idempotency_key
 * @property string|null $idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read User|null $seller
 * @property-read User|null $voider
 * @property-read Collection<int, CounterSaleItem> $items
 */
#[Table('shop_counter_sales')]
class CounterSale extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'payment_method' => 'cash',
        'total_gross_grosze' => 0,
        'cost_net_grosze' => 0,
        'cost_gross_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'payment_method' => CounterSalePaymentMethod::class,
            'total_gross_grosze' => 'integer',
            'vat_summary' => 'array',
            'cost_net_grosze' => 'integer',
            'cost_gross_grosze' => 'integer',
            'sold_at' => 'datetime:Y-m-d H:i:s.u',
            'voided_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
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

    /** @return BelongsTo<User, $this> */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return HasMany<CounterSaleItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CounterSaleItem::class, 'counter_sale_id')->orderBy('id');
    }
}
