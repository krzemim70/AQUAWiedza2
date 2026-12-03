<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\ShopApiIdempotencyKey;
use App\Domain\Shops\Models\ShopWebhookDelivery;

/** Usuwa wygasłe klucze idempotencji API oraz przeterminowane logi dostarczeń webhooków. */
class PurgeShopApiLogs
{
    public function __construct(private Settings $settings) {}

    /** @return array{idempotency_keys: int, webhook_deliveries: int} */
    public function handle(): array
    {
        $now = now();
        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ShopIntegrationApi);
        $retentionDays = max(1, (int) ($config['webhook_log_retention_days'] ?? 14));

        $deletedKeys = (int) ShopApiIdempotencyKey::where('expires_at', '<', $now)->delete();
        $deletedDeliveries = (int) ShopWebhookDelivery::where('created_at', '<', $now->copy()->subDays($retentionDays))->delete();

        return [
            'idempotency_keys' => $deletedKeys,
            'webhook_deliveries' => $deletedDeliveries,
        ];
    }
}
