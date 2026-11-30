<?php

namespace App\Domain\Admin\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Model tylko do odczytu dla tabeli `failed_jobs` (bez surowego `payload` i bez mutacji z UI).
 *
 * @property int $id
 * @property string $uuid
 * @property string $connection
 * @property string $queue
 * @property string $exception
 * @property Carbon $failed_at
 */
#[Table('failed_jobs')]
#[Hidden(['payload'])]
class FailedJob extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'failed_at' => 'datetime',
        ];
    }

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        throw new LogicException('Tabela failed_jobs jest tylko do odczytu.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('Tabela failed_jobs jest tylko do odczytu.');
    }
}
