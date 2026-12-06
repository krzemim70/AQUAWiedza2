<?php

namespace App\Domain\Shops\Actions;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\CartSuggestion;
use App\Domain\Shops\Data\CartUpsellSuggestions;
use App\Domain\Shops\Data\SuggestCartAdditionsData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\OnlinePayments;
use Illuminate\Support\Facades\DB;

/**
 * Proponuje dodatkowe oferty z tej samej placówki sklepu do uzupełnienia koszyka (okno po dodaniu i strona /koszyk).
 * Przy aktywnym progu darmowego dowozu zawęża oferty do przedziału `[0,01 zł, round(brakująca kwota * mnożnik)]`;
 * bez progu (lub po jego osiągnięciu) dobiera oferty z placówki bez ograniczenia ceny (najpierw „Na stanie”, potem promocje).
 */
class SuggestCartAdditions
{
    public function __construct(
        private PublicOffers $offers,
        private Catalog $catalog,
        private Access $access,
        private Settings $settings,
    ) {}

    public function handle(SuggestCartAdditionsData $data): CartUpsellSuggestions
    {
        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::CartUpsell);
        $enabled = (bool) ($config['enabled'] ?? true);
        $multiplier = max(0.01, (float) ($config['free_delivery_multiplier'] ?? 1.2));
        $defaultLimit = $data->context === 'cart'
            ? (int) ($config['cart_items'] ?? 4)
            : (int) ($config['modal_items'] ?? 6);
        $limit = $data->limit ?? $defaultLimit;

        $location = Location::query()
            ->where('id', $data->locationId)
            ->where('shop_id', $data->shopId)
            ->where('active', true)
            ->first();

        $offersDelivery = false;
        $threshold = null;
        if ($location !== null && OnlinePayments::isAvailable() && $location->offersDelivery()) {
            $offersDelivery = true;
            if ($location->delivery_free_from_grosze !== null && $location->delivery_free_from_grosze > 0) {
                $threshold = $location->delivery_free_from_grosze;
            }
        }

        $subtotal = max(0, $data->subtotalGrosze);
        $missing = $threshold !== null ? max(0, $threshold - $subtotal) : null;
        $freeReached = $threshold !== null && $missing === 0;

        if (! $enabled || $limit <= 0 || $location === null || $this->access->isMember($data->user, $data->shopId)) {
            return new CartUpsellSuggestions(
                enabled: $enabled,
                offersDelivery: $offersDelivery,
                freeDeliveryThresholdGrosze: $threshold,
                subtotalGrosze: $subtotal,
                missingGrosze: $missing,
                freeDeliveryReached: $freeReached,
                maxPriceGrosze: null,
                suggestions: [],
            );
        }

        $minPriceGrosze = null;
        $maxPriceGrosze = null;
        if ($missing !== null && $missing > 0) {
            $minPriceGrosze = 1;
            $maxPriceGrosze = max(1, (int) round($missing * $multiplier));
        }

        /** @var list<int> $cartOfferIds */
        $cartOfferIds = DB::table('shop_cart_items')
            ->where('user_id', $data->user->id)
            ->pluck('offer_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        $excludeIds = array_values(array_unique([...$data->excludeOfferIds, ...$cartOfferIds]));

        $candidates = $this->offers->forShopLocationInPriceRange(
            shopId: $data->shopId,
            locationId: $data->locationId,
            minPriceGrosze: $minPriceGrosze,
            maxPriceGrosze: $maxPriceGrosze,
            excludeOfferIds: $excludeIds,
            limit: $limit,
        );

        if ($candidates === []) {
            return new CartUpsellSuggestions(
                enabled: $enabled,
                offersDelivery: $offersDelivery,
                freeDeliveryThresholdGrosze: $threshold,
                subtotalGrosze: $subtotal,
                missingGrosze: $missing,
                freeDeliveryReached: $freeReached,
                maxPriceGrosze: $maxPriceGrosze,
                suggestions: [],
            );
        }

        /** @var array<string, list<string>> $legacyIdsByArea */
        $legacyIdsByArea = [];
        foreach ($candidates as $offer) {
            $legacyIdsByArea[$offer->area->value][] = $offer->legacyId;
        }

        /** @var array<string, array<string, string>> $labelsByArea */
        $labelsByArea = [];
        /** @var array<string, array<string, string>> $thumbnailsByArea */
        $thumbnailsByArea = [];
        foreach ($legacyIdsByArea as $areaValue => $ids) {
            $area = Area::from($areaValue);
            $uniqueIds = array_values(array_unique($ids));
            $labelsByArea[$areaValue] = $this->catalog->labels($area, $uniqueIds);
            $thumbnailsByArea[$areaValue] = $this->catalog->thumbnails($area, $uniqueIds);
        }

        $suggestions = [];
        foreach ($candidates as $offer) {
            $areaValue = $offer->area->value;
            $suggestions[] = new CartSuggestion(
                offer: $offer,
                recordName: $labelsByArea[$areaValue][$offer->legacyId] ?? $offer->legacyId,
                area: $offer->area,
                thumbnailUrl: $thumbnailsByArea[$areaValue][$offer->legacyId] ?? null,
            );
        }

        return new CartUpsellSuggestions(
            enabled: $enabled,
            offersDelivery: $offersDelivery,
            freeDeliveryThresholdGrosze: $threshold,
            subtotalGrosze: $subtotal,
            missingGrosze: $missing,
            freeDeliveryReached: $freeReached,
            maxPriceGrosze: $maxPriceGrosze,
            suggestions: $suggestions,
        );
    }
}
