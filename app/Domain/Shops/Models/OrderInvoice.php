<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Opcjonalne dane nabywcy do faktury (NIP na paragonie fiskalnym); usuwane przy pseudonimizacji.
 *
 * @property int $order_id
 * @property string $buyer_nip
 * @property string $company_name
 * @property string $address
 * @property Carbon $created_at
 */
#[Table('shop_order_invoices')]
class OrderInvoice extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'order_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime:Y-m-d H:i:s.u'];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
