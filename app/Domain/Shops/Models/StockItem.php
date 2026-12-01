<?php

namespace App\Domain\Shops\Models;

use App\Domain\KnowledgeBase\Models\Area;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Pozycja kartoteki magazynowej placówki sklepu (z katalogu lub własna sklepu z `area = null`).
 * Gdy powiązana z `Offer`, stanowi jedyne źródło prawdy o stanie dostępnym i zarezerwowanym.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property Area|null $area
 * @property string|null $legacy_id
 * @property string $variant
 * @property string $variant_key
 * @property string $name
 * @property string|null $sku
 * @property string|null $ean
 * @property string|null $internal_ean13
 * @property StockUnit $unit
 * @property VatRate $vat_rate
 * @property int $retail_price_grosze
 * @property int|null $last_cost_net_grosze
 * @property int|null $last_cost_gross_grosze
 * @property int $sellable_qty
 * @property int $quarantine_qty
 * @property int $reserved_qty
 * @property int $min_qty
 * @property bool $tracks_batches
 * @property int $version
 * @property bool $active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read Offer|null $offer
 */
#[Table('shop_stock_items')]
class StockItem extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'variant' => '',
        'variant_key' => '',
        'unit' => 'pcs',
        'vat_rate' => '23',
        'retail_price_grosze' => 0,
        'sellable_qty' => 0,
        'quarantine_qty' => 0,
        'reserved_qty' => 0,
        'min_qty' => 0,
        'tracks_batches' => false,
        'version' => 1,
        'active' => true,
    ];

    protected function casts(): array
    {
        return [
            'area' => Area::class,
            'unit' => StockUnit::class,
            'vat_rate' => VatRate::class,
            'retail_price_grosze' => 'integer',
            'last_cost_net_grosze' => 'integer',
            'last_cost_gross_grosze' => 'integer',
            'sellable_qty' => 'integer',
            'quarantine_qty' => 'integer',
            'reserved_qty' => 'integer',
            'min_qty' => 'integer',
            'tracks_batches' => 'boolean',
            'version' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function isPrivate(): bool
    {
        return $this->area === null || $this->legacy_id === null;
    }

    public function totalQty(): int
    {
        return $this->sellable_qty + $this->quarantine_qty + $this->reserved_qty;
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

    /** @return HasOne<Offer, $this> */
    public function offer(): HasOne
    {
        return $this->hasOne(Offer::class, 'stock_item_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'stock_item_id')->latest('id');
    }

    /** @return HasMany<StockBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class, 'stock_item_id');
    }

    /** @return HasMany<DeliveryItem, $this> */
    public function deliveryItems(): HasMany
    {
        return $this->hasMany(DeliveryItem::class, 'stock_item_id')->latest('id');
    }

    /** @return HasMany<StockLoss, $this> */
    public function losses(): HasMany
    {
        return $this->hasMany(StockLoss::class, 'stock_item_id')->latest('occurred_at');
    }
}
