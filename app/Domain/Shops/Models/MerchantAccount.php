<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Konto submerchanta sklepu u operatora płatności online (status KYC).
 *
 * @property int $id
 * @property int $shop_id
 * @property string $provider
 * @property string $external_merchant_id
 * @property string|null $external_pos_id
 * @property string $kyc_status
 * @property string|null $payout_iban_masked
 * @property Carbon|null $verified_at
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 */
#[Table('shop_merchant_accounts')]
class MerchantAccount extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_RESTRICTED = 'restricted';

    public const STATUS_REJECTED = 'rejected';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime:Y-m-d H:i:s.u',
            'last_synced_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function isVerified(): bool
    {
        return $this->kyc_status === self::STATUS_VERIFIED;
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
