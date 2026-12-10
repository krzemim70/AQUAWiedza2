<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Prośba zalogowanego użytkownika o jednorazowe powiadomienie e-mail po aktywacji sklepu w danym mieście.
 *
 * @property int $id
 * @property int $user_id
 * @property string $city_key
 * @property string $city_label
 * @property Carbon $created_at
 */
#[Table('shop_city_alerts')]
#[Fillable(['user_id', 'city_key', 'city_label', 'created_at'])]
class CityShopAlert extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
