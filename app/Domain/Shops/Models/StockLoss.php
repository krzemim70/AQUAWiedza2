<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rejestr strat magazynowych (śnięcia, przeterminowania, uszkodzenia) — podstawa Protokołu strat (RW).
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property int|null $order_id
 * @property string|null $protocol_no
 * @property Carbon|null $protocol_generated_at
 * @property int $stock_item_id
 * @property int|null $batch_id
 * @property StockLossPool $source_pool
 * @property int $qty
 * @property StockLossReason $reason_code
 * @property string|null $note
 * @property string|null $disposal_note
 * @property int $unit_cost_net_grosze
 * @property int $total_cost_net_grosze
 * @property list<array{batch_id: int|null, batch_code: string|null, origin_doc_ref: string|null, qty: int, unit_cost_net_grosze: int, total_cost_net_grosze: int}>|null $batch_allocations
 * @property int|null $recorded_by
 * @property Carbon $occurred_at
 * @property string|null $idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read Order|null $order
 * @property-read StockItem $stockItem
 * @property-read StockBatch|null $batch
 * @property-read User|null $recorder
 */
#[Table('shop_stock_losses')]
class StockLoss extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'unit_cost_net_grosze' => 0,
        'total_cost_net_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'protocol_generated_at' => 'datetime:Y-m-d H:i:s.u',
            'source_pool' => StockLossPool::class,
            'qty' => 'integer',
            'reason_code' => StockLossReason::class,
            'unit_cost_net_grosze' => 'integer',
            'total_cost_net_grosze' => 'integer',
            'batch_allocations' => 'array',
            'occurred_at' => 'datetime:Y-m-d H:i:s.u',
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

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
