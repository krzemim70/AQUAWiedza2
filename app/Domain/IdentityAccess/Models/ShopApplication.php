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
 * @property string $profile_type
 * @property string $status
 * @property Carbon|null $prohibited_species_declared_at
 * @property string|null $shop_terms_version
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_reason
 * @property string|null $registry_status
 * @property array<string, mixed>|null $registry_data
 * @property Carbon|null $registry_checked_at
 * @property-read User $user
 * @property-read User|null $decider
 */
#[Fillable(['user_id', 'company_name', 'nip', 'address', 'phone', 'profile_type', 'prohibited_species_declared_at', 'shop_terms_version'])]
class ShopApplication extends Model
{
    public const PENDING = 'pending_verification';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REGISTRY_MATCH = 'match';

    public const REGISTRY_MISMATCH = 'mismatch';

    public const REGISTRY_NOT_FOUND = 'not_found';

    public const REGISTRY_INACTIVE = 'inactive';

    public const REGISTRY_ERROR = 'error';

    public const PROFILE_SHOP = 'shop';

    public const PROFILE_SERVICE_PROVIDER = 'service_provider';

    public const PROFILE_BOTH = 'both';

    /** @var list<string> */
    public const PROFILES = [
        self::PROFILE_SHOP,
        self::PROFILE_SERVICE_PROVIDER,
        self::PROFILE_BOTH,
    ];

    protected $attributes = [
        'profile_type' => self::PROFILE_SHOP,
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'prohibited_species_declared_at' => 'datetime',
            'registry_data' => 'array',
            'registry_checked_at' => 'datetime',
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
