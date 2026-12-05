<?php

namespace App\Domain\Shops\Models;

use App\Domain\Shops\OfferImport\ImportRow;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zapamiętane powiązanie nazwy pozycji z faktury dostawcy z pozycją kartoteki magazynowej placówki.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $supplier_id
 * @property int $location_id
 * @property string $supplier_item_name
 * @property string $supplier_item_name_key
 * @property int $stock_item_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Supplier $supplier
 * @property-read Location $location
 * @property-read StockItem $stockItem
 */
#[Table('shop_supplier_item_mappings')]
class SupplierItemMapping extends Model
{
    protected $guarded = [];

    public static function nameKey(string $name): string
    {
        return mb_substr(ImportRow::variantKey($name), 0, 255);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }
}
