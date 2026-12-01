<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Odstępstwo pilota: w zakresie czasu zastępuje próg ofert.
 *
 * @property int $id
 * @property int $shop_id
 * @property Carbon $effective_from
 * @property Carbon $effective_to
 * @property string $reason
 * @property int|null $granted_by
 * @property Carbon $created_at
 * @property-read User|null $granter
 */
#[Table('shop_activation_exceptions')]
class ActivationException extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'effective_to' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}
