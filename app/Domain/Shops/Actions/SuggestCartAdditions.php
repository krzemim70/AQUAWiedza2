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
use App\Domain\Shops\Data\PublicOffer;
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
            ->with('activeShippingMethods')
            ->where('id', $data->locationId)
            ->where('shop_id', $data->shopId)
            ->where('active', true)
            ->first();

        $hasNonShippableInCart = DB::table('shop_cart_items')
            ->join('shop_offers', 'shop_offers.id', '=', 'shop_cart_items.offer_id')
            ->where('shop_cart_items.user_id', $data->user->id)
            ->where('shop_offers.shop_id', $data->shopId)
            ->where('shop_offers.location_id', $data->locationId)
            ->where(static function ($q): void {
                $q->where('shop_offers.shippable', false)
                    ->orWhere('shop_offers.area', Area::Fauna->value);
            })
            ->exists();
        $shippingEligible = ! $hasNonShippableInCart;

        $offersDelivery = false;
        $threshold = null;
        $thresholdSource = null;
        $thresholdLabel = null;

        if ($location !== null && OnlinePayments::isAvailable()) {
            /** @var list<array{threshold: int, source: string, label: string, priority: int}> $candidates */
            $candidates = [];

            if ($location->offersDelivery()) {
                $offersDelivery = true;
                if ($location->delivery_free_from_grosze !== null && $location->delivery_free_from_grosze > 0) {
                    $candidates[] = [
                        'threshold' => $location->delivery_free_from_grosze,
                        'source' => 'delivery',
                        'label' => 'dowóz lokalny',
                        'priority' => 0,
                    ];
                }
            }

            if ($shippingEligible && $location->offersShipping()) {
                $offersDelivery = true;
                foreach ($location->activeShippingMethods as $method) {
                    if ($method->free_from_grosze !== null && $method->free_from_grosze > 0) {
                        $candidates[] = [
                            'threshold' => $method->free_from_grosze,
                            'source' => 'shipping',
                            'label' => 'wysyłka: '.$method->name,
                            'priority' => 1,
                        ];
                    }
                }
            }

            if ($candidates !== []) {
                usort($candidates, static fn (array $a, array $b): int => [$a['threshold'], $a['priority']] <=> [$b['threshold'], $b['priority']]);
                $threshold = $candidates[0]['threshold'];
                $thresholdSource = $candidates[0]['source'];
                $thresholdLabel = $candidates[0]['label'];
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
                freeDeliverySource: $thresholdSource,
                freeDeliveryLabel: $thresholdLabel,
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
            shippableOnly: $thresholdSource === 'shipping',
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
                freeDeliverySource: $thresholdSource,
                freeDeliveryLabel: $thresholdLabel,
            );
        }

        /** @var array<string, list<string>> $legacyIdsByArea */
        $legacyIdsByArea = [];
        foreach ($candidates as $offer) {
            $legacyIdsByArea[$offer->area->value][] = $offer->legacyId;
        }

        /** @var array<string, array<string, string>> $labelsByArea */
        $labelsByArea = [];
        foreach ($legacyIdsByArea as $areaValue => $ids) {
            $area = Area::from($areaValue);
            $uniqueIds = array_values(array_unique($ids));
            $labelsByArea[$areaValue] = $this->catalog->labels($area, $uniqueIds);
        }

        $thumbnails = $this->catalog->offerThumbnails(
            array_map(
                static fn (PublicOffer $offer): array => [
                    'area' => $offer->area,
                    'legacy_id' => $offer->legacyId,
                    'shop_id' => $offer->shopId,
                ],
                $candidates,
            ),
        );

        $suggestions = [];
        foreach ($candidates as $offer) {
            $areaValue = $offer->area->value;
            $thumb = $thumbnails[$areaValue.':'.$offer->legacyId.':'.$offer->shopId] ?? null;
            $suggestions[] = new CartSuggestion(
                offer: $offer,
                recordName: $labelsByArea[$areaValue][$offer->legacyId] ?? $offer->legacyId,
                area: $offer->area,
                thumbnailUrl: $thumb['url'] ?? null,
                thumbnailIsFallback: $thumb['is_fallback'] ?? false,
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
            freeDeliverySource: $thresholdSource,
            freeDeliveryLabel: $thresholdLabel,
        );
    }
}
