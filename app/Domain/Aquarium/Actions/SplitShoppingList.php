<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Data\CreatorLine;
use App\Domain\Aquarium\Data\ShoppingLocationGroup;
use App\Domain\Aquarium\Data\ShoppingOfferLine;
use App\Domain\Aquarium\Data\ShoppingSplit;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\OfferAvailability;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Dzieli listę pozycji ze wszystkich obszarów katalogu po widocznych ofertach placówek,
 * także bez zapisanego planu w bazie.
 */
class SplitShoppingList
{
    public function __construct(
        private Access $access,
        private PublicOffers $offers,
        private Catalog $catalog,
        private Settings $settings,
    ) {}

    /**
     * @param  list<CreatorLine>  $lines
     */
    public function forLines(?User $actor, array $lines, ?string $city, bool $guestRequiresCity = false): ShoppingSplit
    {
        $this->access->authorize($actor, Feature::CreatorOffers);

        $cityKey = OfferAvailability::cityKey($city);
        $shopping = $this->settings->get(SettingKey::CreatorShopping) === true;
        if ($actor === null && $guestRequiresCity && $cityKey === null) {
            throw ValidationException::withMessages(['city' => 'Wybierz miasto, aby zobaczyć oferty sklepów w okolicy.']);
        }

        /** @var array<string, array<string, int>> $wantedByArea */
        $wantedByArea = [];
        foreach ($lines as $line) {
            if ($line->quantity < 1) {
                continue;
            }
            $wantedByArea[$line->area->value][$line->catalogId] = ($wantedByArea[$line->area->value][$line->catalogId] ?? 0) + $line->quantity;
        }

        /** @var array<int, array{locationId: int, shopId: int, shop: string, location: string, address: string, city: string, items: array<string, non-empty-list<ShoppingOfferLine>>, lines: list<ShoppingOfferLine>}> $perLocation */
        $perLocation = [];
        $missing = [];

        foreach (Area::cases() as $area) {
            $wantedMap = $wantedByArea[$area->value] ?? [];
            if ($wantedMap === []) {
                continue;
            }
            $ids = array_keys($wantedMap);
            $names = $this->catalog->labels($area, $ids);
            $offersByRecord = $this->offers->forRecords($area, $ids, $shopping ? $city : null);

            foreach ($wantedMap as $id => $wanted) {
                $name = $names[$id] ?? $id;
                $found = array_values(array_filter(
                    $offersByRecord[$id] ?? [],
                    fn (PublicOffer $o) => $o->freeQty > 0 && ($shopping || $cityKey === null || OfferAvailability::cityKey($o->locationCity) === $cityKey),
                ));
                if ($found === []) {
                    $missing[] = ['area' => $area, 'id' => $id, 'name' => $name, 'wanted' => $wanted];

                    continue;
                }
                $itemKey = $area->value.':'.$id;
                foreach ($found as $offer) {
                    $perLocation[$offer->locationId] ??= [
                        'locationId' => $offer->locationId,
                        'shopId' => $offer->shopId,
                        'shop' => $offer->shopName,
                        'location' => $offer->locationName,
                        'address' => $offer->locationAddress,
                        'city' => $offer->locationCity,
                        'items' => [],
                        'lines' => [],
                    ];
                    $offerLine = new ShoppingOfferLine(
                        $area,
                        $id,
                        $name,
                        $wanted,
                        $offer->id,
                        $offer->variant,
                        $offer->freeQty,
                        min($wanted, $offer->freeQty),
                        $offer->priceGrosze,
                        $offer,
                    );
                    $perLocation[$offer->locationId]['items'][$itemKey][] = $offerLine;
                    $perLocation[$offer->locationId]['lines'][] = $offerLine;
                }
            }
        }

        $groups = [];
        foreach ($perLocation as $loc) {
            $coveredCount = count($loc['items']);
            $fullyCoveredCount = 0;
            $totalGrosze = 0;
            $selectedOfferIds = [];
            $inStockCount = 0;

            foreach ($loc['items'] as $itemLines) {
                if (! $shopping) {
                    usort($itemLines, fn (ShoppingOfferLine $a, ShoppingOfferLine $b) => [$a->priceGrosze, $a->offerId] <=> [$b->priceGrosze, $b->offerId]);
                }
                $selected = $itemLines[0];
                $selectedOfferIds[] = $selected->offerId;
                $coverageLines = $shopping ? [$selected] : $itemLines;
                if (array_any($coverageLines, fn (ShoppingOfferLine $line) => $line->takeQty === $line->wanted)) {
                    $fullyCoveredCount++;
                }
                if ($shopping && $selected->offer->inStock) {
                    $inStockCount++;
                }
                $totalGrosze += $selected->priceGrosze * $selected->takeQty;
            }

            $groups[] = new ShoppingLocationGroup(
                $loc['locationId'],
                $loc['shopId'],
                $loc['shop'],
                $loc['location'],
                $loc['address'],
                $loc['city'],
                $coveredCount,
                $fullyCoveredCount,
                $totalGrosze,
                $loc['lines'],
                $selectedOfferIds,
                $inStockCount,
                $shopping && $cityKey !== null && OfferAvailability::cityKey($loc['city']) !== $cityKey,
            );
        }

        usort(
            $groups,
            fn (ShoppingLocationGroup $a, ShoppingLocationGroup $b) => [-$a->inStockCount, -$a->coveredCount, -$a->fullyCoveredCount, $a->totalGrosze, $a->shop, $a->location]
                <=> [-$b->inStockCount, -$b->coveredCount, -$b->fullyCoveredCount, $b->totalGrosze, $b->shop, $b->location],
        );

        return new ShoppingSplit($groups, $missing, $cityKey === null ? null : trim((string) $city));
    }
}
