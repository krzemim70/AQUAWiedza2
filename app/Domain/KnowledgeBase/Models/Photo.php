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

/**
 * Metadane i ścieżki zdjęć rekordu. Publicznie czytać wolno zweryfikowane, zatwierdzone od sklepów, a gdy ustawienie zezwala, także testowe.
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
        if (is_string($this->file_path) && trim($this->file_path) !== '') {
            return '/storage/'.ltrim(trim($this->file_path), '/');
        }

        if (is_string($this->url) && trim($this->url) !== '') {
            return self::normalizeStorageUrl($this->url);
        }

        return null;
    }

    public static function normalizeStorageUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '' || str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return $trimmed;
        }

        $path = $parsed['path'] ?? '';
        $host = isset($parsed['host']) ? strtolower($parsed['host']) : '';
        $rawAppUrl = config('app.url');
        $parsedAppHost = is_string($rawAppUrl) && $rawAppUrl !== '' ? parse_url($rawAppUrl, PHP_URL_HOST) : null;
        $appHost = is_string($parsedAppHost) ? strtolower($parsedAppHost) : '';

        if (
            str_starts_with($path, '/storage/')
            && ($host === 'localhost' || $host === '127.0.0.1' || ($appHost !== '' && $host === $appHost))
        ) {
            $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?'.$parsed['query'] : '';

            return $path.$query;
        }

        return $trimmed;
    }

    public function isFromShop(): bool
    {
        return $this->shop_id !== null;
    }

    public function isApprovedShopPhoto(): bool
    {
        return $this->shop_id !== null && $this->shop_status === ShopPhotoStatus::Approved;
    }

    public function hasLicence(): bool
    {
        return is_string($this->licence) && trim($this->licence) !== '';
    }

    public function isPubliclyVisible(bool $includeTest = true): bool
    {
        if ($this->shop_id !== null && $this->shop_status !== ShopPhotoStatus::Approved && ! $this->verified) {
            return false;
        }

        if ($this->verified && $this->hasLicence()) {
            return true;
        }

        if ($this->isApprovedShopPhoto() && $this->hasLicence()) {
            return true;
        }

        return $includeTest && $this->is_test;
    }

    /** @param Builder<Photo> $query */
    public function scopePubliclyVisible(Builder $query, bool $includeTest = true): void
    {
        $query->where(function (Builder $q) use ($includeTest): void {
            $q->where(fn (Builder $verified) => $verified
                ->where('verified', true)
                ->whereNotNull('licence')
                ->whereRaw('trim(licence) != ?', ['']))
                ->orWhere(fn (Builder $shop) => $shop
                    ->whereNotNull('shop_id')
                    ->where('shop_status', ShopPhotoStatus::Approved->value)
                    ->whereNotNull('licence')
                    ->whereRaw('trim(licence) != ?', ['']));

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
            ->filter(fn (self $photo): bool => $photo->verified && $photo->hasLicence())
            ->sort(fn (self $a, self $b): int => [$b->verified_at?->getTimestamp() ?? 0, $b->id] <=> [$a->verified_at?->getTimestamp() ?? 0, $a->id])
            ->first();

        if ($verified !== null) {
            return $verified;
        }

        $shopPhoto = $photos
            ->filter(fn (self $photo): bool => $photo->isApprovedShopPhoto() && $photo->hasLicence() && filled($photo->publicUrl()))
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
