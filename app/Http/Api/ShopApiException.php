<?php

namespace App\Http\Api;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** Kontrolowany błąd HTTP warstwy API serializowany w ujednoliconej kopercie JSON. */
class ShopApiException extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<string, mixed>|null  $details
     * @param  array<string, string|int>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $details = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }
}
