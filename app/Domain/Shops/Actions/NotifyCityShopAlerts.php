<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Shops\Events\LocationActivated;
use App\Domain\Shops\Models\CityShopAlert;
use App\Domain\Shops\Notifications\CityShopOpenedNotice;
use Illuminate\Support\Facades\DB;

/** Wysyła jednorazowe powiadomienie e-mail do użytkowników czekających na sklep w mieście i usuwa prośby. */
class NotifyCityShopAlerts
{
    public function __construct(
        private Accounts $accounts,
        private ?NotificationGate $gate = null,
    ) {}

    public function handle(LocationActivated $event): void
    {
        if ($event->cityKey === '') {
            return;
        }

        /** @var list<int> $userIds */
        $userIds = DB::transaction(function () use ($event): array {
            $alerts = CityShopAlert::query()
                ->where('city_key', $event->cityKey)
                ->lockForUpdate()
                ->get(['id', 'user_id']);

            if ($alerts->isEmpty()) {
                return [];
            }

            CityShopAlert::query()->whereIn('id', $alerts->pluck('id')->all())->delete();

            return $alerts->pluck('user_id')->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();
        }, 3);

        if ($userIds === []) {
            return;
        }

        $gate = $this->gate ?? app(NotificationGate::class);
        $users = $this->accounts->forIds($userIds);
        foreach ($userIds as $userId) {
            $user = $users->get($userId);
            if ($user === null || $user->isSuspended()) {
                continue;
            }

            $gate->send(
                $user,
                new CityShopOpenedNotice($event->shopName, $event->shopSlug, $event->city),
                Topic::CityShops,
            );
        }
    }
}
