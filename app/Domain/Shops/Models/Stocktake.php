<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Nagłówek spisu z natury (inwentaryzacji) w magazynie sklepu.
 * Zestawienie operacyjne — nie stanowi księgi podatkowej.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $location_id
 * @property string $name
 * @property StocktakeState $state
 * @property int|null $open_shop_id
 * @property Carbon $stocktake_date
 * @property StocktakeScope $scope_type
 * @property list<string>|null $scope_categories
 * @property Carbon $snapshot_at
 * @property int $snapshot_last_movement_id
 * @property int|null $opened_by
 * @property int|null $closed_by
 * @property int|null $cancelled_by
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $note
 * @property string|null $idempotency_key
 * @property string|null $close_idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 * @property-read Location|null $location
 * @property-read User|null $opener
 * @property-read User|null $closer
 * @property-read User|null $canceller
 * @property-read Collection<int, StocktakeLine> $lines
 */
#[Table('shop_stocktakes')]
class Stocktake extends Model
{
    public const OPERATIONAL_DISCLAIMER = 'Zestawienie operacyjne — nie stanowi księgi podatkowej.';

    protected $guarded = [];

    protected $attributes = [
        'state' => 'open',
        'scope_type' => 'all',
        'snapshot_last_movement_id' => 0,
    ];

    protected function casts(): array
    {
        return [
            'state' => StocktakeState::class,
            'open_shop_id' => 'integer',
            'stocktake_date' => 'date',
            'scope_type' => StocktakeScope::class,
            'scope_categories' => 'array',
            'snapshot_at' => 'datetime:Y-m-d H:i:s.u',
            'snapshot_last_movement_id' => 'integer',
            'opened_at' => 'datetime:Y-m-d H:i:s.u',
            'closed_at' => 'datetime:Y-m-d H:i:s.u',
            'cancelled_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function isOpen(): bool
    {
        return $this->state === StocktakeState::Open;
    }

    public function isClosed(): bool
    {
        return $this->state === StocktakeState::Closed;
    }

    public function isCancelled(): bool
    {
        return $this->state === StocktakeState::Cancelled;
    }

    public function scopeLabel(): string
    {
        if ($this->scope_type === StocktakeScope::All) {
            return StocktakeScope::All->label();
        }

        $categories = $this->scope_categories ?? [];
        if ($categories === []) {
            return StocktakeScope::Categories->label();
        }

        $labels = array_map(
            static fn (string $key): string => StocktakeScope::categoryLabel($key),
            $categories,
        );

        return implode(', ', $labels);
    }

    /**
     * Suma zmian stanu na sprzedaży (`delta_free`) w ruchach magazynowych powstałych po otwarciu spisu.
     * Pomija ruchy `link`, które wyrównują stan oferty bez zmiany `StockItem.sellable_qty`.
     *
     * @param  list<int>  $stockItemIds
     * @return array<int, int>
     */
    public function movementsSinceSnapshot(array $stockItemIds): array
    {
        if ($stockItemIds === []) {
            return [];
        }

        $rows = DB::table('shop_stock_movements')
            ->where('shop_id', $this->shop_id)
            ->whereIn('stock_item_id', $stockItemIds)
            ->where('id', '>', $this->snapshot_last_movement_id)
            ->where('kind', '!=', 'link')
            ->selectRaw('stock_item_id, COALESCE(SUM(delta_free), 0) as total_delta')
            ->groupBy('stock_item_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->stock_item_id] = (int) $row->total_delta;
        }

        return $result;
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
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return HasMany<StocktakeLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StocktakeLine::class, 'stocktake_id')->orderBy('id');
    }
}
