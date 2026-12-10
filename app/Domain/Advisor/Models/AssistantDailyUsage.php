<?php

namespace App\Domain\Advisor\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Dzienna liczba pytań użytkownika do Asystenta (bez przechowywania treści zapytań).
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $usage_date
 * @property int $count
 */
#[Table('assistant_daily_usage')]
#[Fillable(['user_id', 'usage_date', 'count'])]
class AssistantDailyUsage extends Model
{
    protected function casts(): array
    {
        return [
            'usage_date' => 'date',
            'count' => 'integer',
        ];
    }
}
