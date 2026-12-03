<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\ShopWebhookEndpoint;

/** Wynik zapisu konfiguracji endpointu webhooków (`plainSecret` zwracany wyłącznie przy pierwszym utworzeniu). */
final readonly class SaveShopWebhookEndpointResult
{
    public function __construct(
        public ShopWebhookEndpoint $endpoint,
        public ?string $plainSecret = null,
    ) {}
}
