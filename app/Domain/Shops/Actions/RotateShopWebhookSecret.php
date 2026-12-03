<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\RotateShopWebhookSecretResult;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Generuje nowy sekret podpisu HMAC-SHA256 z zachowaniem poprzedniego klucza przez okno przejściowe
 * (`SettingKey::ShopIntegrationApi['webhook_secret_grace_hours']`).
 */
class RotateShopWebhookSecret
{
    public function __construct(
        private Access $access,
        private Settings $settings,
    ) {}

    public function handle(User|ShopApiActor $actor, Shop $shop): RotateShopWebhookSecretResult
    {
        $this->authorize($actor, $shop->id);

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ShopIntegrationApi);
        $graceHours = max(1, (int) ($config['webhook_secret_grace_hours'] ?? 24));

        return DB::transaction(function () use ($actor, $shop, $graceHours): RotateShopWebhookSecretResult {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->authorize($actor, $lockedShop->id);

            $endpoint = ShopWebhookEndpoint::where('shop_id', $lockedShop->id)->lockForUpdate()->first();
            if ($endpoint === null) {
                throw ValidationException::withMessages([
                    'endpoint' => 'Najpierw skonfiguruj endpoint webhooków, zanim obrócisz sekret podpisu.',
                ]);
            }

            $newSecret = 'whsec_'.bin2hex(random_bytes(24));
            $expiresAt = now()->addHours($graceHours);

            $endpoint->forceFill([
                'previous_secret_encrypted' => $endpoint->signing_secret_encrypted,
                'previous_secret_expires_at' => $expiresAt,
                'signing_secret_encrypted' => $newSecret,
            ])->save();

            $entry = activity()
                ->performedOn($lockedShop)
                ->withProperties([
                    'endpoint_id' => $endpoint->id,
                    'previous_secret_expires_at' => $expiresAt->toIso8601String(),
                    ...($actor instanceof ShopApiActor ? [
                        'token_id' => $actor->tokenId,
                        'token_name' => $actor->tokenName,
                    ] : []),
                ]);

            if ($actor instanceof User) {
                $entry->causedBy($actor);
            }

            $entry->log('Obrócono sekret podpisu HMAC webhooków sklepu.');

            return new RotateShopWebhookSecretResult(
                endpoint: $endpoint->refresh(),
                newSecret: $newSecret,
                previousSecretExpiresAt: $expiresAt,
            );
        });
    }

    private function authorize(User|ShopApiActor $actor, int $shopId): void
    {
        if ($actor instanceof User) {
            $this->access->authorizeOwner($actor, $shopId);

            return;
        }

        if ($actor->shopId !== $shopId) {
            throw new AuthorizationException('Brak dostępu do konfiguracji webhooków tego sklepu.');
        }
    }
}
