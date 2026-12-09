<?php

namespace App\Domain\Campaigns\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Slot reklamowy z trybem emisji banerów własnych i opcjonalnego kodu sieci zewnętrznej.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property AdSlotMode $mode
 * @property string|null $external_html
 * @property string|null $external_provider
 * @property bool $active
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read int|null $banners_count
 * @property-read User|null $updater
 * @property-read Collection<int, AdBanner> $banners
 */
#[Table('ad_slots')]
class AdSlot extends Model
{
    public const CODE_SEARCH_SIDEBAR = 'search_sidebar';

    public const CODE_PROMOTIONS_SIDEBAR = 'promotions_sidebar';

    public const CODE_HOME_MID = 'home_mid';

    public const CODE_PRODUCT_BOTTOM = 'product_bottom';

    public const CODE_OFFER_BOTTOM = 'offer_bottom';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'mode' => AdSlotMode::class,
            'active' => 'boolean',
        ];
    }

    /** @return HasMany<AdBanner, $this> */
    public function banners(): HasMany
    {
        return $this->hasMany(AdBanner::class, 'slot_id');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
