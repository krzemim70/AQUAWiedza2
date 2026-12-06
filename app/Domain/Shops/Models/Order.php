<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Zamówienie w jednym sklepie (jedna placówka odbioru). EAN-13 dostaje po potwierdzeniu lub odrzuceniu.
 *
 * @property int $id
 * @property string $public_id
 * @property int $checkout_id
 * @property int $shop_id
 * @property int $location_id
 * @property int|null $user_id
 * @property OrderState $state
 * @property PaymentMode $payment_mode
 * @property FulfilmentMode $fulfilment_mode
 * @property FulfilmentMethod $fulfilment_method
 * @property int|null $shipping_method_id
 * @property string|null $shipping_method_name
 * @property string|null $shipping_carrier
 * @property string|null $tracking_number
 * @property Carbon|null $shipped_at
 * @property int $version
 * @property int $total_grosze
 * @property int $delivery_fee_grosze
 * @property int $shipping_fee_grosze
 * @property int $commission_bps
 * @property int $commission_grosze
 * @property int $paid_grosze
 * @property int $refunded_grosze
 * @property int $refunded_commission_grosze
 * @property string|null $customer_terms_version
 * @property string|null $shop_terms_version
 * @property string|null $withdrawal_notice_version
 * @property array{name: string, nip: string, address: string|null, email: string|null, phone: string|null}|null $seller_snapshot
 * @property string|null $ean13
 * @property string|null $rejection_code
 * @property string|null $note
 * @property string|null $pickup_code_encrypted
 * @property int $pickup_code_attempts
 * @property bool $cancelled_by_shop
 * @property InStockCancelReason|null $cancel_reason_code
 * @property Carbon|null $cancelled_at
 * @property string|null $adjustment_reason
 * @property Carbon|null $decision_due_at
 * @property Carbon|null $customer_due_at
 * @property Carbon|null $payment_due_at
 * @property Carbon|null $pickup_due_at
 * @property Carbon|null $decided_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $pseudonymize_at
 * @property Carbon|null $pseudonymized_at
 * @property Carbon $created_at
 * @property-read OrderInvoice|null $invoice
 * @property-read ShippingMethod|null $shippingMethod
 */
#[Table('shop_orders')]
class Order extends Model
{
    public const REJECTION_CODES = [
        'brak_aktualnej_oferty' => 'Brak aktualnej oferty',
        'inne' => 'Inne (opis obowiązkowy)',
    ];

    protected $guarded = [];

    protected $attributes = [
        'payment_mode' => 'at_pickup',
        'fulfilment_mode' => 'to_confirm',
        'fulfilment_method' => 'pickup',
        'delivery_fee_grosze' => 0,
        'shipping_fee_grosze' => 0,
        'commission_bps' => 0,
        'commission_grosze' => 0,
        'paid_grosze' => 0,
        'refunded_grosze' => 0,
        'refunded_commission_grosze' => 0,
        'pickup_code_attempts' => 0,
        'cancelled_by_shop' => false,
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $order): void {
            $rawPublicId = $order->getAttribute('public_id');
            if (! is_string($rawPublicId) || $rawPublicId === '') {
                $order->public_id = 'ord_'.Str::ulid()->toBase32();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'state' => OrderState::class,
            'decided_at' => 'datetime',
            'paid_at' => 'datetime:Y-m-d H:i:s.u',
            'finished_at' => 'datetime',
            'pseudonymize_at' => 'datetime',
            'pseudonymized_at' => 'datetime',
            'payment_mode' => PaymentMode::class,
            'fulfilment_mode' => FulfilmentMode::class,
            'fulfilment_method' => FulfilmentMethod::class,
            'shipping_method_id' => 'integer',
            'delivery_fee_grosze' => 'integer',
            'shipping_fee_grosze' => 'integer',
            'shipped_at' => 'datetime',
            'decision_due_at' => 'datetime',
            'customer_due_at' => 'datetime',
            'payment_due_at' => 'datetime',
            'pickup_due_at' => 'datetime',
            'commission_bps' => 'integer',
            'commission_grosze' => 'integer',
            'paid_grosze' => 'integer',
            'refunded_grosze' => 'integer',
            'refunded_commission_grosze' => 'integer',
            'pickup_code_encrypted' => 'encrypted',
            'pickup_code_attempts' => 'integer',
            'cancelled_by_shop' => 'boolean',
            'cancel_reason_code' => InStockCancelReason::class,
            'cancelled_at' => 'datetime:Y-m-d H:i:s.u',
            'seller_snapshot' => SellerSnapshotCast::class,
        ];
    }

    public function isInStock(): bool
    {
        return $this->fulfilment_mode === FulfilmentMode::InStock;
    }

    public function isDelivery(): bool
    {
        return $this->fulfilment_method === FulfilmentMethod::Delivery;
    }

    public function isShipping(): bool
    {
        return $this->fulfilment_method === FulfilmentMethod::Shipping;
    }

    public function fulfilmentFeeGrosze(): int
    {
        return $this->delivery_fee_grosze + $this->shipping_fee_grosze;
    }

    /** Kontakt znika po terminie także wtedy, gdy zadanie pseudonimizacji jeszcze się nie wykonało. */
    public function contactVisible(): bool
    {
        return $this->pseudonymized_at === null && ($this->pseudonymize_at === null || $this->pseudonymize_at->isFuture());
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<ShippingMethod, $this> */
    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_method_id');
    }

    /** @return BelongsTo<User, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /** @return HasMany<OrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('id');
    }

    /** @return HasMany<OrderMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(OrderMessage::class, 'order_id')->orderBy('id');
    }

    /** @return HasOne<OrderContact, $this> */
    public function contact(): HasOne
    {
        return $this->hasOne(OrderContact::class);
    }

    /** @return HasOne<OrderInvoice, $this> */
    public function invoice(): HasOne
    {
        return $this->hasOne(OrderInvoice::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'order_id')->orderBy('id');
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'order_id')->orderBy('id');
    }

    /** @return HasMany<StockLoss, $this> */
    public function stockLosses(): HasMany
    {
        return $this->hasMany(StockLoss::class, 'order_id')->orderBy('id');
    }
}
