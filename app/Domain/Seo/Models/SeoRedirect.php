<?php

namespace App\Domain\Seo\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Przekierowanie 301 ze starego adresu w serwisie.
 *
 * @property int $id
 * @property string $source_path
 * @property string $target_path
 * @property bool $active
 * @property string|null $reason
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $updater
 */
#[Table('seo_redirects')]
#[Fillable(['source_path', 'target_path', 'active', 'reason', 'updated_by'])]
class SeoRedirect extends Model
{
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    /** @param Builder<SeoRedirect> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('active', true);
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
