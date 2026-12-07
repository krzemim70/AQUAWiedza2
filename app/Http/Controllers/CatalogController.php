<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Contracts\ProductRecommendations;
use App\Domain\Advisor\Engine\RecommendedRecord;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\FeaturedOfferGroups;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\OfferAvailability;
use App\Http\AdvisorReturn;
use App\View\CatalogDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CatalogController
{
    public function __invoke(
        Request $request,
        Area $area,
        string $id,
        Catalog $catalog,
        ResolveAccess $access,
        ProductRecommendations $recommendations,
        PublicOffers $publicOffers,
        FeaturedOffers $featuredOffers,
    ): View {
        $entry = $catalog->find($area, $id);
        abort_if($entry === null, 404);

        $user = $request->user();
        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $canPublicOffers = $access->handle($user, Feature::PublicOffers)->allowed;
        $canCart = $user !== null && $access->handle($user, Feature::ShopCart)->allowed;
        $guest = $user === null;
        $loginUrl = route('login', ['wroc' => $request->getRequestUri()]);

        $similarLimit = $recommendations->similarLimit();
        $complementaryLimit = $recommendations->complementaryLimit();

        $similarCards = $this->buildRecommendationCards(
            records: $recommendations->similarFor($area, $id, $similarLimit * 4),
            limit: $similarLimit,
            canPublicOffers: $canPublicOffers,
            userCity: $userCity,
            catalog: $catalog,
            publicOffers: $publicOffers,
        );

        $complementaryCards = $this->buildRecommendationCards(
            records: $recommendations->complementaryFor($area, $id, $complementaryLimit * 4),
            limit: $complementaryLimit,
            canPublicOffers: $canPublicOffers,
            userCity: $userCity,
            catalog: $catalog,
            publicOffers: $publicOffers,
        );

        $featuredGroups = $canPublicOffers
            ? $featuredOffers->forProduct($area, $userCity)
            : new FeaturedOfferGroups([], [], $userCity, 30);

        return view('public.catalog-product', [
            'entry' => $entry,
            'parameters' => CatalogDetails::parameters($entry, $access->handle($user, Feature::TankHitDescription)->allowed),
            'photo' => collect($entry->photos)->first(fn ($photo) => filled($photo['url'])),
            'metaDescription' => Str::limit(CatalogDetails::preview($entry) ?: $entry->name.': parametry i oferty sklepów akwarystycznych.', 160, '…', preserveWords: true),
            'returnTo' => AdvisorReturn::results($request->query->all()['wroc'] ?? null),
            'similarCards' => $similarCards,
            'complementaryCards' => $complementaryCards,
            'featuredOffers' => $featuredGroups,
            'canCart' => $canCart,
            'guest' => $guest,
            'loginUrl' => $loginUrl,
        ]);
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
