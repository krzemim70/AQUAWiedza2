<?php

namespace App\Http\Api;

use App\Domain\Advisor\Engine\Evidence;
use App\Domain\Aquarium\Calculators\SupplyForecast;
use App\Domain\Aquarium\Models\SupplyEventKind;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\KnowledgeBase\RecordSpecValidator;
use App\Domain\Shops\Data\LastPurchase;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\OfferAvailability;
use DateTimeInterface;

/** Formatuje odpowiedzi API v1 dla skanera kodów EAN i zasobów „Moje zapasy”. */
final class MobileSupplyPayload
{
    public const MISSING_DOSAGE_REASON = 'brak danych dawkowania producenta w bazie';

    /** @return list<string> */
    public static function eanCandidates(string $code): array
    {
        $candidates = [$code];
        if (preg_match('/^[0-9]{12}$/', $code) === 1) {
            $candidates[] = '0'.$code;
        } elseif (preg_match('/^0[0-9]{12}$/', $code) === 1) {
            $candidates[] = substr($code, 1);
        }

        return $candidates;
    }

    /** @return array{ean: string, package_amount: float, unit: string, label: string|null}|null */
    public static function matchedPackage(StructuredSpec $spec, string $code): ?array
    {
        $candidates = self::eanCandidates($code);

        foreach ($spec->packages() as $package) {
            if (in_array($package['ean'], $candidates, true)) {
                return [
                    'ean' => $package['ean'],
                    'package_amount' => $package['package_amount'],
                    'unit' => $package['unit'],
                    'label' => $package['label'],
                ];
            }
        }

        if (
            $spec->ean !== null
            && in_array($spec->ean, $candidates, true)
            && isset($spec->attributes['package_amount'], $spec->attributes['unit'])
            && is_numeric($spec->attributes['package_amount'])
            && is_string($spec->attributes['unit'])
        ) {
            return [
                'ean' => $spec->ean,
                'package_amount' => (float) $spec->attributes['package_amount'],
                'unit' => $spec->attributes['unit'],
                'label' => null,
            ];
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function dosageFromSpec(?StructuredSpec $spec, ?int $batchId): ?array
    {
        if (
            $spec === null
            || ! isset($spec->attributes['dose_amount'], $spec->attributes['unit'])
            || ! is_numeric($spec->attributes['dose_amount'])
            || (float) $spec->attributes['dose_amount'] <= 0.0
            || ! is_string($spec->attributes['unit'])
        ) {
            return null;
        }

        return [
            'verified' => true,
            'dose_amount' => (float) $spec->attributes['dose_amount'],
            'unit' => $spec->attributes['unit'],
            'dose_per_liters' => isset($spec->attributes['dose_per_liters']) && is_numeric($spec->attributes['dose_per_liters'])
                ? (float) $spec->attributes['dose_per_liters']
                : null,
            'interval_days' => isset($spec->attributes['interval_days']) && is_int($spec->attributes['interval_days'])
                ? $spec->attributes['interval_days']
                : null,
            'evidence' => self::specEvidence($spec, $batchId),
        ];
    }

    /** @return array<string, mixed> */
    public static function specEvidence(StructuredSpec $spec, ?int $batchId): array
    {
        $source = $spec->sourceRef !== null && $spec->sourceRef !== ''
            ? "{$spec->sourceKind->label()} ({$spec->sourceRef})"
            : $spec->sourceKind->label();
        $column = $spec->sourceKind === SpecSourceKind::CatalogQuote ? 'opis' : 'specyfikacja preparatu';
        $evidence = new Evidence($column, $spec->evidenceQuote, $spec->id, $batchId, $source);

        return [
            'source_kind' => $spec->sourceKind->value,
            'source_label' => $spec->sourceKind->label(),
            'source_ref' => $spec->sourceRef,
            'quote' => $spec->evidenceQuote,
            'record_id' => $spec->id,
            'batch' => $batchId,
            'verified_at' => MobileAquariumPayload::isoUtc($spec->verifiedAt),
            'text' => $evidence->text(),
        ];
    }

    /** @return list<array{target: string, label: string, quote: string}> */
    public static function contraindications(StructuredSpec $spec): array
    {
        $items = [];
        foreach ($spec->contraindications() as $item) {
            $items[] = [
                'target' => $item['target'],
                'label' => RecordSpecValidator::CONTRAINDICATIONS[$item['target']] ?? $item['target'],
                'quote' => $item['quote'],
            ];
        }

        return $items;
    }

    /**
     * Propozycje zakupu wyłącznie spośród dostępnych ofert z dostawą („Dostawa od X zł”),
     * posortowane rosnąco po łącznym koszcie produktu i najtańszej dostępnej dostawy.
     *
     * @param  list<PublicOffer>  $offers
     * @return list<array<string, mixed>>
     */
    public static function deliveryOffers(
        array $offers,
        ?string $city = null,
        ?string $recordName = null,
        int $limit = 5,
        ?LastPurchase $lastPurchase = null,
    ): array {
        if ($offers === [] || $limit <= 0) {
            return [];
        }

        $cityKey = OfferAvailability::cityKey($city);
        $localities = null;
        if ($cityKey !== null) {
            foreach ($offers as $offer) {
                if ($offer->freeQty > 0 && $offer->offersDelivery()) {
                    $localities = OfferAvailability::localitiesForCityKey($cityKey);
                    break;
                }
            }
        }
        $localities ??= [];

        /** @var list<array{offer: PublicOffer, delivery_fee: int, total: int}> $ranked */
        $ranked = [];
        foreach ($offers as $offer) {
            if ($offer->freeQty <= 0) {
                continue;
            }

            $deliveryFee = self::deliveryFeeForCustomer($offer, $cityKey, $localities);
            if ($deliveryFee === null) {
                continue;
            }

            $ranked[] = [
                'offer' => $offer,
                'delivery_fee' => $deliveryFee,
                'total' => $offer->priceGrosze + $deliveryFee,
            ];
        }

        if ($ranked === []) {
            return [];
        }

        usort(
            $ranked,
            static fn (array $a, array $b): int => [
                $a['total'],
                $a['offer']->priceGrosze,
                $a['delivery_fee'],
                $a['offer']->id,
            ] <=> [
                $b['total'],
                $b['offer']->priceGrosze,
                $b['delivery_fee'],
                $b['offer']->id,
            ],
        );

        $result = [];
        foreach (array_slice($ranked, 0, $limit) as $entry) {
            $offer = $entry['offer'];
            $deliveryFee = $entry['delivery_fee'];
            $deliveryLabel = $offer->effectiveLowestDeliveryFeeGrosze() === $deliveryFee
                ? $offer->deliveryFromLabel()
                : self::formatDeliveryFromLabel($deliveryFee);

            $itemPayload = [
                'offer_id' => $offer->id,
                'shop_id' => $offer->shopId,
                'shop_name' => $offer->shopName,
                'shop_slug' => $offer->shopSlug,
                'location_city' => $offer->locationCity,
                'variant' => $offer->variant,
                'ean' => $offer->ean,
                'price_grosze' => $offer->priceGrosze,
                'delivery_fee_grosze' => $deliveryFee,
                'total_grosze' => $entry['total'],
                'delivery_label' => $deliveryLabel,
                'in_stock' => $offer->inStock,
                'offer_url' => '/oferta/'.$offer->id.'-'.PublicOffer::slugFor($recordName ?? $offer->legacyId),
            ];
            if ($lastPurchase !== null) {
                $isLast = $offer->id === $lastPurchase->offerId;
                $itemPayload['is_last_purchased'] = $isLast;
                $itemPayload['last_purchase_price_grosze'] = $isLast ? $lastPurchase->priceGrosze : null;
                $itemPayload['price_changed'] = $isLast && $offer->priceGrosze !== $lastPurchase->priceGrosze;
            }
            $result[] = $itemPayload;
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $offers
     * @return array<string, mixed>
     */
    public static function barcode(
        string $code,
        string $format,
        CatalogEntry $entry,
        StructuredSpec $spec,
        ?int $batchId,
        ?string $thumbnailUrl,
        array $offers,
        bool $canSaveSupply,
        ?string $contraindicationWarning = null,
    ): array {
        $dosage = self::dosageFromSpec($spec, $batchId);
        $producer = $entry->fields['producent'] ?? null;
        $category = $entry->fields['obszar'] ?? ($entry->fields['rodzaj'] ?? null);

        return [
            'code' => $code,
            'format' => $format,
            'record' => [
                'area' => $entry->area->value,
                'catalog_id' => $entry->id,
                'name' => $entry->name,
                'producer' => is_string($producer) && trim($producer) !== '' ? trim($producer) : null,
                'category' => is_string($category) && trim($category) !== '' ? trim($category) : null,
                'thumbnail_url' => $thumbnailUrl,
            ],
            'package' => self::matchedPackage($spec, $code),
            'packages' => $spec->packages(),
            'dosage' => $dosage,
            'dosage_missing_reason' => $dosage === null ? self::MISSING_DOSAGE_REASON : null,
            'contraindications' => self::contraindications($spec),
            'contraindication_warning' => $contraindicationWarning,
            'offers' => $offers,
            'can_save_supply' => $canSaveSupply,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $reorderOffers
     * @param  list<PublicOffer>  $recordOffers
     * @return array<string, mixed>
     */
    public static function supply(
        TankSupply $supply,
        Tank $tank,
        ?string $name,
        ?StructuredSpec $spec,
        ?int $batchId,
        array $reorderOffers,
        int $lowStockLeadDays,
        DateTimeInterface $now,
        bool $readOnly = false,
        ?string $readOnlyMessage = null,
        ?LastPurchase $lastPurchase = null,
        array $recordOffers = [],
    ): array {
        $dosage = self::dosageFromSpec($spec, $batchId);
        $verifiedDoseAmount = $dosage !== null && $supply->dose_amount !== null && (float) $supply->dose_amount > 0.0
            ? (float) $supply->dose_amount
            : null;
        $hasVerifiedDosage = $verifiedDoseAmount !== null;

        $events = $supply->relationLoaded('events')
            ? $supply->events->map(static fn (TankSupplyEvent $e): array => [
                'occurred_at' => $e->occurred_at,
                'delta_amount' => (float) $e->delta_amount,
            ])->all()
            : [];

        $projection = SupplyForecast::calculate(
            remainingAmount: (float) $supply->remaining_amount,
            balanceAt: $supply->balance_at,
            doseAmount: $verifiedDoseAmount,
            dosePerLiters: $verifiedDoseAmount !== null && $supply->dose_per_liters !== null ? (float) $supply->dose_per_liters : null,
            tankVolumeLiters: $tank->volume_liters,
            intervalDays: $verifiedDoseAmount !== null ? $supply->interval_days : null,
            events: $events,
            now: $now,
        );

        $needsTankVolume = $hasVerifiedDosage
            && $supply->dose_per_liters !== null
            && ($tank->volume_liters === null || $tank->volume_liters <= 0);
        $hasForecast = $hasVerifiedDosage
            && $projection->hasSchedule
            && $projection->missingDataReason === null
            && $projection->daysRemaining !== null;

        $lastPurchasedPayload = null;
        if ($lastPurchase !== null) {
            $currentOffer = null;
            foreach ($recordOffers as $candidate) {
                if ($candidate->id === $lastPurchase->offerId) {
                    $currentOffer = $candidate;
                    break;
                }
            }
            $isAvailable = $currentOffer !== null && $currentOffer->freeQty > 0;
            $lastPurchasedPayload = [
                'order_id' => $lastPurchase->orderId,
                'offer_id' => $lastPurchase->offerId,
                'shop_id' => $lastPurchase->shopId,
                'shop_name' => $lastPurchase->shopName,
                'variant' => $lastPurchase->variant,
                'price_grosze' => $lastPurchase->priceGrosze,
                'purchased_at' => MobileAquariumPayload::isoUtc($lastPurchase->purchasedAt),
                'available' => $isAvailable,
                'current_price_grosze' => $isAvailable ? $currentOffer->priceGrosze : null,
                'price_changed' => $isAvailable && $currentOffer->priceGrosze !== $lastPurchase->priceGrosze,
                'offer_url' => $isAvailable
                    ? '/oferta/'.$currentOffer->id.'-'.PublicOffer::slugFor($name ?? $lastPurchase->catalogId)
                    : null,
            ];
        }

        return [
            'id' => (int) $supply->id,
            'tank_id' => (int) $supply->tank_id,
            'tank_name' => $tank->name,
            'tank_volume_liters' => $tank->volume_liters === null ? null : (int) $tank->volume_liters,
            'catalog_id' => $supply->catalog_id,
            'name' => $name,
            'unit' => $supply->unit->value,
            'unit_label' => $supply->unit->label(),
            'package_amount' => (float) $supply->package_amount,
            'remaining_amount' => (float) $supply->remaining_amount,
            'opened_at' => MobileAquariumPayload::isoUtc($supply->opened_at ?? $supply->balance_at),
            'balance_at' => MobileAquariumPayload::isoUtc($supply->balance_at),
            'interval_days' => $hasVerifiedDosage ? $supply->interval_days : null,
            'manual_reminder_on' => $supply->manual_reminder_on?->toDateString(),
            'preferred_shop_id' => $supply->preferred_shop_id,
            'dosage' => $dosage,
            'forecast' => [
                'has_forecast' => $hasForecast,
                'has_schedule' => $projection->hasSchedule,
                'remaining_amount' => $projection->remainingAmount,
                'dose_per_use' => $projection->dosePerUse,
                'days_remaining' => $projection->daysRemaining,
                'missing_data_reason' => $projection->missingDataReason,
                'needs_tank_volume' => $needsTankVolume,
                'low_stock' => $hasForecast && $projection->daysRemaining <= $lowStockLeadDays,
            ],
            'last_purchased' => $lastPurchasedPayload,
            'reorder_offers' => $reorderOffers,
            'read_only' => $readOnly,
            'read_only_message' => $readOnly ? $readOnlyMessage : null,
            'archived_at' => MobileAquariumPayload::isoUtc($supply->archived_at),
        ];
    }

    /**
     * @param  array<int, string>  $tankNames
     * @return array<string, mixed>
     */
    public static function restockProposal(TankSupplyRestockProposal $proposal, array $tankNames = []): array
    {
        $tankName = $proposal->tank_id !== null ? ($tankNames[$proposal->tank_id] ?? null) : null;

        return [
            'id' => (int) $proposal->id,
            'order_id' => (int) $proposal->order_id,
            'order_item_id' => (int) $proposal->order_item_id,
            'offer_id' => (int) $proposal->offer_id,
            'shop_id' => (int) $proposal->shop_id,
            'shop_name' => $proposal->shop_name,
            'catalog_id' => $proposal->catalog_id,
            'catalog_label' => $proposal->catalog_id ?? 'brak danych',
            'product_name' => $proposal->product_name,
            'variant' => $proposal->variant,
            'purchased_qty' => (int) $proposal->purchased_qty,
            'unit' => $proposal->unit?->value,
            'unit_label' => $proposal->unit?->label() ?? 'brak danych',
            'package_amount' => $proposal->package_amount !== null ? (float) $proposal->package_amount : null,
            'package_amount_label' => $proposal->package_amount !== null ? (string) ((float) $proposal->package_amount) : 'brak danych',
            'tank_id' => $proposal->tank_id !== null ? (int) $proposal->tank_id : null,
            'tank_name' => $tankName,
            'tank_label' => $tankName ?? 'brak danych',
            'supply_id' => $proposal->supply_id !== null ? (int) $proposal->supply_id : null,
            'status' => $proposal->status->value,
            'missing_fields' => $proposal->missing_fields ?? [],
            'purchased_at' => MobileAquariumPayload::isoUtc($proposal->purchased_at),
            'resolved_at' => MobileAquariumPayload::isoUtc($proposal->resolved_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function supplyEvent(TankSupplyEvent $event): array
    {
        $delta = (float) $event->delta_amount;
        $kind = $delta >= 0.0 ? SupplyEventKind::Restock : SupplyEventKind::Use;

        return [
            'id' => (int) $event->id,
            'supply_id' => (int) $event->supply_id,
            'kind' => $kind->value,
            'occurred_at' => MobileAquariumPayload::isoUtc($event->occurred_at),
            'delta_amount' => $delta,
            'source' => $event->source->value,
            'device_sensor_id' => $event->device_sensor_id,
            'idempotency_key' => $event->idempotency_key,
        ];
    }

    /**
     * @param  list<DeliveryLocality>  $localities
     */
    private static function deliveryFeeForCustomer(PublicOffer $offer, ?string $cityKey, array $localities): ?int
    {
        $canUseLocalDelivery = $offer->offersDelivery()
            && ($cityKey === null || OfferAvailability::matchesOfferCity($offer, $cityKey, $localities));

        if ($offer->offersShipping() && (! $offer->offersDelivery() || $canUseLocalDelivery)) {
            return $offer->effectiveLowestDeliveryFeeGrosze();
        }

        if ($offer->offersShipping() && $offer->minShippingFeeGrosze !== null) {
            return ($offer->shippingFreeFromGrosze !== null && $offer->priceGrosze >= $offer->shippingFreeFromGrosze)
                ? 0
                : max(0, $offer->minShippingFeeGrosze);
        }

        if ($canUseLocalDelivery) {
            return $offer->effectiveLowestDeliveryFeeGrosze();
        }

        return null;
    }

    private static function formatDeliveryFromLabel(int $feeGrosze): string
    {
        $formatted = number_format(max(0, $feeGrosze) / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";

        return 'Dostawa od '.$formatted;
    }
}
