<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pozycja arkusza spisu z natury: migawka ilości księgowej, policzona ilość, cena zakupu i różnica inwentaryzacyjna.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $stocktake_id
 * @property int $stock_item_id
 * @property int $expected_qty
 * @property int|null $counted_qty
 * @property int $movements_qty
 * @property int $diff_qty
 * @property int $unit_cost_net_grosze
 * @property int $valuation_net_grosze
 * @property string|null $note
 * @property int|null $counted_by
 * @property Carbon|null $counted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Stocktake $stocktake
 * @property-read StockItem $stockItem
 * @property-read User|null $counter
 */
#[Table('shop_stocktake_lines')]
class StocktakeLine extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'expected_qty' => 0,
        'movements_qty' => 0,
        'diff_qty' => 0,
        'unit_cost_net_grosze' => 0,
        'valuation_net_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'expected_qty' => 'integer',
            'counted_qty' => 'integer',
            'movements_qty' => 'integer',
            'diff_qty' => 'integer',
            'unit_cost_net_grosze' => 'integer',
            'valuation_net_grosze' => 'integer',
            'counted_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function isCounted(): bool
    {
        return $this->counted_qty !== null;
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<Stocktake, $this> */
    public function stocktake(): BelongsTo
    {
        return $this->belongsTo(Stocktake::class, 'stocktake_id');
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
