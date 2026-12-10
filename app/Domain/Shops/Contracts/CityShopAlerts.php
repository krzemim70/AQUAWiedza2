<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Data\CityShopAlertSummary;
use App\Domain\Shops\Models\CityShopAlert;
use App\Domain\Shops\OfferAvailability;

/** Kontrakt odczytu próśb użytkownika o powiadomienie po pojawieniu się sklepu w mieście. */
class CityShopAlerts
{
    /** @return list<CityShopAlertSummary> */
    public function forUser(int $userId): array
    {
        return CityShopAlert::query()
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (CityShopAlert $alert): CityShopAlertSummary => new CityShopAlertSummary(
                id: $alert->id,
                cityKey: $alert->city_key,
                cityLabel: $alert->city_label,
                createdAt: $alert->created_at,
            ))
            ->values()
            ->all();
    }

    public function hasForUser(int $userId, ?string $city): bool
    {
        $cityKey = OfferAvailability::cityKey($city);
        if ($cityKey === null) {
            return false;
        }

        return CityShopAlert::query()
            ->where('user_id', $userId)
            ->where('city_key', $cityKey)
            ->exists();
    }

    public function findForUser(int $userId, int $alertId): ?CityShopAlert
    {
        return CityShopAlert::query()
            ->where('user_id', $userId)
            ->whereKey($alertId)
            ->first();
    }
}
