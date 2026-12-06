<?php

namespace App\Domain\Shops\Services\Models;

use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Oferta usługi akwarystycznej firmy (bez wymogu rekordu bazy wiedzy).
 *
 * @property int $id
 * @property int $shop_id
 * @property int $location_id
 * @property int $category_id
 * @property string $title
 * @property string $slug
 * @property string $description
 * @property int $price_from_grosze
 * @property int|null $price_to_grosze
 * @property ServicePriceUnit $price_unit
 * @property ServiceMode $service_mode
 * @property int|null $service_radius_km
 * @property int|null $travel_fee_grosze
 * @property string|null $lead_time_label
 * @property ServiceOfferState $state
 * @property string|null $moderation_reason
 * @property Carbon|null $published_at
 * @property int $version
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Shop $shop
 * @property-read Location $location
 * @property-read ServiceCategory $category
 * @property-read Collection<int, ServiceOfferPhoto> $photos
 */
#[Table('service_offers')]
class ServiceOffer extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'state' => 'draft',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'location_id' => 'integer',
            'category_id' => 'integer',
            'price_from_grosze' => 'integer',
            'price_to_grosze' => 'integer',
            'price_unit' => ServicePriceUnit::class,
            'service_mode' => ServiceMode::class,
            'service_radius_km' => 'integer',
            'travel_fee_grosze' => 'integer',
            'state' => ServiceOfferState::class,
            'published_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * Oferty zajmujące limit firmy (opublikowane oraz oczekujące na moderację).
     *
     * @param  Builder<ServiceOffer>  $query
     */
    public function scopeOccupyingLimit(Builder $query): void
    {
        $query->whereIn('state', [
            ServiceOfferState::Published->value,
            ServiceOfferState::PendingModeration->value,
        ]);
    }

    /**
     * Opublikowane oferty usług.
     *
     * @param  Builder<ServiceOffer>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('state', ServiceOfferState::Published->value);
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

    /** @return BelongsTo<ServiceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'category_id');
    }

    /** @return HasMany<ServiceOfferPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ServiceOfferPhoto::class, 'service_offer_id')->orderBy('sort_order')->orderBy('id');
    }
}
