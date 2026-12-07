<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Contracts\ProductRecommendations;
use App\Domain\Advisor\Engine\RecommendedRecord;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\StructuredData;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\FeaturedOfferGroups;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\OfferAvailability;
use App\Http\AdvisorReturn;
use App\View\CatalogDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CatalogController
{
    public function __invoke(
        Request $request,
        Area $area,
        string $id,
        Catalog $catalog,
        PublicOffers $publicOffers,
        ShopCatalog $shopCatalog,
        ResolveAccess $access,
        ProductRecommendations $recommendations,
        FeaturedOffers $featuredOffers,
    ): View {
        $entry = $catalog->find($area, $id);
        abort_if($entry === null, 404);

        $photo = null;
        foreach ($entry->photos as $candidate) {
            if ($candidate['url'] !== null && trim($candidate['url']) !== '') {
                $photo = $candidate;
                break;
            }
        }

        $photoDimensions = $photo !== null ? self::resolvePhotoDimensions($photo['url']) : null;

        $metaDescription = Str::limit(
            CatalogDetails::preview($entry) ?: $entry->name.': parametry i oferty sklepów akwarystycznych.',
            160,
            '…',
            preserveWords: true,
        );

        $user = $request->user();
        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $canOffers = $access->handle($user, Feature::PublicOffers)->allowed;
        $canCart = $user !== null && $access->handle($user, Feature::ShopCart)->allowed;
        $offers = $canOffers ? ($publicOffers->forRecords($area, [$id])[$id] ?? []) : [];

        $canonicalUrl = route('catalog.show', [$entry->area->value, $entry->id]);
        $department = $shopCatalog->departmentLinkForArea($entry->area);

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
        ];
        if ($department !== null) {
            $breadcrumbs[] = [
                'name' => $department['name'],
                'url' => route('shop.department', $department['slug']),
            ];
        }
        $breadcrumbs[] = ['name' => $entry->name, 'url' => $canonicalUrl];

        $similarLimit = $recommendations->similarLimit();
        $complementaryLimit = $recommendations->complementaryLimit();

        $similarCards = $this->buildRecommendationCards(
            records: $recommendations->similarFor($area, $id, $similarLimit * 4),
            limit: $similarLimit,
            canPublicOffers: $canOffers,
            userCity: $userCity,
            catalog: $catalog,
            publicOffers: $publicOffers,
        );

        $complementaryCards = $this->buildRecommendationCards(
            records: $recommendations->complementaryFor($area, $id, $complementaryLimit * 4),
            limit: $complementaryLimit,
            canPublicOffers: $canOffers,
            userCity: $userCity,
            catalog: $catalog,
            publicOffers: $publicOffers,
        );

        $featuredGroups = $canOffers
            ? $featuredOffers->forProduct($area, $userCity)
            : new FeaturedOfferGroups([], [], $userCity, 30);

        $photoAbsoluteUrl = $photo !== null ? url($photo['url']) : null;

        $jsonLd = StructuredData::graph([
            StructuredData::breadcrumbs($breadcrumbs),
            StructuredData::product(
                entry: $entry,
                url: $canonicalUrl,
                description: $metaDescription,
                imageUrl: $photoAbsoluteUrl,
                offers: $offers,
            ),
        ]);

        return view('public.catalog-product', [
            'entry' => $entry,
            'parameters' => CatalogDetails::parameters($entry, $access->handle($user, Feature::TankHitDescription)->allowed),
            'photo' => $photo,
            'photoDimensions' => $photoDimensions,
            'metaDescription' => $metaDescription,
            'returnTo' => AdvisorReturn::results($request->query->all()['wroc'] ?? null),
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => $jsonLd,
            'offers' => $offers,
            'similarCards' => $similarCards,
            'complementaryCards' => $complementaryCards,
            'featuredOffers' => $featuredGroups,
            'canCart' => $canCart,
            'guest' => $user === null,
            'loginUrl' => route('login', ['wroc' => $request->getRequestUri()]),
        ]);
    }

    /** @return array{width: int, height: int} */
    private static function resolvePhotoDimensions(string $photoUrl): array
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

    /**
     * Łączy rekordy rekomendacji z dostępnymi ofertami sklepów i miniaturami.
     * Rekordy z dostępną ofertą mają pierwszeństwo, z zachowaniem merytorycznej kolejności z silnika.
     *
     * @param  list<RecommendedRecord>  $records
     * @return list<array{record: RecommendedRecord, offer: PublicOffer|null, thumbnailUrl: string|null}>
     */
    private function buildRecommendationCards(
        array $records,
        int $limit,
        bool $canPublicOffers,
        ?string $userCity,
        Catalog $catalog,
        PublicOffers $publicOffers,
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
                $byRecord = $publicOffers->forRecords($areaEnum, array_values(array_unique($ids)));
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

        /** @var array<string, list<string>> $thumbIdsByArea */
        $thumbIdsByArea = [];
        foreach ($selected as $row) {
            $thumbIdsByArea[$row['record']->area->value][] = $row['record']->id;
        }

        $thumbnails = [];
        foreach ($thumbIdsByArea as $areaValue => $ids) {
            $areaEnum = Area::from($areaValue);
            foreach ($catalog->thumbnails($areaEnum, array_values(array_unique($ids))) as $legacyId => $url) {
                $thumbnails[$areaValue.':'.$legacyId] = $url;
            }
        }

        return array_map(
            static fn (array $row): array => [
                'record' => $row['record'],
                'offer' => $row['offer'],
                'thumbnailUrl' => $thumbnails[$row['record']->area->value.':'.$row['record']->id] ?? null,
            ],
            $selected,
        );
    }
}
