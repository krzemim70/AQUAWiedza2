<?php

namespace App\Domain\KnowledgeBase\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $batch_id
 * @property int|null $entry_id
 * @property SimulationFeature $feature
 * @property string $period
 * @property array{value: string|array{min: float, max: float}, conditions: array<string, mixed>, initial: array<string, mixed>, labels?: array<string, string>} $details
 * @property string $source_ref
 * @property string $evidence_quote
 * @property RecordSpecStatus $status
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property string $revision
 * @property-read Entry|null $entry
 */
#[Table('catalog_simulation_facts')]
#[Fillable(['batch_id', 'entry_id', 'feature', 'period', 'details', 'source_ref', 'evidence_quote', 'status', 'verified_by', 'verified_at', 'revision'])]
class SimulationFact extends Model
{
    protected function casts(): array
    {
        return [
            'feature' => SimulationFeature::class,
            'status' => RecordSpecStatus::class,
            'details' => 'array',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }
}
