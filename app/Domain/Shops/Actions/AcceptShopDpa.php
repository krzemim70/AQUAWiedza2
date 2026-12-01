<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopDpaAcceptance;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Idempotentna akceptacja aktualnej umowy powierzenia przetwarzania danych (art. 28 RODO) przez właściciela sklepu.
 */
class AcceptShopDpa
{
    public function __construct(private Access $access, private Settings $settings) {}

    public function handle(User $actor, Shop $shop, ?string $expectedVersion = null): ShopDpaAcceptance
    {
        $this->access->authorizeOwner($actor, $shop->id);

        $dpa = $this->settings->get(SettingKey::ShopDpaTerms);
        $currentVersion = (string) ($dpa['version'] ?? '1.0');

        if ($expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw ValidationException::withMessages([
                'version' => "Wersja umowy powierzenia uległa zmianie (aktualna: {$currentVersion}). Zapoznaj się z nową treścią i zaakceptuj ponownie.",
            ]);
        }

        return DB::transaction(function () use ($actor, $shop, $currentVersion): ShopDpaAcceptance {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);

            $existing = ShopDpaAcceptance::query()
                ->where('shop_id', $shop->id)
                ->where('version', $currentVersion)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $acceptance = ShopDpaAcceptance::create([
                'shop_id' => $shop->id,
                'version' => $currentVersion,
                'accepted_by' => $actor->id,
                'accepted_at' => now(),
            ]);

            activity()
                ->causedBy($actor)
                ->performedOn($shop)
                ->withProperties([
                    'dpa_acceptance_id' => $acceptance->id,
                    'version' => $currentVersion,
                ])
                ->log('Zaakceptowano umowę powierzenia przetwarzania danych (RODO).');

            return $acceptance;
        });
    }
}
