<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Wyróżnienie oferty sklepu („Promowane”). Osobny byt względem promocji cenowej (Omnibus) i rankingu Doradcy.
 *
 * @property int $id
 * @property int $offer_id
 * @property int $shop_id
 * @property FeaturedPlacement $placement
 * @property FeaturedSource $source
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int $priority
 * @property FeaturedOfferState $state
 * @property int|null $created_by
 * @property string $reason
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Offer $offer
 * @property-read Shop $shop
 * @property-read User|null $creator
 */
#[Table('shop_featured_offers')]
#[Fillable([
    'offer_id',
    'shop_id',
    'placement',
    'source',
    'starts_at',
    'ends_at',
    'priority',
    'state',
    'created_by',
    'reason',
])]
class FeaturedOffer extends Model
{
    protected $attributes = [
        'placement' => 'all',
        'source' => 'admin',
        'priority' => 0,
        'state' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'placement' => FeaturedPlacement::class,
            'source' => FeaturedSource::class,
            'state' => FeaturedOfferState::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'priority' => 'integer',
        ];
    }

    /** @param Builder<FeaturedOffer> $query */
    public function scopeActiveAt(Builder $query, ?CarbonInterface $at = null): void
    {
        $moment = $at ?? now();

        $query->where('state', FeaturedOfferState::Active->value)
            ->where('starts_at', '<=', $moment)
            ->where('ends_at', '>', $moment);
    }

    public function isActiveAt(?CarbonInterface $at = null): bool
    {
        $moment = $at ?? now();

        return $this->state === FeaturedOfferState::Active
            && $this->starts_at <= $moment
            && $this->ends_at > $moment;
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class, 'offer_id');
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
