<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Locations\LocationResource;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/** Alert w panelu sklepu o ukrytych ofertach tylko do odbioru z powodu niepełnego adresu lub braku współrzędnych placówki. */
class IncompletePickupLocationsAlert extends Widget
{
    protected string $view = 'filament.shop.widgets.incomplete-pickup-locations-alert';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -10;

    public static function canView(): bool
    {
        $shop = Filament::getTenant();
        if (! $shop instanceof Shop || ! $shop->supportsProducts()) {
            return false;
        }

        return self::hiddenOfferCount($shop->id) > 0;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Filament::getTenant();
        $user = Filament::auth()->user();

        if (! $shop instanceof Shop) {
            return ['hiddenCount' => 0, 'locations' => [], 'locationsUrl' => null];
        }

        $hiddenByLocation = Offer::query()
            ->where('shop_id', $shop->id)
            ->live()
            ->whereNot(static fn ($q) => $q->eligibleForPublicListing())
            ->selectRaw('location_id, COUNT(*) as aggregate')
            ->groupBy('location_id')
            ->pluck('aggregate', 'location_id')
            ->all();

        $locations = $hiddenByLocation === []
            ? []
            : Location::query()
                ->where('shop_id', $shop->id)
                ->whereIn('id', array_keys($hiddenByLocation))
                ->orderBy('name')
                ->get(['id', 'name', 'city'])
                ->map(static fn (Location $loc): array => [
                    'name' => $loc->name,
                    'city' => trim($loc->city) !== '' ? $loc->city : 'brak danych',
                    'count' => (int) ($hiddenByLocation[$loc->id] ?? 0),
                ])
                ->values()
                ->all();

        $canManageLocations = $user instanceof User && app(Access::class)->isOwner($user, $shop->id);

        return [
            'hiddenCount' => array_sum(array_map('intval', $hiddenByLocation)),
            'locations' => $locations,
            'locationsUrl' => $canManageLocations ? LocationResource::getUrl('index', ['tenant' => $shop]) : null,
        ];
    }

    private static function hiddenOfferCount(int $shopId): int
    {
        return Offer::query()
            ->where('shop_id', $shopId)
            ->live()
            ->whereNot(static fn ($q) => $q->eligibleForPublicListing())
            ->count();
    }
}
