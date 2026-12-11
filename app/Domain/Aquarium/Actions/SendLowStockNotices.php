<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Calculators\SupplyForecast;
use App\Domain\Aquarium\Contracts\LowStockNotifier;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Notifications\LowStockNotice;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Notifications\Contracts\MobilePushDevices;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\PushSubscriptions;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\CustomerPurchases;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\PublicOffer;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dzienna wysyłka powiadomień (e-mail, Web Push, mobilny push) o kończących się zapasach
 * przez bramę NotificationGate (idempotentnie per epizod uzupełnienia przez `tank_supply_low_stock_notices`).
 * Zapasy bez harmonogramu lub danych do prognozy są pomijane.
 */
class SendLowStockNotices implements LowStockNotifier
{
    public function __construct(
        private Settings $settings,
        private ResolveAccess $access,
        private Accounts $accounts,
        private Preferences $preferences,
        private PushSubscriptions $pushSubscriptions,
        private Catalog $catalog,
        private PublicOffers $offers,
        private ?NotificationGate $gate = null,
        private ?MobilePushDevices $mobilePushDevices = null,
        private ?CustomerPurchases $customerPurchases = null,
        private ?Access $aquariumAccess = null,
    ) {}

    public function handle(CarbonInterface $localNow): int
    {
        $pushConfig = (array) $this->settings->get(SettingKey::PushNotifications);
        $pushGlobalEnabled = (bool) ($pushConfig['enabled'] ?? false);
        $mobilePushConfig = (array) $this->settings->get(SettingKey::MobilePush);
        $mobilePushEnabled = (bool) ($mobilePushConfig['enabled'] ?? false);

        $suppliesConfig = (array) $this->settings->get(SettingKey::Supplies);
        $defaultSupplies = (array) SettingKey::Supplies->default();
        $leadDays = (int) ($suppliesConfig['low_stock_lead_days'] ?? $defaultSupplies['low_stock_lead_days'] ?? 7);

        $utcNow = Carbon::instance($localNow)->copy()->utc();

        $supplies = TankSupply::query()
            ->active()
            ->whereNotNull('dose_amount')
            ->whereNotNull('interval_days')
            ->where('interval_days', '>=', 1)
            ->with(['tank', 'events'])
            ->orderBy('id')
            ->get();

        if ($supplies->isEmpty()) {
            return 0;
        }

        /** @var list<array{supply: TankSupply, user_id: int, tank_id: int, tank_name: string, days_remaining: int}> $candidates */
        $candidates = [];
        foreach ($supplies as $supply) {
            $tank = $supply->tank;
            if ($tank === null) {
                continue;
            }

            $events = $supply->events->map(static fn (TankSupplyEvent $e): array => [
                'occurred_at' => $e->occurred_at,
                'delta_amount' => (float) $e->delta_amount,
            ])->all();

            $projection = SupplyForecast::calculate(
                remainingAmount: (float) $supply->remaining_amount,
                balanceAt: $supply->balance_at,
                doseAmount: $supply->dose_amount !== null ? (float) $supply->dose_amount : null,
                dosePerLiters: $supply->dose_per_liters !== null ? (float) $supply->dose_per_liters : null,
                tankVolumeLiters: $tank->volume_liters,
                intervalDays: $supply->interval_days,
                events: $events,
                now: $utcNow,
            );

            if (! $projection->hasSchedule
                || $projection->missingDataReason !== null
                || $projection->daysRemaining === null
                || $projection->daysRemaining > $leadDays) {
                continue;
            }

            $candidates[] = [
                'supply' => $supply,
                'user_id' => $tank->user_id,
                'tank_id' => $tank->id,
                'tank_name' => $tank->name,
                'days_remaining' => $projection->daysRemaining,
            ];
        }

        if ($candidates === []) {
            return 0;
        }

        $candidateSupplyIds = array_map(
            static fn (array $entry): int => $entry['supply']->id,
            $candidates,
        );
        $lastRestockBySupply = $this->lastRestockEventIds($candidateSupplyIds);

        /** @var array<int, list<array{supply: TankSupply, tank_id: int, tank_name: string, days_remaining: int, episode_key: string}>> $byUser */
        $byUser = [];
        foreach ($candidates as $entry) {
            $byUser[$entry['user_id']][] = [
                'supply' => $entry['supply'],
                'tank_id' => $entry['tank_id'],
                'tank_name' => $entry['tank_name'],
                'days_remaining' => $entry['days_remaining'],
                'episode_key' => 'restock:'.($lastRestockBySupply[$entry['supply']->id] ?? 0),
            ];
        }

        $userIds = array_keys($byUser);
        $subscribedIds = $pushGlobalEnabled
            ? array_flip($this->pushSubscriptions->userIdsWithSubscriptions($userIds))
            : [];
        $mobileDeviceIds = $mobilePushEnabled
            ? array_flip(($this->mobilePushDevices ?? app(MobilePushDevices::class))->userIdsWithDevices($userIds))
            : [];
        $users = $this->accounts->forIds($userIds);

        /** @var list<string> $catalogIds */
        $catalogIds = array_values(array_unique(array_map(
            static fn (array $entry): string => $entry['supply']->catalog_id,
            $candidates,
        )));
        $labels = $this->catalog->labels(Area::Care, $catalogIds);

        /** @var array<string, list<PublicOffer>>|null $offersByRecord */
        $offersByRecord = null;
        $gate = $this->gate ?? app(NotificationGate::class);
        $purchasesContract = $this->customerPurchases ?? app(CustomerPurchases::class);
        $aquariumAccess = $this->aquariumAccess ?? app(Access::class);
        $sent = 0;

        foreach ($byUser as $userId => $userEntries) {
            $user = $users->get($userId);
            if ($user === null || $user->isSuspended()) {
                continue;
            }

            if (! $this->access->handle($user, Feature::TankSupplies)->allowed) {
                continue;
            }

            $canEmail = $this->preferences->allowsEmail($user->id, Topic::LowStock);
            $hasPushTarget = isset($subscribedIds[$userId]) || isset($mobileDeviceIds[$userId]);
            $canPush = $hasPushTarget
                && $this->access->handle($user, Feature::PushNotifications)->allowed
                && $this->preferences->allowsPush($user->id, Topic::LowStock);

            if (! $canEmail && ! $canPush) {
                continue;
            }

            if (! $gate->hasDailyQuota($user->id, $utcNow)) {
                continue;
            }

            $eligibleEntries = array_values(array_filter(
                $userEntries,
                static fn (array $entry): bool => ! $aquariumAccess->isSupplyReadOnly($user, $entry['supply']),
            ));
            if ($eligibleEntries === []) {
                continue;
            }

            $canOffers = $this->access->handle($user, Feature::PublicOffers)->allowed;
            if ($canOffers && $offersByRecord === null) {
                $offersByRecord = $this->offers->forRecords(Area::Care, $catalogIds);
            }
            $recordOffers = $canOffers ? $offersByRecord : [];

            /** @var list<string> $userCatalogIds */
            $userCatalogIds = array_values(array_unique(array_map(
                static fn (array $entry): string => $entry['supply']->catalog_id,
                $eligibleEntries,
            )));
            $lastPurchases = $purchasesContract->lastPurchasedForUser($user->id, Area::Care, $userCatalogIds);

            /**
             * @var list<array{
             *     supply_id: int,
             *     catalog_id: string,
             *     episode_key: string,
             *     tank_id: int,
             *     tank_name: string,
             *     product_name: string,
             *     days_remaining: int,
             *     offers_url: string|null,
             *     last_purchase: array{offer_id: int, shop_name: string, price_grosze: int, purchased_at: string}|null,
             * }> $items
             */
            $items = DB::transaction(function () use ($eligibleEntries, $labels, $recordOffers, $lastPurchases, $utcNow): array {
                $claimed = [];
                foreach ($eligibleEntries as $entry) {
                    $supply = $entry['supply'];
                    $inserted = DB::table('tank_supply_low_stock_notices')->insertOrIgnore([
                        'supply_id' => $supply->id,
                        'episode_key' => $entry['episode_key'],
                        'sent_at' => $utcNow,
                    ]);

                    if ($inserted === 1) {
                        DB::table('tank_supplies')
                            ->where('id', $supply->id)
                            ->update(['low_stock_notified_at' => $utcNow]);

                        $hasOffer = $this->hasAvailableOffer($recordOffers[$supply->catalog_id] ?? []);
                        $lastPurchase = $lastPurchases[$supply->catalog_id] ?? null;

                        $claimed[] = [
                            'supply_id' => $supply->id,
                            'catalog_id' => $supply->catalog_id,
                            'episode_key' => $entry['episode_key'],
                            'tank_id' => $entry['tank_id'],
                            'tank_name' => $entry['tank_name'],
                            'product_name' => $labels[$supply->catalog_id] ?? $supply->catalog_id,
                            'days_remaining' => $entry['days_remaining'],
                            'offers_url' => $hasOffer
                                ? route('catalog.show', ['care', $supply->catalog_id], false)
                                : null,
                            'last_purchase' => $lastPurchase !== null ? [
                                'offer_id' => $lastPurchase->offerId,
                                'shop_name' => $lastPurchase->shopName,
                                'price_grosze' => $lastPurchase->priceGrosze,
                                'purchased_at' => $lastPurchase->purchasedAt->toIso8601String(),
                            ] : null,
                        ];
                    }
                }

                return $claimed;
            });

            if ($items !== []) {
                $episodeFingerprint = implode('|', array_map(
                    static fn (array $item): string => $item['supply_id'].':'.$item['episode_key'],
                    $items,
                ));
                $idempotencyKey = 'low_stock:'.hash('sha256', $episodeFingerprint);

                $result = $gate->send(
                    $user,
                    new LowStockNotice($items),
                    Topic::LowStock,
                    now: $utcNow,
                    allowPushOnly: $canPush,
                    idempotencyKey: $idempotencyKey,
                );

                if ($result->isDispatched()) {
                    $sent += count($items);
                } else {
                    $this->releaseClaimedEpisodes($items);
                }
            }
        }

        return $sent;
    }

