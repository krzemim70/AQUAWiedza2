<?php

namespace App\Domain\Campaigns\Models;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Baner reklamowy przypisany do slotu z oknem czasowym [starts_at, ends_at), priorytetem i opcjonalnym filtrem obszaru i miasta.
 *
 * @property int $id
 * @property int $slot_id
 * @property string $title
 * @property string $image_path
 * @property int $image_width
 * @property int $image_height
 * @property string $alt_text
 * @property string $target_url
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int $priority
 * @property string|null $area_filter
 * @property string|null $city_key
 * @property bool $active
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read AdSlot $slot
 * @property-read User|null $creator
 */
#[Table('ad_banners')]
class AdBanner extends Model
{
    /** @var list<string> */
    public const ALLOWED_AREAS = ['fauna', 'flora', 'equipment', 'care', 'decorations'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'slot_id' => 'integer',
            'image_width' => 'integer',
            'image_height' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'priority' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** Normalizacja miasta do klucza porównawczego (małe litery bez znaków diakrytycznych). */
    public static function normalizeCityKey(?string $city): ?string
    {
        if ($city === null) {
            return null;
        }

        $key = trim(Str::lower(Str::ascii($city)));

        return $key === '' ? null : $key;
    }

    /**
     * Banery aktywne w oknie czasowym [starts_at, ends_at).
     *
     * @param  Builder<AdBanner>  $query
     */
    public function scopeLive(Builder $query, ?DateTimeInterface $at = null): void
    {
        $now = $at ?? now();

        $query->where('active', true)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now);
    }

    public function imageUrl(): string
    {
        if (str_starts_with($this->image_path, 'http://')
            || str_starts_with($this->image_path, 'https://')
            || str_starts_with($this->image_path, '/')) {
            return $this->image_path;
        }

        return Storage::disk('public')->url($this->image_path);
    }

    /** @return BelongsTo<AdSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(AdSlot::class, 'slot_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
