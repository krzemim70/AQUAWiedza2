<?php

namespace App\Domain\Seo\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Niemutowalny zapis historycznej wersji metadanych SEO.
 *
 * @property int $id
 * @property int $seo_entry_id
 * @property int $version
 * @property string $title
 * @property string $description
 * @property string $reason
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read SeoEntry $entry
 * @property-read User|null $author
 */
#[Table('seo_entry_versions')]
#[Fillable(['seo_entry_id', 'version', 'title', 'description', 'reason', 'created_by', 'created_at'])]
class SeoEntryVersion extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SeoEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(SeoEntry::class, 'seo_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
