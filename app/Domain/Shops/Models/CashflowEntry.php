<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Operacyjny wpis przychodu lub rozchodu sklepu (zestawienie pomocnicze — nie stanowi księgi podatkowej ani KPiR).
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $location_id
 * @property CashflowDirection $direction
 * @property CashflowCategory $category
 * @property int $amount_gross_grosze
 * @property int|null $amount_net_grosze
 * @property VatRate|null $vat_rate
 * @property array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null $vat_summary
 * @property Carbon $occurred_on
 * @property Carbon|null $due_on
 * @property Carbon|null $paid_at
 * @property string|null $source_type
 * @property int|null $source_id
 * @property string $description
 * @property int|null $created_by
 * @property string|null $idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location|null $location
 * @property-read User|null $creator
 */
#[Table('shop_cashflow_entries')]
class CashflowEntry extends Model
{
    public const SOURCE_COUNTER_SALE = 'counter_sale';

    public const SOURCE_COUNTER_SALE_VOID = 'counter_sale_void';

    public const SOURCE_ONLINE_ORDER = 'online_order';

    public const SOURCE_PICKUP_ORDER = 'pickup_order';

    public const SOURCE_PAYMENT_REFUND = 'payment_refund';

    public const SOURCE_PLATFORM_COMMISSION = 'platform_commission';

    public const SOURCE_PLATFORM_COMMISSION_REFUND = 'platform_commission_refund';

    public const SOURCE_DELIVERY = 'delivery';

    public const SOURCE_STOCK_LOSS = 'stock_loss';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'direction' => CashflowDirection::class,
            'category' => CashflowCategory::class,
            'amount_gross_grosze' => 'integer',
            'amount_net_grosze' => 'integer',
            'vat_rate' => VatRate::class,
            'vat_summary' => 'array',
            'occurred_on' => 'date',
            'due_on' => 'date',
            'paid_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    public function isAutomatic(): bool
    {
        return $this->source_type !== null;
    }

    public function vatAmountGrosze(): ?int
    {
        if ($this->amount_net_grosze === null) {
            return null;
        }

        return max(0, $this->amount_gross_grosze - $this->amount_net_grosze);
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
