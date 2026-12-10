<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Contracts\ProductRecommendations;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\Seo\StructuredData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\RecordOfferView;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\OfferLookupResult;
use App\Domain\Shops\Data\OfferLookupStatus;
use App\Domain\Shops\Data\RecordOfferViewData;
use App\Http\Analytics\WebAnalytics;
use App\Http\RecommendationCards;
use App\View\CatalogDetails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Publiczna karta pojedynczej oferty sklepu (`/oferta/{id}-{slug}`): 200, 301 przy złym slugu, 410 dla zakończonej, 404 dla nieistniejącej. */
class OfferController
{
    public function __construct(
        private PublicOffers $publicOffers,
        private ShopCatalog $shopCatalog,
        private Catalog $catalog,
        private ProductRecommendations $recommendations,
        private FeaturedOffers $featuredOffers,
        private RecommendationCards $recommendationCards,
        private RecordOfferView $recordOfferView,
        private ResolveAccess $access,
        private Access $shopAccess,
        private Settings $settings,
    ) {}

    public function show(Request $request, int $id, string $slug): View|RedirectResponse|Response
    {
        $lookup = $this->publicOffers->lookup($id);

        if ($lookup->status === OfferLookupStatus::NotFound) {
            abort(404);
        }

        if ($lookup->status === OfferLookupStatus::Gone || $lookup->offer === null || $lookup->slug === null) {
            return $this->goneResponse($request, $lookup);
        }

        $offer = $lookup->offer;
        if ($lookup->slug !== $slug) {
            return redirect()->route('offers.show', [$offer->id, $lookup->slug], 301);
        }

        $entry = $this->catalog->find($offer->area, $offer->legacyId);
        if ($entry === null) {
            return $this->goneResponse($request, $lookup);
        }

        $user = $request->user();
        $sessionKey = 'offer_viewed.'.$offer->id;
        $counted = $this->recordOfferView->handle(new RecordOfferViewData(
            offerId: $offer->id,
            shopId: $offer->shopId,
            userAgent: $request->userAgent(),
            viewer: $user,
            alreadyCountedInSession: (bool) $request->session()->get($sessionKey, false),
        ));
        if ($counted) {
            $request->session()->put($sessionKey, true);
        }

        app(WebAnalytics::class)->record(
            FunnelEvent::OfferClick,
            ['area' => $offer->area->value, 'offer_id' => $offer->id, 'shop_id' => $offer->shopId],
            $request,
        );

        /** @var list<array{id: int, url: string, author: string|null, licence: string|null, is_test: bool, is_shop: bool, shop_id: int|null, shop_name: string|null}> $ownPhotos */
        $ownPhotos = [];
        /** @var list<array{id: int, url: string, author: string|null, licence: string|null, is_test: bool, is_shop: bool, shop_id: int|null, shop_name: string|null}> $fallbackPhotos */
        $fallbackPhotos = [];
        foreach ($entry->photos as $candidate) {
            if ($candidate['url'] !== null && trim($candidate['url']) !== '') {
                $photoItem = [
                    'id' => $candidate['id'],
                    'url' => $candidate['url'],
                    'author' => $candidate['author'],
                    'licence' => $candidate['licence'],
                    'is_test' => $candidate['is_test'],
                    'is_shop' => $candidate['is_shop'],
                    'shop_id' => $candidate['shop_id'],
                    'shop_name' => $candidate['shop_name'],
                ];
                if ($candidate['shop_id'] === $offer->shopId) {
                    $ownPhotos[] = $photoItem;
                } else {
                    $fallbackPhotos[] = $photoItem;
                }
            }
        }
        $mainPhotoIsFallback = $ownPhotos === [] && $fallbackPhotos !== [];
        $photos = [...$ownPhotos, ...$fallbackPhotos];
        $mainPhoto = $photos[0] ?? null;
        $extraPhotos = array_slice($photos, 1);
        $photoDimensions = $mainPhoto !== null ? RecommendationCards::photoDimensions($mainPhoto['url']) : null;

        $canonicalUrl = route('offers.show', [$offer->id, $lookup->slug]);
        $catalogUrl = route('catalog.show', [$entry->area->value, $entry->id]);
        $shopUrl = $offer->shopSlug !== ''
            ? route('shops.show', $offer->shopSlug)
            : route('shops.show.legacy', $offer->shopId);

        $categoryLinks = $this->shopCatalog->categoryLinksForRecord($entry->area, $entry->id);
        $department = $categoryLinks['department'];
        $subcategory = $categoryLinks['subcategory'];

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
        ];
        if ($department !== null) {
            $breadcrumbs[] = [
                'name' => $department['name'],
                'url' => route('shop.department', $department['slug']),
            ];
            if ($subcategory !== null) {
                $breadcrumbs[] = [
                    'name' => $subcategory['name'],
                    'url' => route('shop.subcategory', [$department['slug'], $subcategory['slug']]),
                ];
            }
        }
        $breadcrumbs[] = ['name' => $entry->name, 'url' => $canonicalUrl];

        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $canCart = $user !== null && $this->access->handle($user, Feature::ShopCart)->allowed;
        $isOwnShop = $user !== null && $this->shopAccess->isMember($user, $offer->shopId);
        $loginUrl = str_replace('%2F', '/', route('login', ['wroc' => $request->getRequestUri()]));

