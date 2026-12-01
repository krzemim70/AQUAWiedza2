<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Pozycja dokumentu przyjęcia dostawy (PZ), powiązana 1:1 z utworzoną partią `StockBatch`.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $delivery_id
 * @property int $stock_item_id
 * @property int $qty
 * @property int $unit_cost_net_grosze
 * @property int $unit_cost_gross_grosze
 * @property VatRate $vat_rate
 * @property Carbon|null $expires_at
 * @property bool $to_quarantine
 * @property string|null $batch_code
 * @property string|null $origin_doc_ref
 * @property int|null $retail_price_grosze
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Delivery $delivery
 * @property-read StockItem $stockItem
 * @property-read StockBatch|null $batch
 */
#[Table('shop_delivery_items')]
class DeliveryItem extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'vat_rate' => '23',
        'to_quarantine' => false,
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_cost_net_grosze' => 'integer',
            'unit_cost_gross_grosze' => 'integer',
            'vat_rate' => VatRate::class,
            'expires_at' => 'date',
            'to_quarantine' => 'boolean',
            'retail_price_grosze' => 'integer',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'delivery_id');
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return HasOne<StockBatch, $this> */
    public function batch(): HasOne
    {
        return $this->hasOne(StockBatch::class, 'delivery_item_id');
    }
}
