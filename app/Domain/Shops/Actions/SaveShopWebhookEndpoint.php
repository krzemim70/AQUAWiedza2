<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\SaveShopWebhookEndpointResult;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopWebhookEvent;
use App\Domain\Shops\Webhooks\WebhookUrlValidator;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Zapisuje lub aktualizuje konfigurację endpointu webhooków sklepu (z ochroną SSRF).
 * Sekret podpisu HMAC-SHA256 jest generowany przy utworzeniu i zwracany wyłącznie jeden raz.
 */
class SaveShopWebhookEndpoint
{
    public function __construct(
        private Access $access,
        private WebhookUrlValidator $urlValidator,
    ) {}

    /**
     * @param  list<string>  $events
     */
    public function handle(
        User|ShopApiActor $actor,
        Shop $shop,
        string $url,
        array $events,
        bool $active = true,
    ): SaveShopWebhookEndpointResult {
        $this->authorize($actor, $shop->id);

        $trimmedUrl = trim($url);
        $normalizedEvents = array_values(array_unique(array_map('strval', $events)));

        Validator::make([
            'url' => $trimmedUrl,
            'events' => $normalizedEvents,
        ], [
            'url' => ['required', 'string', 'max:512'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', Rule::in(ShopWebhookEvent::subscribableValues())],
        ], [], [
            'url' => 'adres URL webhooka',
            'events' => 'zdarzenia webhooka',
        ])->validate();

        $this->urlValidator->assertValid($trimmedUrl);

        return DB::transaction(function () use ($actor, $shop, $trimmedUrl, $normalizedEvents, $active): SaveShopWebhookEndpointResult {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->authorize($actor, $lockedShop->id);

            $endpoint = ShopWebhookEndpoint::where('shop_id', $lockedShop->id)->lockForUpdate()->first();
            $plainSecret = null;

            if ($endpoint === null) {
                $plainSecret = 'whsec_'.bin2hex(random_bytes(24));
                $endpoint = ShopWebhookEndpoint::create([
                    'shop_id' => $lockedShop->id,
                    'url' => $trimmedUrl,
                    'signing_secret_encrypted' => $plainSecret,
                    'events' => $normalizedEvents,
                    'active' => $active,
                    'consecutive_failures' => 0,
                    'disabled_at' => $active ? null : now(),
                    'disabled_reason' => $active ? null : 'Wyłączony ręcznie przez sklep.',
                ]);
            } else {
                $updates = [
                    'url' => $trimmedUrl,
                    'events' => $normalizedEvents,
                    'active' => $active,
                ];

                if ($active) {
                    $updates['consecutive_failures'] = 0;
                    $updates['disabled_at'] = null;
                    $updates['disabled_reason'] = null;
                } elseif ($endpoint->active) {
                    $updates['disabled_at'] = now();
                    $updates['disabled_reason'] = 'Wyłączony ręcznie przez sklep.';
                }

                $endpoint->forceFill($updates)->save();
            }

            $entry = activity()
                ->performedOn($lockedShop)
                ->withProperties([
                    'endpoint_id' => $endpoint->id,
                    'url' => $endpoint->url,
                    'events' => $normalizedEvents,
                    'active' => $active,
                    ...($actor instanceof ShopApiActor ? [
                        'token_id' => $actor->tokenId,
                        'token_name' => $actor->tokenName,
                    ] : []),
                ]);

            if ($actor instanceof User) {
                $entry->causedBy($actor);
            }

            $entry->log('Zapisano konfigurację endpointu webhooków sklepu.');

            return new SaveShopWebhookEndpointResult(
                endpoint: $endpoint->refresh(),
                plainSecret: $plainSecret,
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