        $similarLimit = $this->recommendations->similarLimit();
        $complementaryLimit = $this->recommendations->complementaryLimit();

        $similarCards = $this->recommendationCards->build(
            records: $this->recommendations->similarFor($entry->area, $entry->id, $similarLimit * 4),
            limit: $similarLimit,
            canPublicOffers: true,
            userCity: $userCity,
        );

        $complementaryCards = $this->recommendationCards->build(
            records: $this->recommendations->complementaryFor($entry->area, $entry->id, $complementaryLimit * 4),
            limit: $complementaryLimit,
            canPublicOffers: true,
            userCity: $userCity,
        );

        $featuredGroups = $this->featuredOffers->forProduct($entry->area, $userCity, $offer->id);
        $moreFromShop = $this->shopCatalog->moreFromShop($offer->shopId, $offer->locationId, $offer->id);

        /** @var array<string, mixed> $orderBounds */
        $orderBounds = (array) $this->settings->get(SettingKey::ShopOrders);
        $qtyMin = max(1, (int) ($orderBounds['qty_min'] ?? 1));
        $qtyMaxSetting = max($qtyMin, (int) ($orderBounds['qty_max'] ?? 50));
        $maxQty = $offer->freeQty > 0 ? min($offer->freeQty, $qtyMaxSetting) : $qtyMin;

        $city = trim($offer->locationCity) !== '' ? $offer->locationCity : 'Polska';
        $priceText = number_format($offer->priceGrosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $preview = CatalogDetails::preview($entry);

        $seoTitle = $entry->name.' | '.$offer->shopName.' | Aikwarium';
        $metaDescription = Str::limit(
            $entry->name
            .($offer->variant !== '' ? ' ('.$offer->variant.')' : '')
            .' w sklepie '.$offer->shopName.' ('.$city.') za '.$priceText.'. '
            .($preview !== '' ? $preview : 'Sprawdź cenę, dostępność i warunki odbioru w Aikwarium.'),
            160,
            '…',
            preserveWords: true,
        );

        $photoAbsoluteUrl = $mainPhoto !== null ? url($mainPhoto['url']) : null;
        $jsonLd = StructuredData::graph([
            StructuredData::breadcrumbs($breadcrumbs),
            StructuredData::product(
                entry: $entry,
                url: $canonicalUrl,
                description: $metaDescription,
                imageUrl: $photoAbsoluteUrl,
                singleOffer: $offer,
                sellerUrl: $shopUrl,
            ),
        ]);

        return view('shop.offer', [
            'offer' => $offer,
            'location' => $lookup->location,
            'entry' => $entry,
            'mainPhoto' => $mainPhoto,
            'mainPhotoIsFallback' => $mainPhotoIsFallback,
            'extraPhotos' => $extraPhotos,
            'photoDimensions' => $photoDimensions,
            'parameters' => CatalogDetails::parameters($entry, false),
            'preview' => $preview,
            'department' => $department,
            'subcategory' => $subcategory,
            'breadcrumbs' => $breadcrumbs,
            'canonicalUrl' => $canonicalUrl,
            'catalogUrl' => $catalogUrl,
            'shopUrl' => $shopUrl,
            'seoTitle' => $seoTitle,
            'metaDescription' => $metaDescription,
            'jsonLd' => $jsonLd,
            'similarCards' => $similarCards,
            'complementaryCards' => $complementaryCards,
            'featuredOffers' => $featuredGroups,
            'moreFromShop' => $moreFromShop,
            'canCart' => $canCart,
            'isOwnShop' => $isOwnShop,
            'guest' => $user === null,
            'loginUrl' => $loginUrl,
            'qtyMin' => $qtyMin,
            'maxQty' => $maxQty,
        ]);
    }

    private function goneResponse(Request $request, OfferLookupResult $lookup): Response
    {
        $user = $request->user();
        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $canCart = $user !== null && $this->access->handle($user, Feature::ShopCart)->allowed;
        $loginUrl = str_replace('%2F', '/', route('login', ['wroc' => $request->getRequestUri()]));

        $catalogUrl = null;
        $similarCards = [];
        if ($lookup->area !== null && $lookup->legacyId !== null && $lookup->recordName !== null) {
            $catalogUrl = route('catalog.show', [$lookup->area->value, $lookup->legacyId]);
            $similarLimit = $this->recommendations->similarLimit();
            $similarCards = $this->recommendationCards->build(
                records: $this->recommendations->similarFor($lookup->area, $lookup->legacyId, $similarLimit * 4),
                limit: $similarLimit,
                canPublicOffers: true,
                userCity: $userCity,
            );
        }

        return response()->view('shop.offer-gone', [
            'recordName' => $lookup->recordName,
            'catalogUrl' => $catalogUrl,
            'similarCards' => $similarCards,
            'canCart' => $canCart,
            'guest' => $user === null,
            'loginUrl' => $loginUrl,
        ], 410);
    }
}
