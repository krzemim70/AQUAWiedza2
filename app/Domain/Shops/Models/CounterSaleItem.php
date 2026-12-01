<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pozycja sprzedaży z lady wraz z utrwaloną alokacją partii FEFO na wypadek storna.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $counter_sale_id
 * @property int $stock_item_id
 * @property string $name_snapshot
 * @property string $variant_snapshot
 * @property StockUnit $unit_snapshot
 * @property int $qty
 * @property int $unit_price_gross_grosze
 * @property int $line_total_gross_grosze
 * @property VatRate $vat_rate
 * @property int $cost_net_grosze
 * @property int $cost_gross_grosze
 * @property list<array{batch_id: int|null, batch_code: string|null, qty: int, unit_cost_net_grosze: int, unit_cost_gross_grosze: int, total_cost_net_grosze: int, total_cost_gross_grosze: int}>|null $batch_allocations
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read CounterSale $counterSale
 * @property-read StockItem $stockItem
 */
#[Table('shop_counter_sale_items')]
class CounterSaleItem extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'variant_snapshot' => '',
        'unit_snapshot' => 'pcs',
        'vat_rate' => '23',
        'cost_net_grosze' => 0,
        'cost_gross_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'unit_snapshot' => StockUnit::class,
            'qty' => 'integer',
            'unit_price_gross_grosze' => 'integer',
            'line_total_gross_grosze' => 'integer',
            'vat_rate' => VatRate::class,
            'cost_net_grosze' => 'integer',
            'cost_gross_grosze' => 'integer',
            'batch_allocations' => 'array',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<CounterSale, $this> */
    public function counterSale(): BelongsTo
    {
        return $this->belongsTo(CounterSale::class, 'counter_sale_id');
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }
}
