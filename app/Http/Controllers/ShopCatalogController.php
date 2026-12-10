<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\StructuredData;
use App\Domain\Shops\Contracts\CityShopAlerts;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\ShopCategorySummary;
use App\Domain\Shops\Data\ShopOfferCard;
use App\Http\ListingFilters;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/** Publiczny katalog ofert sklepu: /sklep, /sklep/{dzial} i /sklep/{dzial}/{podkategoria}. */
class ShopCatalogController
{
    public function __construct(
        private ShopCatalog $shopCatalog,
        private FeaturedOffers $featuredOffers,
        private PublicServices $publicServices,
        private ListingFilters $listingFilters,
        private ResolveAccess $access,
        private CityShopAlerts $cityShopAlerts,
    ) {}

    public function index(Request $request): View
    {
        $resolved = $this->shopCatalog->resolve();
        abort_if($resolved === null, 404);

        return $this->renderListing(
            request: $request,
            tree: $resolved['tree'],
            totalShopOffers: $resolved['totalOffers'],
            department: null,
            subcategory: null,
        );
    }

    public function department(Request $request, string $department): View
    {
        $resolved = $this->shopCatalog->resolve($department);
        abort_if($resolved === null || $resolved['department'] === null, 404);

        return $this->renderListing(
            request: $request,
            tree: $resolved['tree'],
            totalShopOffers: $resolved['totalOffers'],
            department: $resolved['department'],
            subcategory: null,
        );
    }

    public function subcategory(Request $request, string $department, string $subcategory): View
    {
        $resolved = $this->shopCatalog->resolve($department, $subcategory);
        abort_if($resolved === null || $resolved['department'] === null || $resolved['subcategory'] === null, 404);

        return $this->renderListing(
            request: $request,
            tree: $resolved['tree'],
            totalShopOffers: $resolved['totalOffers'],
            department: $resolved['department'],
            subcategory: $resolved['subcategory'],
        );
    }

    /** @param list<ShopCategorySummary> $tree */
    private function renderListing(
        Request $request,
        array $tree,
        int $totalShopOffers,
        ?ShopCategorySummary $department,
        ?ShopCategorySummary $subcategory,
    ): View {
        $activeCategory = $subcategory ?? $department;

        $baseUrl = match (true) {
            $department !== null && $subcategory !== null => route('shop.subcategory', [$department->slug, $subcategory->slug]),
            $department !== null => route('shop.department', $department->slug),
            default => route('shop.index'),
        };

        $filterState = $this->listingFilters->fromRequest(
            request: $request,
            baseUrl: $baseUrl,
            defaultUserCity: false,
            allowAreaFilter: $activeCategory === null,
        );

        $perPage = $this->listingFilters->shopPerPage();
        $listing = $this->shopCatalog->listOffers(
            category: $activeCategory,
            filter: $filterState->filter,
            page: $filterState->page,
            perPage: $perPage,
        );

        $paginator = (new LengthAwarePaginator(
            items: $listing->items,
            total: $listing->total,
            perPage: $listing->perPage,
            currentPage: $listing->currentPage,
            options: ['path' => $request->url()],
        ))->withQueryString();

        $shippingFallbackCards = [];
        $shippingFallback = false;
        if ($listing->total === 0 && $filterState->filter->hasLocation()) {
            $fallbackListing = $this->shopCatalog->listOffers(
                category: $activeCategory,
                filter: $filterState->filter->forShippingFallback(),
                page: 1,
                perPage: $perPage,
            );
            if ($fallbackListing->items !== []) {
                $shippingFallback = true;
                $shippingFallbackCards = $fallbackListing->items;
            }
        }

        $user = $request->user();
        $canCart = $user !== null && $this->access->handle($user, Feature::ShopCart)->allowed;
        $guest = $user === null;
        $loginUrl = route('login', ['wroc' => $request->getRequestUri()]);
        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $cityAlertCity = $filterState->unknownCity ?? $filterState->selectedCity ?? $userCity;
        $cityAlertRequested = $user !== null && $cityAlertCity !== null
            && $this->cityShopAlerts->hasForUser($user->id, $cityAlertCity);
        $showCityAlert = $listing->total === 0 && $filterState->filter->hasLocation();
        $featuredGroups = ($filterState->page === 1 && ! $filterState->hasExplicitFiltersOrSort)
            ? $this->featuredOffers->forCategory($activeCategory, $userCity)
            : null;

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
        ];
        if ($department !== null) {
            $breadcrumbs[] = ['name' => $department->name, 'url' => route('shop.department', $department->slug)];
        }
        if ($department !== null && $subcategory !== null) {
            $breadcrumbs[] = ['name' => $subcategory->name, 'url' => route('shop.subcategory', [$department->slug, $subcategory->slug])];
        }

