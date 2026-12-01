<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Intencja płatności online (pojedyncze zamówienie lub zbiorcza płatność za koszyk wielosklepowy).
 *
 * @property int $id
 * @property int|null $checkout_id
 * @property int|null $user_id
 * @property string $provider
 * @property string $idempotency_key
 * @property string|null $provider_tx_id
 * @property string $status
 * @property int $amount_grosze
 * @property string $currency
 * @property string|null $redirect_url
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Checkout|null $checkout
 * @property-read User|null $user
 */
#[Table('shop_payment_intents')]
class PaymentIntent extends Model
{
    public const STATUS_CREATED = 'created';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    protected $guarded = [];

    protected $attributes = [
        'status' => self::STATUS_CREATED,
        'currency' => 'PLN',
    ];

    protected function casts(): array
    {
        return [
            'amount_grosze' => 'integer',
            'expires_at' => 'datetime:Y-m-d H:i:s.u',
            'paid_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** @return BelongsTo<Checkout, $this> */
    public function checkout(): BelongsTo
    {
        return $this->belongsTo(Checkout::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_intent_id')->orderBy('id');
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'payment_intent_id')->orderBy('id');
    }
}
