<?php

namespace App\Domain\KnowledgeBase\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Metadane i ścieżki zdjęć rekordu. Publicznie czytać wolno zweryfikowane, zatwierdzone od sklepów, a gdy ustawienie zezwala — także testowe.
 *
 * @property int $id
 * @property int $record_id
 * @property string|null $url
 * @property string|null $file_path
 * @property string|null $source_url
 * @property string|null $author
 * @property string|null $licence
 * @property bool $verified
 * @property bool $is_test
 * @property Carbon|null $verified_at
 * @property int|null $shop_id
 * @property string|null $shop_name
 * @property ShopPhotoStatus|null $shop_status
 * @property string|null $shop_description
 * @property string|null $shop_declaration_text
 * @property Carbon|null $shop_declared_at
 * @property string|null $shop_terms_version
 * @property int|null $submitted_by
 * @property string|null $rejected_reason
 * @property Carbon|null $rejected_at
 * @property int|null $rejected_by
 * @property-read int|null $reports_count
 * @property-read Record $record
 * @property-read User|null $submitter
 * @property-read User|null $rejector
 * @property-read EloquentCollection<int, PhotoReport> $reports
 */
#[Table('catalog_photos')]
#[Fillable([
    'record_id',
    'url',
    'file_path',
    'source_url',
    'author',
    'licence',
    'verified',
    'is_test',
    'verified_at',
    'shop_id',
    'shop_name',
    'shop_status',
    'shop_description',
    'shop_declaration_text',
    'shop_declared_at',
    'shop_terms_version',
    'submitted_by',
    'rejected_reason',
    'rejected_at',
    'rejected_by',
])]
class Photo extends Model
{
    protected function casts(): array
    {
        return [
            'verified' => 'boolean',
            'is_test' => 'boolean',
            'verified_at' => 'datetime',
            'shop_status' => ShopPhotoStatus::class,
            'shop_declared_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /** @return HasMany<PhotoReport, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(PhotoReport::class)->latest('id');
    }

    public function publicUrl(): ?string
    {
        if (filled($this->url)) {
            return $this->url;
        }

        if (filled($this->file_path)) {
            return Storage::disk('public')->url($this->file_path);
        }

        return null;
    }

    public function isFromShop(): bool
    {
        return $this->shop_id !== null;
    }

    public function isApprovedShopPhoto(): bool
    {
        return $this->shop_id !== null && $this->shop_status === ShopPhotoStatus::Approved;
    }

    public function isPubliclyVisible(bool $includeTest = true): bool
    {
        if ($this->shop_id !== null && $this->shop_status !== ShopPhotoStatus::Approved && ! $this->verified) {
            return false;
        }

        return $this->verified
            || $this->isApprovedShopPhoto()
            || ($includeTest && ! $this->verified && $this->is_test);
    }

    /** @param Builder<Photo> $query */
    public function scopePubliclyVisible(Builder $query, bool $includeTest = true): void
    {
        $query->where(function (Builder $q) use ($includeTest): void {
            $q->where('verified', true)
                ->orWhere(fn (Builder $shop) => $shop
                    ->whereNotNull('shop_id')
                    ->where('shop_status', ShopPhotoStatus::Approved->value));

            if ($includeTest) {
                $q->orWhere(fn (Builder $test) => $test
                    ->where('verified', false)
                    ->where('is_test', true));
            }
        });
    }

    /** @param Builder<Photo> $query */
    public function scopeOrderedByPriority(Builder $query): void
    {
        $query->orderByDesc('verified')
            ->orderByRaw('case when shop_id is not null and shop_status = ? then 1 else 0 end desc', [ShopPhotoStatus::Approved->value])
            ->orderByDesc('verified_at')
            ->orderByDesc('id');
    }

    /** @param Builder<Photo> $query */
    public function scopeFromShop(Builder $query, int $shopId): void
    {
        $query->where('shop_id', $shopId);
    }

    /**
     * Bieżące zdjęcie ze zbioru: zweryfikowane przez redakcję > zatwierdzone od sklepu > testowe.
     *
     * @param  Collection<int, Photo>  $photos
     */
    public static function currentFrom(Collection $photos, bool $includeTest = true): ?self
    {
        $verified = $photos
            ->where('verified', true)
            ->sort(fn (self $a, self $b): int => [$b->verified_at?->getTimestamp() ?? 0, $b->id] <=> [$a->verified_at?->getTimestamp() ?? 0, $a->id])
            ->first();

        if ($verified !== null) {
            return $verified;
        }

        $shopPhoto = $photos
            ->filter(fn (self $photo): bool => $photo->isApprovedShopPhoto() && filled($photo->publicUrl()))
            ->sortByDesc('id')
            ->first();

        if ($shopPhoto !== null) {
            return $shopPhoto;
        }

        if (! $includeTest) {
            return null;
        }

        return $photos
            ->where('verified', false)
            ->where('is_test', true)
            ->sortByDesc('id')
            ->first();
    }
}
