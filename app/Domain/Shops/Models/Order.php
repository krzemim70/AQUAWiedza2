<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Zamówienie w jednym sklepie (jedna placówka odbioru). EAN-13 dostaje po potwierdzeniu lub odrzuceniu.
 *
 * @property int $id
 * @property int $checkout_id
 * @property int $shop_id
 * @property int $location_id
 * @property int|null $user_id
 * @property OrderState $state
 * @property PaymentMode $payment_mode
 * @property int $version
 * @property int $total_grosze
 * @property int $commission_bps
 * @property int $commission_grosze
 * @property string|null $customer_terms_version
 * @property string|null $shop_terms_version
 * @property string|null $withdrawal_notice_version
 * @property array{name: string, nip: string, address: string|null, email: string|null, phone: string|null}|null $seller_snapshot
 * @property string|null $ean13
 * @property string|null $rejection_code
 * @property string|null $note
 * @property string|null $adjustment_reason
 * @property Carbon|null $decision_due_at
 * @property Carbon|null $customer_due_at
 * @property Carbon|null $payment_due_at
 * @property Carbon|null $pickup_due_at
 * @property Carbon|null $decided_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $pseudonymize_at
 * @property Carbon|null $pseudonymized_at
 * @property Carbon $created_at
 * @property-read OrderInvoice|null $invoice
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
        'commission_bps' => 0,
        'commission_grosze' => 0,
    ];

    protected function casts(): array
    {
        return [
            'state' => OrderState::class, 'decided_at' => 'datetime', 'finished_at' => 'datetime',
            'pseudonymize_at' => 'datetime', 'pseudonymized_at' => 'datetime',
            'payment_mode' => PaymentMode::class, 'decision_due_at' => 'datetime', 'customer_due_at' => 'datetime',
            'payment_due_at' => 'datetime', 'pickup_due_at' => 'datetime',
            'commission_bps' => 'integer', 'commission_grosze' => 'integer',
            'seller_snapshot' => SellerSnapshotCast::class,
        ];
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
}
