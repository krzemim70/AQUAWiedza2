<?php

namespace App\Domain\Shops\Services\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Migawka danych kontaktowych klienta zgłoszenia usługi (usuwana przy pseudonimizacji).
 *
 * @property int $request_id
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property-read ServiceRequest $request
 */
#[Table('service_request_contacts')]
class ServiceRequestContact extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'request_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'request_id' => 'integer',
        ];
    }

    /** @return BelongsTo<ServiceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'request_id');
    }
}
