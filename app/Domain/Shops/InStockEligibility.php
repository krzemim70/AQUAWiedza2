<?php

namespace App\Domain\Shops;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Data\InStockDecision;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\StockSource;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Jedna reguła kwalifikacji ofert do statusu „Na stanie” (wspólna dla odczytu publicznego, koszyka i API).
 * Oferta traci status natychmiast po upływie progu świeżości, utracie prawa zapisu w magazynie,
 * braku zweryfikowanego konta submerchanta lub zawieszeniu sklepu za anulowania.
 */
class InStockEligibility
{
    public function __construct(
        private Access $access,
        private Settings $settings,
        private MerchantVerification $merchants,
        private ?Catalog $catalog = null,
    ) {}

    public function isEligible(Offer $offer, ?DateTimeInterface $at = null): bool
    {
        return $this->evaluate($offer, $at)->eligible;
    }

    public function evaluate(
        Offer $offer,
        ?DateTimeInterface $at = null,
        ?bool $catalogActive = null,
        ?bool $merchantVerified = null,
        ?bool $canWriteBackoffice = null,
    ): InStockDecision {
        $now = $at === null ? now() : Carbon::instance($at);

        if (! OnlinePayments::isAvailable()) {
            return new InStockDecision(false, 'online_payments_disabled');
        }

        if ($offer->state !== OfferState::Published) {
            return new InStockDecision(false, 'offer_not_published');
        }
        if ($offer->valid_from->gt($now) || $offer->valid_to->lte($now)) {
            return new InStockDecision(false, 'offer_outside_validity');
        }
        if ($offer->free_qty <= 0) {
            return new InStockDecision(false, 'out_of_stock');
        }

        $shop = $offer->shop;
        $location = $offer->location;

        if ($shop->state !== ShopState::Active) {
            return new InStockDecision(false, 'shop_not_active');
        }
        if (! $location->active) {
            return new InStockDecision(false, 'location_inactive');
        }
        if ($shop->in_stock_suspended_at !== null) {
            return new InStockDecision(false, 'shop_in_stock_suspended');
        }

        if ($catalogActive === null) {
            $catalogActive = $this->catalogContract()->labels($offer->area, [$offer->legacy_id]) !== [];
        }
        if (! $catalogActive) {
            return new InStockDecision(false, 'catalog_record_inactive');
        }

        if ($merchantVerified === null) {
            $merchantVerified = $this->merchants->verifiedByShopIds([$shop->id])[$shop->id] ?? false;
        }
        if (! $merchantVerified) {
            return new InStockDecision(false, 'merchant_kyc_unverified');
        }

        return match ($offer->stock_source) {
            StockSource::Manual => new InStockDecision(false, 'manual_stock_source'),
            StockSource::Backoffice => $this->evaluateBackoffice($offer, $canWriteBackoffice),
            StockSource::Integration => $this->evaluateIntegration($offer, $now),
        };
    }

    /**
     * Wsadowa ocena kwalifikacji „Na stanie” dla kolekcji ofert bez zapytań N+1.
     *
     * @param  iterable<Offer>  $offers
     * @return array<int, bool> mapa `offer_id => bool`
     */
    public function forOffers(iterable $offers, ?DateTimeInterface $at = null, bool $assumeCatalogActive = false): array
    {
        $list = [];
        $shopIds = [];
        $byArea = [];

        foreach ($offers as $offer) {
            $list[] = $offer;
            $shopIds[] = $offer->shop_id;
            if (! $assumeCatalogActive) {
                $byArea[$offer->area->value][] = $offer->legacy_id;
            }
        }

        if ($list === []) {
            return [];
        }

        $verified = $this->merchants->verifiedByShopIds(array_values(array_unique($shopIds)));
        $present = [];
        if (! $assumeCatalogActive) {
            foreach ($byArea as $areaValue => $legacyIds) {
                $present[$areaValue] = $this->catalogContract()->labels(
                    Area::from($areaValue),
                    array_values(array_unique($legacyIds)),
                );
            }
        }

        /** @var array<int, bool> $backofficeWriteCache */
        $backofficeWriteCache = [];
        $result = [];

        foreach ($list as $offer) {
            $catalogOk = $assumeCatalogActive || isset($present[$offer->area->value][$offer->legacy_id]);
            $canWrite = null;
            if ($offer->stock_source === StockSource::Backoffice) {
                $shopId = $offer->shop_id;
                if (! array_key_exists($shopId, $backofficeWriteCache)) {
                    $backofficeWriteCache[$shopId] = $this->access->canWriteBackoffice($offer->shop);
                }
                $canWrite = $backofficeWriteCache[$shopId];
            }

            $result[$offer->id] = $this->evaluate(
                $offer,
                $at,
                $catalogOk,
                $verified[$offer->shop_id] ?? false,
                $canWrite,
            )->eligible;
        }

        return $result;
    }

    /**
     * Parametry polityki „Na stanie” z wersjonowanego ustawienia `SettingKey::ShopInStockPolicy`.
     *
     * @return array{integration_freshness_minutes: int, cancel_rate_window_days: int, cancel_rate_max_bps: int, cancel_rate_min_orders: int}
     */
    public function policy(): array
    {
        /** @var array<string, mixed> $raw */
        $raw = $this->settings->get(SettingKey::ShopInStockPolicy);

        return [
            'integration_freshness_minutes' => (int) ($raw['integration_freshness_minutes'] ?? 15),
            'cancel_rate_window_days' => (int) ($raw['cancel_rate_window_days'] ?? 30),
            'cancel_rate_max_bps' => (int) ($raw['cancel_rate_max_bps'] ?? 500),
            'cancel_rate_min_orders' => (int) ($raw['cancel_rate_min_orders'] ?? 10),
        ];
    }

    /**
     * Reguła przekroczenia progu wskaźnika anulowań zamówień „Na stanie” w arytmetyce całkowitoliczbowej.
     * Punkt rozszerzenia dla akcji oceny wskaźnika anulowań w kolejnym pakiecie.
     */
    public static function exceedsCancellationThreshold(
        int $cancelledInStockCount,
        int $paidInStockCount,
        int $maxBps,
        int $minOrders,
    ): bool {
        return $paidInStockCount >= $minOrders
            && $cancelledInStockCount * 10000 > $paidInStockCount * $maxBps;
    }

    private function evaluateBackoffice(Offer $offer, ?bool $canWriteBackoffice): InStockDecision
    {
        if ($offer->stock_item_id === null) {
            return new InStockDecision(false, 'missing_stock_item');
        }

        $canWrite = $canWriteBackoffice ?? $this->access->canWriteBackoffice($offer->shop);
        if (! $canWrite) {
            return new InStockDecision(false, 'backoffice_write_blocked');
        }

        return new InStockDecision(true, 'in_stock_backoffice');
    }

    private function evaluateIntegration(Offer $offer, Carbon $now): InStockDecision
    {
        if ($offer->stock_synced_at === null) {
            return new InStockDecision(false, 'integration_never_synced');
        }

        $freshnessMinutes = $this->policy()['integration_freshness_minutes'];
        $threshold = $now->copy()->subMinutes($freshnessMinutes);

        if ($offer->stock_synced_at->lt($threshold)) {
            return new InStockDecision(false, 'integration_stale');
        }

        return new InStockDecision(
            true,
            'in_stock_integration',
            $offer->stock_synced_at->copy()->addMinutes($freshnessMinutes),
        );
    }

    private function catalogContract(): Catalog
    {
        return $this->catalog ??= app(Catalog::class);
    }
}
