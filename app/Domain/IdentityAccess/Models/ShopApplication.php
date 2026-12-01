<?php

namespace App\Domain\IdentityAccess\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $company_name
 * @property string $nip
 * @property string $address
 * @property string $phone
 * @property string $status
 * @property Carbon|null $prohibited_species_declared_at
 * @property string|null $shop_terms_version
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_reason
 * @property-read User $user
 * @property-read User|null $decider
 */
#[Fillable(['user_id', 'company_name', 'nip', 'address', 'phone', 'prohibited_species_declared_at', 'shop_terms_version'])]
class ShopApplication extends Model
{
    public const PENDING = 'pending_verification';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'prohibited_species_declared_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
