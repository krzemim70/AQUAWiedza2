<?php

namespace App\Domain\Shops\Services\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Dwupoziomowa kategoria usług akwarystycznych zarządzana w panelu administratora.
 *
 * @property int $id
 * @property int|null $parent_id
 * @property string $slug
 * @property string $name
 * @property string|null $intro
 * @property string|null $description
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property int $sort_order
 * @property bool $active
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ServiceCategory|null $parent
 * @property-read User|null $updater
 */
#[Table('service_categories')]
#[Fillable([
    'parent_id',
    'slug',
    'name',
    'intro',
    'description',
    'seo_title',
    'seo_description',
    'sort_order',
    'active',
    'updated_by',
])]
class ServiceCategory extends Model
{
    protected $attributes = [
        'sort_order' => 0,
        'active' => true,
    ];

    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'sort_order' => 'integer',
            'active' => 'boolean',
            'updated_by' => 'integer',
        ];
    }

    public function displayName(): string
    {
        if ($this->parent_id !== null && $this->parent !== null) {
            return $this->parent->name.' / '.$this->name;
        }

        return $this->name;
    }

    /** @return BelongsTo<ServiceCategory, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<ServiceCategory, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('name');
    }

    /** @return HasMany<ServiceOffer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(ServiceOffer::class, 'category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
