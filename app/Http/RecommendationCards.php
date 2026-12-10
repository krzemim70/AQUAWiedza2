<?php

namespace App\Http;

use App\Domain\Advisor\Engine\RecommendedRecord;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\OfferAvailability;
use Illuminate\Support\Facades\Storage;

/** Wspólne budowanie kart rekomendacji („Podobne”, „Przyda się”) oraz odczyt wymiarów zdjęć katalogu. */
class RecommendationCards
{
    public function __construct(
        private Catalog $catalog,
        private PublicOffers $publicOffers,
    ) {}

    /**
     * Łączy rekordy rekomendacji z dostępnymi ofertami sklepów i miniaturami.
     * Rekordy z dostępną ofertą mają pierwszeństwo, z zachowaniem merytorycznej kolejności z silnika.
     *
     * @param  list<RecommendedRecord>  $records
     * @return list<array{record: RecommendedRecord, offer: PublicOffer|null, thumbnailUrl: string|null, thumbnailIsFallback: bool}>
     */
    public function build(
        array $records,
        int $limit,
        bool $canPublicOffers,
        ?string $userCity,
    ): array {
        if ($records === [] || $limit <= 0) {
            return [];
        }

        /** @var array<string, list<string>> $idsByArea */
        $idsByArea = [];
        foreach ($records as $record) {
            $idsByArea[$record->area->value][] = $record->id;
        }

        /** @var array<string, PublicOffer> $bestOfferByKey */
        $bestOfferByKey = [];
        if ($canPublicOffers) {
            $cityKey = OfferAvailability::cityKey($userCity);
            $localities = $cityKey !== null ? OfferAvailability::localitiesForCityKey($cityKey) : [];

            foreach ($idsByArea as $areaValue => $ids) {
                $areaEnum = Area::from($areaValue);
                $byRecord = $this->publicOffers->forRecords($areaEnum, array_values(array_unique($ids)));
                foreach ($byRecord as $legacyId => $offers) {
                    $best = ($cityKey !== null ? OfferAvailability::firstIn($offers, $cityKey, $localities) : null)
                        ?? OfferAvailability::firstIn($offers, null);
                    if ($best !== null) {
                        $bestOfferByKey[$areaValue.':'.$legacyId] = $best;
                    }
                }
            }
        }

        /** @var list<array{record: RecommendedRecord, offer: PublicOffer|null}> $withOffer */
        $withOffer = [];
        /** @var list<array{record: RecommendedRecord, offer: PublicOffer|null}> $withoutOffer */
        $withoutOffer = [];
        foreach ($records as $record) {
            $key = $record->area->value.':'.$record->id;
            if (isset($bestOfferByKey[$key])) {
                $withOffer[] = ['record' => $record, 'offer' => $bestOfferByKey[$key]];
            } else {
                $withoutOffer[] = ['record' => $record, 'offer' => null];
            }
        }

        $selected = array_slice([...$withOffer, ...$withoutOffer], 0, $limit);
        if ($selected === []) {
            return [];
        }

        /** @var list<array{area: Area, legacy_id: string, shop_id: int}> $offerThumbRequests */
        $offerThumbRequests = [];
        /** @var array<string, list<string>> $plainThumbIdsByArea */
        $plainThumbIdsByArea = [];
        foreach ($selected as $row) {
            if ($row['offer'] !== null) {
                $offerThumbRequests[] = [
                    'area' => $row['offer']->area,
                    'legacy_id' => $row['offer']->legacyId,
                    'shop_id' => $row['offer']->shopId,
                ];
            } else {
                $plainThumbIdsByArea[$row['record']->area->value][] = $row['record']->id;
            }
        }

        $offerThumbnails = $this->catalog->offerThumbnails($offerThumbRequests);
        $plainThumbnails = [];
        foreach ($plainThumbIdsByArea as $areaValue => $ids) {
            $areaEnum = Area::from($areaValue);
            foreach ($this->catalog->thumbnails($areaEnum, array_values(array_unique($ids))) as $legacyId => $url) {
                $plainThumbnails[$areaValue.':'.$legacyId] = $url;
            }
        }

        return array_map(
            static function (array $row) use ($offerThumbnails, $plainThumbnails): array {
                if ($row['offer'] !== null) {
                    $thumb = $offerThumbnails[$row['offer']->area->value.':'.$row['offer']->legacyId.':'.$row['offer']->shopId] ?? null;

                    return [
                        'record' => $row['record'],
                        'offer' => $row['offer'],
                        'thumbnailUrl' => $thumb['url'] ?? null,
                        'thumbnailIsFallback' => $thumb['is_fallback'] ?? false,
                    ];
                }

                return [
                    'record' => $row['record'],
                    'offer' => null,
                    'thumbnailUrl' => $plainThumbnails[$row['record']->area->value.':'.$row['record']->id] ?? null,
                    'thumbnailIsFallback' => false,
                ];
            },
            $selected,
        );
    }

    /** @return array{width: int, height: int} */
    public static function photoDimensions(string $photoUrl): array
    {
        $path = parse_url($photoUrl, PHP_URL_PATH);
        if (is_string($path) && str_starts_with($path, '/storage/')) {
            $relative = ltrim(substr($path, strlen('/storage/')), '/');
            if ($relative !== '' && ! str_contains($relative, '..')) {
                $fullPath = Storage::disk('public')->path($relative);
                if (is_file($fullPath) && is_readable($fullPath) && (int) filesize($fullPath) > 0) {
                    $size = @getimagesize($fullPath);
                    if (is_array($size) && $size[0] > 0 && $size[1] > 0) {
                        return ['width' => $size[0], 'height' => $size[1]];
                    }
                }
            }
        }

        return ['width' => 800, 'height' => 600];
    }
}
