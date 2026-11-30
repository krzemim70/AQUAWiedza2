<?php

namespace App\Domain\Campaigns\Models;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kampania promocyjna zarządzana w panelu administratora.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property string $badge_text
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int|null $min_discount_percent
 * @property CampaignState $state
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Table('campaigns')]
class Campaign extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'state' => CampaignState::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'min_discount_percent' => 'integer',
        ];
    }

    /**
     * Trwająca kampania (opublikowana i mieszcząca się w oknie czasowym).
     *
     * @param  Builder<Campaign>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $now = now();
        $query->where('state', CampaignState::Published->value)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now);
    }

    /**
     * Kampania dostępna do wyboru przez sklepy (opublikowana i jeszcze niezakończona).
     *
     * @param  Builder<Campaign>  $query
     */
    public function scopeAvailableForShop(Builder $query): void
    {
        $query->where('state', CampaignState::Published->value)
            ->where('ends_at', '>', now());
    }

    public function isActive(?DateTimeInterface $at = null): bool
    {
        $at ??= now();

        return $this->state === CampaignState::Published
            && $this->starts_at <= $at
            && $at < $this->ends_at;
    }

    public function isExpired(?DateTimeInterface $at = null): bool
    {
        $at ??= now();

        return $this->state === CampaignState::Published && $this->ends_at <= $at;
    }

    public function isUpcoming(?DateTimeInterface $at = null): bool
    {
        $at ??= now();

        return $this->state === CampaignState::Published && $this->starts_at > $at;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
