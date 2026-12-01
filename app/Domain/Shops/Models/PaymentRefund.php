<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Dyspozycja zwrotu środków online dla zamówienia (idempotentna po `idempotency_key`).
 *
 * @property int $id
 * @property int $order_id
 * @property int $payment_intent_id
 * @property int $shop_id
 * @property string $idempotency_key
 * @property string|null $provider_refund_id
 * @property int $amount_grosze
 * @property int $commission_refund_grosze
 * @property string $reason_code
 * @property string|null $note
 * @property string $status
 * @property int|null $initiated_by
 * @property Carbon $requested_at
 * @property Carbon|null $completed_at
 * @property string|null $failure_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read PaymentIntent $paymentIntent
 * @property-read Shop $shop
 * @property-read User|null $initiator
 */
#[Table('shop_payment_refunds')]
class PaymentRefund extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected $attributes = [
        'commission_refund_grosze' => 0,
        'status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'amount_grosze' => 'integer',
            'commission_refund_grosze' => 'integer',
            'requested_at' => 'datetime:Y-m-d H:i:s.u',
            'completed_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<PaymentIntent, $this> */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'payment_intent_id');
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<User, $this> */
    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }
}
