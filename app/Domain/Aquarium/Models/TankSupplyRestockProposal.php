<?php

namespace App\Domain\Aquarium\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ślad przetworzenia odebranej pozycji zamówienia (idempotencja po `order_item_id`) oraz propozycja
 * uzupełnienia zapasu do potwierdzenia przez użytkownika, gdy brakuje danych lub zbiorników jest kilka.
 *
 * @property int $id
 * @property int $user_id
 * @property int $order_id
 * @property int $order_item_id
 * @property int $offer_id
 * @property int $shop_id
 * @property string $shop_name
 * @property string|null $catalog_id
 * @property string $product_name
 * @property string $variant
 * @property int $purchased_qty
 * @property SupplyUnit|null $unit
 * @property string|null $package_amount
 * @property int|null $tank_id
 * @property int|null $supply_id
 * @property int|null $supply_event_id
 * @property RestockProposalStatus $status
 * @property list<string>|null $missing_fields
 * @property Carbon $purchased_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tank|null $tank
 * @property-read TankSupply|null $supply
 * @property-read TankSupplyEvent|null $supplyEvent
 */
#[Table('tank_supply_restock_proposals')]
#[Fillable([
    'user_id',
    'order_id',
    'order_item_id',
    'offer_id',
    'shop_id',
    'shop_name',
    'catalog_id',
    'product_name',
    'variant',
    'purchased_qty',
    'unit',
    'package_amount',
    'tank_id',
    'supply_id',
    'supply_event_id',
    'status',
    'missing_fields',
    'purchased_at',
    'resolved_at',
])]
class TankSupplyRestockProposal extends Model
{
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'order_item_id' => 'integer',
            'offer_id' => 'integer',
            'shop_id' => 'integer',
            'purchased_qty' => 'integer',
            'unit' => SupplyUnit::class,
            'package_amount' => 'decimal:2',
            'tank_id' => 'integer',
            'supply_id' => 'integer',
            'supply_event_id' => 'integer',
            'status' => RestockProposalStatus::class,
            'missing_fields' => 'array',
            'purchased_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @param  Builder<TankSupplyRestockProposal>  $query */
    public function scopeOwnedBy(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id);
    }

    /** @param  Builder<TankSupplyRestockProposal>  $query */
    public function scopePending(Builder $query): void
    {
        $query->where('status', RestockProposalStatus::Pending->value);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Tank, $this> */
    public function tank(): BelongsTo
    {
        return $this->belongsTo(Tank::class);
    }

    /** @return BelongsTo<TankSupply, $this> */
    public function supply(): BelongsTo
    {
        return $this->belongsTo(TankSupply::class, 'supply_id');
    }

    /** @return BelongsTo<TankSupplyEvent, $this> */
    public function supplyEvent(): BelongsTo
    {
        return $this->belongsTo(TankSupplyEvent::class, 'supply_event_id');
    }
}