    /**
     * @param  list<array{supply_id: int, episode_key: string}>  $items
     */
    private function releaseClaimedEpisodes(array $items): void
    {
        DB::transaction(static function () use ($items): void {
            foreach ($items as $item) {
                DB::table('tank_supply_low_stock_notices')
                    ->where('supply_id', $item['supply_id'])
                    ->where('episode_key', $item['episode_key'])
                    ->delete();

                $hasOther = DB::table('tank_supply_low_stock_notices')
                    ->where('supply_id', $item['supply_id'])
                    ->exists();
                if (! $hasOther) {
                    DB::table('tank_supplies')
                        ->where('id', $item['supply_id'])
                        ->update(['low_stock_notified_at' => null]);
                }
            }
        });
    }

    /**
     * @param  list<int>  $supplyIds
     * @return array<int, int>
     */
    private function lastRestockEventIds(array $supplyIds): array
    {
        if ($supplyIds === []) {
            return [];
        }

        $rows = DB::table('tank_supply_events')
            ->whereIn('supply_id', $supplyIds)
            ->where('delta_amount', '>', 0)
            ->groupBy('supply_id')
            ->selectRaw('supply_id, MAX(id) as last_id')
            ->pluck('last_id', 'supply_id');

        $result = [];
        foreach ($rows as $supplyId => $lastId) {
            $result[(int) $supplyId] = (int) $lastId;
        }

        return $result;
    }

    /** @param  list<PublicOffer>  $offers */
    private function hasAvailableOffer(array $offers): bool
    {
        foreach ($offers as $offer) {
            if ($offer->freeQty > 0) {
                return true;
            }
        }

        return false;
    }
}
