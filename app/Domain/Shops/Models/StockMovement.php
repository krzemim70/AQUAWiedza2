<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Historia dostępnej, zarezerwowanej i kwarantannowej ilości; zaczyna się od stanu otwarcia.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $offer_id
 * @property int|null $stock_item_id
 * @property string $kind
 * @property int $delta_free
 * @property int $delta_reserved
 * @property int $delta_quarantine
 * @property int $free_after
 * @property int $reserved_after
 * @property int|null $quarantine_after
 * @property int|null $actor_id
 * @property string|null $reason
 * @property string|null $idempotency_key
 * @property Carbon $occurred_at
 */
#[Table('shop_stock_movements')]
class StockMovement extends Model
{
    public const KIND_ADJUST = 'adjust';

    public const KIND_STOCKTAKE = 'INW';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'delta_free' => 'integer',
            'delta_reserved' => 'integer',
            'delta_quarantine' => 'integer',
            'free_after' => 'integer',
            'reserved_after' => 'integer',
            'quarantine_after' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
