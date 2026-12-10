<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Actions\SearchCatalog;
use App\Domain\Advisor\CatalogSynonyms;
use App\Domain\Advisor\Data\CatalogSearchHit;
use App\Domain\Advisor\Engine\Evidence;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\OfferFilter;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobileSupplyPayload;
use App\View\CatalogDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Publiczne i zalogowane wyszukiwanie oraz odczyt karty rekordu katalogu z dowodami i dopuszczonymi zdjęciami. */
class CatalogApiController
{
    public function search(
        Request $request,
        SearchCatalog $searchCatalog,
        CatalogSynonyms $synonyms,
        Catalog $catalog,
        ResolveAccess $access,
        Settings $settings,
    ): JsonResponse {
        $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:60'],
        ], [
            'q.max' => 'Fraza wyszukiwania może mieć najwyżej 80 znaków.',
            'city.max' => 'Nazwa miasta może mieć najwyżej 60 znaków.',
        ]);

        $rawQuery = $request->query('q');
        $query = is_string($rawQuery) ? trim($rawQuery) : '';

        $rawArea = $request->query('area');
        $area = null;
        if (is_string($rawArea) && trim($rawArea) !== '') {
            $area = Area::tryFrom(trim($rawArea));
            if ($area === null) {
                return ApiError::response($request, 422, 'validation_failed', 'Podano nieprawidłowy obszar katalogu.', [
                    'area' => ['Dozwolone obszary: fauna, flora, equipment, care, decorations.'],
                ]);
            }
        }

        $rawCity = $request->query('city');
        $city = is_string($rawCity) && trim($rawCity) !== '' ? trim($rawCity) : null;

        $defaultLimit = max(1, (int) $settings->get(SettingKey::SearchMaxHits));
        $rawLimit = $request->query('limit');
        $limit = is_numeric($rawLimit) && (int) $rawLimit >= 1
            ? min(50, (int) $rawLimit)
            : $defaultLimit;

        $user = MobileApiContext::optionalUser($request);
        $canOffers = $access->handle($user, Feature::PublicOffers)->allowed;
        $filter = new OfferFilter(city: $city, area: $area);
        $result = $searchCatalog->handle($query, includeOffers: $canOffers, filter: $filter, candidateLimit: $limit * 4);

        /** @var array<string, CatalogSearchHit> $hitsByKey */
        $hitsByKey = [];
        foreach ($result->hits as $hit) {
            $hitsByKey[$hit->entry->area->value.':'.$hit->entry->id] = $hit;
        }

        // Uzupełnienie trafień z istniejącej wyszukiwarki o dopasowania po słowniku synonimów nazw.
        if (! $result->isBarcode && ! $result->tooShort && $query !== '') {
            $areas = $area !== null ? [$area] : [Area::Fauna, Area::Flora, Area::Equipment, Area::Care];
            foreach ($synonyms->searchEntries($query, $areas, limit: $limit) as $entry) {
                $key = $entry->area->value.':'.$entry->id;
                if (! isset($hitsByKey[$key])) {
                    $hitsByKey[$key] = new CatalogSearchHit(entry: $entry, offers: []);
                }
            }
        }

        $allHits = array_values($hitsByKey);
        $total = count($allHits);
        $slicedHits = array_slice($allHits, 0, $limit);

        /** @var array<string, list<string>> $idsByArea */
        $idsByArea = [];
        foreach ($slicedHits as $hit) {
            $idsByArea[$hit->entry->area->value][] = $hit->entry->id;
        }

        /** @var array<string, string> $thumbs */
        $thumbs = [];
        foreach ($idsByArea as $areaValue => $ids) {
            foreach ($catalog->thumbnails(Area::from($areaValue), array_values(array_unique($ids))) as $legacyId => $url) {
                $thumbs[$areaValue.':'.$legacyId] = $url;
            }
        }

        $items = array_map(static function (CatalogSearchHit $hit) use ($thumbs, $canOffers): array {
            $key = $hit->entry->area->value.':'.$hit->entry->id;

            return [
                'area' => $hit->entry->area->value,
                'id' => $hit->entry->id,
                'name' => $hit->entry->name,
                'latin_name' => $hit->entry->nameLatin,
                'thumbnail_url' => $thumbs[$key] ?? null,
                'matched_by_offer_ean' => $hit->matchedByOfferEan,
                'matched_by_spec_ean' => $hit->matchedBySpecEan,
                'offers_count' => $canOffers ? count($hit->offers) : 0,
                'min_price_grosze' => $canOffers ? $hit->minPriceGrosze() : null,
            ];
        }, $slicedHits);

        return new JsonResponse([
            'data' => $items,
            'meta' => [
                'query' => $result->query,
                'is_barcode' => $result->isBarcode,
                'too_short' => $result->tooShort,
                'min_chars' => $result->minChars,
                'total' => $total,
                'limit' => $limit,
            ],
        ]);
    }

    public function show(
        Request $request,
        string $area,
        string $id,
        Catalog $catalog,
        StructuredSpecs $structuredSpecs,
        ResolveAccess $access,
        PublicOffers $publicOffers,
    ): JsonResponse {
        $areaEnum = Area::tryFrom($area);
        if ($areaEnum === null) {
            return ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanego obszaru katalogu.');
        }

        $entry = $catalog->find($areaEnum, $id);
        if ($entry === null) {
            return ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanego rekordu katalogu.');
        }

        $user = MobileApiContext::optionalUser($request);
        $fullDetails = $access->handle($user, Feature::TankHitDescription)->allowed;
        $canOffers = $access->handle($user, Feature::PublicOffers)->allowed;
        $batchId = $catalog->activeBatchId();

        $parameters = CatalogDetails::parameters($entry, $fullDetails);
        $descriptionText = $fullDetails ? CatalogDetails::description($entry) : CatalogDetails::preview($entry);

        // Catalog::find() zwraca wyłącznie zdjęcia dopuszczone do publikacji (zweryfikowane lub zatwierdzone od sklepu).
        $photos = [];
        foreach ($entry->photos as $candidate) {
            if ($candidate['url'] !== null && trim($candidate['url']) !== '') {
                $photos[] = [
                    'id' => $candidate['id'],
                    'url' => $candidate['url'],
                    'author' => $candidate['author'],
                    'licence' => $candidate['licence'],
                    'is_test' => $candidate['is_test'],
                    'is_shop' => $candidate['is_shop'],
                    'shop_name' => $candidate['shop_name'],
                ];
            }
        }

        $evidence = [];
        foreach ($parameters as $label => $value) {
            $evidence[] = MobileAquariumPayload::evidence(
                new Evidence($label, $value, $entry->id, $batchId, 'katalog'),
            );
        }

        $spec = $structuredSpecs->find($areaEnum, $entry->id);
        $specPayload = null;
        if ($spec !== null) {
            $specPayload = [
                'ean' => $spec->ean,
                'source_kind' => $spec->sourceKind->value,
                'source_kind_label' => $spec->sourceKind->label(),
                'source_ref' => $spec->sourceRef,
                'evidence_quote' => $spec->evidenceQuote,
                'attributes' => $spec->attributes,
                'verified_at' => MobileAquariumPayload::isoUtc($spec->verifiedAt),
            ];
            $evidence[] = MobileAquariumPayload::evidence(
                new Evidence('Specyfikacja', $spec->evidenceQuote, $entry->id, $batchId, $spec->sourceKind->label()),
            );
        }

        $offers = $canOffers ? ($publicOffers->forRecords($areaEnum, [$entry->id])[$entry->id] ?? []) : [];

        return new JsonResponse([
            'data' => [
                'area' => $entry->area->value,
                'id' => $entry->id,
                'name' => $entry->name,
                'latin_name' => $entry->nameLatin,
                'batch_id' => $batchId,
                'description' => $descriptionText !== '' ? $descriptionText : null,
                'parameters' => $parameters,
                'photo' => $photos[0] ?? null,
                'photos' => $photos,
                'structured_spec' => $specPayload,
                'specs' => self::formatSpecs($areaEnum, $spec, $batchId),
                'evidence' => $evidence,
                'offers_count' => count($offers),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function formatSpecs(Area $area, ?StructuredSpec $spec, ?int $batchId): array
    {
        if ($area === Area::Fauna) {
            return [
                'verified' => $spec !== null,
                'litraz_min' => $spec?->minLiters(),
                'wielkosc_cm' => $spec?->adultSizeCm(),
                'grupa_min' => $spec?->minGroup(),
                'dieta' => $spec?->diet(),
                'dieta_label' => $spec?->dietLabel() ?? 'brak danych',
                'display' => [
                    'litraz_min' => CatalogDetails::formatLiters($spec?->minLiters()),
                    'wielkosc_cm' => CatalogDetails::formatCentimeters($spec?->adultSizeCm()),
                    'grupa_min' => CatalogDetails::formatGroup($spec?->minGroup()),
                    'dieta' => $spec?->dietLabel() ?? 'brak danych',
                ],
                'ranges' => [
                    'ph' => $spec?->range('ph'),
                    'temp_c' => $spec?->range('temp_c'),
                    'kh' => $spec?->range('kh'),
                    'gh' => $spec?->range('gh'),
                    'no3' => $spec?->range('no3'),
                    'po4' => $spec?->range('po4'),
                ],
                'evidence' => $spec !== null ? MobileSupplyPayload::specEvidence($spec, $batchId) : null,
            ];
        }

        return [
            'verified' => $spec !== null,
            'ean' => $spec?->ean,
            'attributes' => $spec !== null ? $spec->attributes : [],
            'evidence' => $spec !== null ? MobileSupplyPayload::specEvidence($spec, $batchId) : null,
        ];
    }
}
