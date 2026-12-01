<?php

namespace App\Domain\Shops\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Partia towaru w magazynie sklepu: obsługuje kwarantannę fauny, daty ważności (FEFO) i wycenę strat/remanentu.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $stock_item_id
 * @property int|null $delivery_item_id
 * @property string|null $batch_code
 * @property string|null $origin_doc_ref
 * @property Carbon $received_at
 * @property Carbon|null $expires_at
 * @property int $initial_qty
 * @property int $remaining_sellable_qty
 * @property int $remaining_quarantine_qty
 * @property int $unit_cost_net_grosze
 * @property int $unit_cost_gross_grosze
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read StockItem $stockItem
 * @property-read DeliveryItem|null $deliveryItem
 */
#[Table('shop_stock_batches')]
class StockBatch extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'remaining_sellable_qty' => 0,
        'remaining_quarantine_qty' => 0,
        'unit_cost_net_grosze' => 0,
        'unit_cost_gross_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime:Y-m-d H:i:s.u',
            'expires_at' => 'date',
            'initial_qty' => 'integer',
            'remaining_sellable_qty' => 'integer',
            'remaining_quarantine_qty' => 'integer',
            'unit_cost_net_grosze' => 'integer',
            'unit_cost_gross_grosze' => 'integer',
        ];
    }

    public function totalRemainingQty(): int
    {
        return $this->remaining_sellable_qty + $this->remaining_quarantine_qty;
    }

    /** Partia z datą ważności jest przeterminowana od dnia następnego po `expires_at` (w strefie wyświetlania). */
    public function isExpired(?DateTimeInterface $at = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');
        $today = Carbon::instance($at ?? now())->setTimezone($timezone)->toDateString();

        return $this->expires_at->toDateString() < $today;
    }

    /**
     * Porządek FEFO: najpierw partie z najwcześniejszą datą ważności, potem bez daty ważności (wg przyjęcia i id).
     *
     * @param  Builder<StockBatch>  $query
     */
    public function scopeFefo(Builder $query): void
    {
        $query->orderByRaw('expires_at IS NULL ASC')
            ->orderBy('expires_at')
            ->orderBy('received_at')
            ->orderBy('id');
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return BelongsTo<DeliveryItem, $this> */
    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class, 'delivery_item_id');
    }

    /** @return HasMany<StockLoss, $this> */
    public function losses(): HasMany
    {
        return $this->hasMany(StockLoss::class, 'batch_id')->latest('id');
    }
}
