<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Niemutowalna wersja Regulaminu dla Sklepów (P2B).
 *
 * @property int $id
 * @property string $version
 * @property string $title
 * @property string $summary
 * @property string $body
 * @property Carbon $effective_from
 * @property int|null $published_by
 * @property Carbon|null $notified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $publisher
 */
#[Fillable(['version', 'title', 'summary', 'body', 'effective_from', 'published_by', 'notified_at'])]
class ShopTermsVersion extends Model
{
    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime:Y-m-d H:i:s.u',
            'notified_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public static function currentAt(?CarbonInterface $at = null): ?self
    {
        return self::query()
            ->where('effective_from', '<=', $at ?? now())
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public static function upcomingAt(?CarbonInterface $at = null): ?self
    {
        return self::query()
            ->where('effective_from', '>', $at ?? now())
            ->orderBy('effective_from')
            ->orderBy('id')
            ->first();
    }
}