        $seoTitle = $activeCategory !== null
            ? $activeCategory->effectiveSeoTitle()
            : 'Sklep akwarystyczny | Aikwarium';
        $seoDescription = $activeCategory !== null
            ? $activeCategory->effectiveSeoDescription()
            : 'Przeglądaj oferty ryb, roślin, sprzętu, pielęgnacji i dekoracji akwariowych z lokalnych sklepów w Aikwarium.';
        $heading = $activeCategory !== null ? $activeCategory->name : 'Sklep akwarystyczny';
        $intro = $activeCategory !== null
            ? $activeCategory->intro
            : 'Wszystkie aktywne oferty lokalnych sklepów akwarystycznych powiązane z bazą wiedzy Aikwarium.';
        $description = $activeCategory?->description;

        $jsonLdNodes = [
            StructuredData::breadcrumbs($breadcrumbs),
        ];
        $itemList = StructuredData::offerItemList(
            cards: $listing->items,
            name: $heading,
            url: $filterState->canonicalUrl,
            itemUrl: static fn (ShopOfferCard $card): string => route('offers.show', [$card->offer->id, PublicOffer::slugFor($card->recordName)]),
            imageUrl: static fn (ShopOfferCard $card): ?string => $card->thumbnailUrl !== null && $card->thumbnailUrl !== '' ? url($card->thumbnailUrl) : null,
        );
        if ($itemList !== null) {
            $jsonLdNodes[] = $itemList;
        }
        $jsonLd = count($jsonLdNodes) === 1
            ? $jsonLdNodes[0]
            : StructuredData::graph($jsonLdNodes);

        $chips = $department !== null ? $department->children : $tree;
        $adArea = $activeCategory !== null ? $activeCategory->area->value : $filterState->filter->area?->value;
        $servicesTree = $this->publicServices->categoriesWithCounts();

        return view('shop.index', [
            'tree' => $tree,
            'totalShopOffers' => $totalShopOffers,
            'serviceCategories' => $servicesTree['tree'],
            'totalServiceOffers' => $servicesTree['totalOffers'],
            'department' => $department,
            'subcategory' => $subcategory,
            'activeCategory' => $activeCategory,
            'chips' => $chips,
            'featuredOffers' => $featuredGroups,
            'cards' => $listing->items,
            'shippingFallback' => $shippingFallback,
            'shippingFallbackCards' => $shippingFallbackCards,
            'showCityAlert' => $showCityAlert,
            'cityAlertCity' => $cityAlertCity,
            'cityAlertRequested' => $cityAlertRequested,
            'paginator' => $paginator,
            'filterState' => $filterState,
            'areas' => Area::cases(),
            'sorts' => $filterState->sorts(),
            'canCart' => $canCart,
            'guest' => $guest,
            'loginUrl' => $loginUrl,
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => $jsonLd,
            'seoTitle' => $seoTitle,
            'seoDescription' => $seoDescription,
            'heading' => $heading,
            'intro' => $intro,
            'description' => $description,
            'adArea' => $adArea,
            'action' => $baseUrl,
        ]);
    }
}
