<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Podział (split) kwoty intencji płatności na konkretne zamówienie i subkonto sklepu.
 *
 * @property int $id
 * @property int $payment_intent_id
 * @property int $order_id
 * @property int $shop_id
 * @property string $external_merchant_id
 * @property int $gross_grosze
 * @property int $commission_grosze
 * @property int $net_shop_grosze
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PaymentIntent $paymentIntent
 * @property-read Order $order
 * @property-read Shop $shop
 */
#[Table('shop_payment_allocations')]
class PaymentAllocation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'gross_grosze' => 'integer',
            'commission_grosze' => 'integer',
            'net_shop_grosze' => 'integer',
        ];
    }

    /** @return BelongsTo<PaymentIntent, $this> */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'payment_intent_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
