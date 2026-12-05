<?php

namespace App\Domain\Shops\Models;

use App\Domain\KnowledgeBase\Models\Area;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Oferta sklepu na rekord katalogu (area + legacy_id). `reserved_qty` zmienia dopiero koszyk/zamówienia.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property int|null $stock_item_id
 * @property StockSource $stock_source
 * @property Carbon|null $stock_synced_at
 * @property Area $area
 * @property string $legacy_id
 * @property string $variant
 * @property string $variant_key
 * @property string|null $external_sku
 * @property string|null $ean
 * @property int $price_grosze
 * @property int|null $promo_price_grosze
 * @property Carbon|null $promo_from
 * @property Carbon|null $promo_to
 * @property int|null $campaign_id
 * @property Carbon $valid_from
 * @property Carbon $valid_to
 * @property OfferState $state
 * @property int $free_qty
 * @property int $reserved_qty
 * @property int $version
 * @property int $terms_version
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read StockItem|null $stockItem
 */
#[Table('shop_offers')]
class Offer extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'stock_source' => 'manual',
    ];

    protected function casts(): array
    {
        return [
            'area' => Area::class,
            'state' => OfferState::class,
            'stock_source' => StockSource::class,
            'stock_synced_at' => 'datetime:Y-m-d H:i:s.u',
            'valid_from' => 'datetime',
            'valid_to' => 'datetime',
            'promo_from' => 'datetime',
            'promo_to' => 'datetime',
        ];
    }

    public function isManagedByBackoffice(): bool
    {
        return $this->stock_source === StockSource::Backoffice || $this->stock_item_id !== null;
    }

    /**
     * Opublikowane i niewygasłe (także przyszłe i z zerową ilością): liczą się do limitu.
     *
     * @param  Builder<Offer>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where('state', OfferState::Published->value)->where('valid_to', '>', now());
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

    /** @return BelongsTo<StockItem, $this> */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->latest('id');
    }
}
