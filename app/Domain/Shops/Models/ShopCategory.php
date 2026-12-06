<?php

namespace App\Domain\Shops\Models;

use App\Domain\KnowledgeBase\Models\Area;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Kategoria publicznego katalogu ofert sklepu (`/sklep`, `/sklep/{dzial}`, `/sklep/{dzial}/{podkategoria}`).
 *
 * @property int $id
 * @property int|null $parent_id
 * @property string $slug
 * @property string $name
 * @property Area $area
 * @property string|null $filter_column
 * @property string|null $filter_value
 * @property string|null $intro
 * @property string|null $description
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property int $sort_order
 * @property bool $active
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ShopCategory|null $parent
 * @property-read EloquentCollection<int, ShopCategory> $children
 * @property-read User|null $updater
 */
#[Table('shop_categories')]
#[Fillable([
    'parent_id',
    'slug',
    'name',
    'area',
    'filter_column',
    'filter_value',
    'intro',
    'description',
    'seo_title',
    'seo_description',
    'sort_order',
    'active',
    'updated_by',
])]
class ShopCategory extends Model
{
    protected $attributes = [
        'sort_order' => 0,
        'active' => true,
    ];

    protected function casts(): array
    {
        return [
            'area' => Area::class,
            'sort_order' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<ShopCategory, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<ShopCategory, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @param Builder<ShopCategory> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('active', true);
    }

    /** @param Builder<ShopCategory> $query */
    public function scopeRoots(Builder $query): void
    {
        $query->whereNull('parent_id');
    }

    /**
     * Znormalizowana lista wartości filtra (rozdzielanych średnikiem `;`).
     *
     * @return list<string>
     */
    public function filterValues(): array
    {
        if ($this->filter_value === null || trim($this->filter_value) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (string $v): string => trim($v), explode(';', $this->filter_value)),
            static fn (string $v): bool => $v !== '',
        ));
    }

    /**
     * Sprawdza, czy rekord bazy wiedzy o podanym obszarze i mapie wartości kolumn należy do tej kategorii.
     *
     * @param  array<string, list<string>>  $entryValues
     */
    public function matchesEntry(Area $area, array $entryValues): bool
    {
        if ($this->area !== $area) {
            return false;
        }

        $column = $this->filter_column !== null ? trim($this->filter_column) : '';
        $expected = $this->filterValues();

        if ($column === '' || $expected === []) {
            return true;
        }

        $actual = $entryValues[$column] ?? [];
        if ($actual === []) {
            return false;
        }

        $expectedFolded = array_map(static fn (string $v): string => mb_strtolower($v), $expected);
        foreach ($actual as $candidate) {
            if (in_array(mb_strtolower(trim($candidate)), $expectedFolded, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dozwolone kolumny filtra dla danego obszaru bazy wiedzy.
     *
     * @return list<string>
     */
    public static function allowedFilterColumns(Area $area): array
    {
        $skip = ['id', ...array_values(array_filter($area->nameColumns())), ...$area->freeTextColumns()];

        return array_values(array_filter(
            $area->headers(),
            static fn (string $header): bool => ! in_array($header, $skip, true),
        ));
    }
}
