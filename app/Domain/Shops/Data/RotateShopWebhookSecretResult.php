<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\ShopWebhookEndpoint;
use Illuminate\Support\Carbon;

/** Wynik rotacji sekretu HMAC webhooka z oknem przejściowym dla poprzedniego klucza. */
final readonly class RotateShopWebhookSecretResult
{
    public function __construct(
        public ShopWebhookEndpoint $endpoint,
        public string $newSecret,
        public Carbon $previousSecretExpiresAt,
    ) {}
}
