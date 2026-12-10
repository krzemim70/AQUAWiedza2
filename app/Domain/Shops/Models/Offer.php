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
 * @property bool $shippable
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
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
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

    protected static function booted(): void
    {
        static::creating(static function (self $offer): void {
            if (! array_key_exists('shippable', $offer->getAttributes()) || $offer->getAttributes()['shippable'] === null) {
                $rawArea = $offer->getAttributes()['area'] ?? null;
                $area = $rawArea instanceof Area ? $rawArea : Area::tryFrom((string) $rawArea);
                $offer->shippable = $area !== null && self::defaultShippableFor($area);
            }
        });
    }

    /** Domyślna wysyłalność wynikająca z obszaru katalogu: fauna i flora nie, pozostałe tak. */
    public static function defaultShippableFor(Area $area): bool
    {
        return ! in_array($area, [Area::Fauna, Area::Flora], true);
    }

    /** Żywe zwierzęta (fauna) nigdy nie mogą być wysyłane kurierem. */
    public static function allowsShippingForArea(Area $area): bool
    {
        return $area !== Area::Fauna;
    }

    public function canBeShipped(): bool
    {
        return $this->shippable && self::allowsShippingForArea($this->area);
    }

    /** Czy oferta nie ma dostępnej wysyłki kurierskiej (tylko odbiór osobisty lub dowóz lokalny). */
    public function isPickupOnly(): bool
    {
        return ! ($this->canBeShipped() && $this->location->offersShipping());
    }

    /**
     * Jedno miejsce sprawdzenia reguły publikacji oferty:
     * oferty z wysyłką działają jak dotąd, a oferty tylko do odbioru wymagają pełnego adresu i współrzędnych placówki.
     */
    public function isEligibleForPublicListing(): bool
    {
        if (! $this->isPickupOnly()) {
            return true;
        }

        return $this->location->hasCompletePickupAddress();
    }

    /**
     * Zakres SQL odpowiadający `isEligibleForPublicListing()` dla publicznych listingów i mapy witryny.
     *
     * @param  Builder<Offer>  $query
     */
    public function scopeEligibleForPublicListing(Builder $query): void
    {
        $query->where(static function ($eligible): void {
            $eligible->where(static function ($shippable): void {
                $shippable->where('shippable', true)
                    ->where('area', '!=', Area::Fauna->value)
                    ->whereHas('location.activeShippingMethods');
            })->orWhereHas('location', static function ($location): void {
                $location->whereNotNull('latitude')
                    ->whereNotNull('longitude')
                    ->whereNotNull('postal_code')
                    ->whereRaw("postal_code REGEXP '^[0-9]{2}-[0-9]{3}$'")
                    ->whereRaw("TRIM(city) != ''")
                    ->whereRaw("address REGEXP '[0-9]'");
            });
        });
    }

    protected function casts(): array
    {
        return [
            'area' => Area::class,
            'state' => OfferState::class,
            'stock_source' => StockSource::class,
            'stock_synced_at' => 'datetime:Y-m-d H:i:s.u',
            'shippable' => 'boolean',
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

    /** @return HasMany<OfferView, $this> */
    public function views(): HasMany
    {
        return $this->hasMany(OfferView::class, 'offer_id');
    }

    /** @return HasMany<OfferView, $this> */
    public function recentViews(): HasMany
    {
        $sinceDate = now()
            ->timezone((string) config('app.display_timezone'))
            ->subDays(30)
            ->toDateString();

        return $this->hasMany(OfferView::class, 'offer_id')
            ->where('view_date', '>=', $sinceDate);
    }
}
