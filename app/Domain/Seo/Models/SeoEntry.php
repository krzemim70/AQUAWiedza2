<?php

namespace App\Domain\Seo\Models;

use App\Domain\KnowledgeBase\Models\Area;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Nadpisanie metadanych SEO dla strony publicznej lub karty katalogu.
 *
 * @property int $id
 * @property string $path
 * @property string $kind
 * @property Area|null $area
 * @property string|null $legacy_id
 * @property string $title
 * @property string $description
 * @property int $version
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $updater
 * @property-read Collection<int, SeoEntryVersion> $versions
 */
#[Table('seo_entries')]
#[Fillable(['path', 'kind', 'area', 'legacy_id', 'title', 'description', 'version', 'updated_by'])]
class SeoEntry extends Model
{
    public const KIND_PAGE = 'page';

    public const KIND_CATALOG = 'catalog';

    protected function casts(): array
    {
        return [
            'area' => Area::class,
            'version' => 'integer',
        ];
    }

    /** @return HasMany<SeoEntryVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(SeoEntryVersion::class)->orderByDesc('version');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
