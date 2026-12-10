<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Seo\StructuredData;
use App\Domain\Shops\Access;
use App\Domain\Shops\Contracts\CityShopAlerts;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Services\Data\ServiceCategorySummary;
use App\Domain\Shops\Services\Data\ServiceLookupStatus;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\ServiceRequests;
use App\Http\ServiceListingFilters;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Publiczny katalog usług (`/sklep/uslugi`, `/sklep/uslugi/{kategoria}`) i strona usługi (`/usluga/{id}-{slug}`). */
class ServiceCatalogController
{
    public function __construct(
        private PublicServices $publicServices,
        private ShopCatalog $shopCatalog,
        private ServiceListingFilters $filters,
        private ServiceRequests $serviceRequests,
        private Access $access,
        private ResolveAccess $resolveAccess,
        private CityShopAlerts $cityShopAlerts,
    ) {}

    public function index(Request $request): View
    {
        $resolved = $this->publicServices->resolve();
        abort_if($resolved === null, 404);

        return $this->renderListing(
            request: $request,
            serviceTree: $resolved['tree'],
            totalServiceOffers: $resolved['totalOffers'],
            activeCategory: null,
            parentCategory: null,
        );
    }

    public function category(Request $request, string $category): View
    {
        $resolved = $this->publicServices->resolve($category);
        abort_if($resolved === null || $resolved['category'] === null, 404);

        return $this->renderListing(
            request: $request,
            serviceTree: $resolved['tree'],
            totalServiceOffers: $resolved['totalOffers'],
            activeCategory: $resolved['category'],
            parentCategory: $resolved['parentCategory'],
        );
    }

    public function show(Request $request, int $id, string $slug): View|RedirectResponse
    {
        $lookup = $this->publicServices->lookup($id);

        if ($lookup->status === ServiceLookupStatus::NotFound) {
            abort(404);
        }

        if ($lookup->status === ServiceLookupStatus::Gone || $lookup->service === null) {
            abort(410);
        }

        $service = $lookup->service;
        if ($service->slug !== $slug) {
            return redirect()->route('services.show', [$service->id, $service->slug], 301);
        }

        $user = $request->user();
        $config = $this->serviceRequests->config();
        $similarServices = $this->publicServices->similar($service);

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
            ['name' => 'Usługi', 'url' => route('services.index')],
        ];
        if ($service->parentCategorySlug !== null && $service->parentCategoryName !== null) {
            $breadcrumbs[] = [
                'name' => $service->parentCategoryName,
                'url' => route('services.category', $service->parentCategorySlug),
            ];
        }
        $breadcrumbs[] = [
            'name' => $service->categoryName,
            'url' => route('services.category', $service->categorySlug),
        ];
        $breadcrumbs[] = [
            'name' => $service->title,
            'url' => route('services.show', [$service->id, $service->slug]),
        ];

        $city = trim($service->locationCity) !== '' ? $service->locationCity : 'Polska';
        $priceFromText = number_format($service->priceFromGrosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $seoTitle = $service->title.' | Usługi | Aikwarium';
        $seoDescription = Str::limit(
            $service->title.' ('.$city.'), cena od '.$priceFromText.' / '.$service->priceUnit->unitSuffix().'. '.trim(preg_replace('/\s+/', ' ', $service->description) ?? $service->description),
            160,
            '…',
            preserveWords: true,
        );

        return view('services.show', [
            'service' => $service,
            'similarServices' => $similarServices,
            'breadcrumbs' => $breadcrumbs,
            'seoTitle' => $seoTitle,
            'seoDescription' => $seoDescription,
            'canonicalUrl' => route('services.show', [$service->id, $service->slug]),
            'jsonLd' => StructuredData::graph([
                StructuredData::breadcrumbs($breadcrumbs),
                StructuredData::service($service, route('services.show', [$service->id, $service->slug])),
            ]),
            'formToken' => Crypt::encryptString((string) now()->timestamp),
            'guestEnabled' => (bool) ($config['guest_enabled'] ?? true),
            'isOwnShop' => $user !== null && $this->access->isMember($user, $service->shopId),
        ]);
    }

    /** @param list<ServiceCategorySummary> $serviceTree */
    private function renderListing(
        Request $request,
        array $serviceTree,
        int $totalServiceOffers,
        ?ServiceCategorySummary $activeCategory,
        ?ServiceCategorySummary $parentCategory,
    ): View {
        $baseUrl = $activeCategory !== null
            ? route('services.category', $activeCategory->slug)
            : route('services.index');

        $filterState = $this->filters->fromRequest($request, $baseUrl);
        $perPage = $this->publicServices->defaultPerPage();
        $listing = $this->publicServices->list(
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

        $user = $request->user();
        $canCart = $user !== null && $this->resolveAccess->handle($user, Feature::ShopCart)->allowed;
        $guest = $user === null;
        $loginUrl = route('login', ['wroc' => $request->getRequestUri()]);

        $shippingFallbackCards = [];
        $shippingFallback = false;
        if ($listing->total === 0 && $filterState->filter->hasLocation()) {
            $fallbackListing = $this->shopCatalog->listOffers(
                category: null,
                filter: new OfferFilter(shippingOnly: true),
                page: 1,
                perPage: $perPage,
            );
            if ($fallbackListing->items !== []) {
                $shippingFallback = true;
                $shippingFallbackCards = $fallbackListing->items;
            }
        }

        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $cityAlertCity = $filterState->unknownCity ?? $filterState->selectedCity ?? $userCity;
        $cityAlertRequested = $user !== null && $cityAlertCity !== null
            && $this->cityShopAlerts->hasForUser($user->id, $cityAlertCity);
        $showCityAlert = $listing->total === 0 && $filterState->filter->hasLocation();

        $shopResolved = $this->shopCatalog->resolve();
        $shopTree = $shopResolved !== null ? $shopResolved['tree'] : [];
        $totalShopOffers = $shopResolved !== null ? $shopResolved['totalOffers'] : 0;

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
            ['name' => 'Usługi', 'url' => route('services.index')],
        ];
        if ($parentCategory !== null) {
            $breadcrumbs[] = [
                'name' => $parentCategory->name,
                'url' => route('services.category', $parentCategory->slug),
            ];
        }
        if ($activeCategory !== null) {
            $breadcrumbs[] = [
                'name' => $activeCategory->name,
                'url' => route('services.category', $activeCategory->slug),
            ];
        }

        $seoTitle = $activeCategory !== null
            ? $activeCategory->effectiveSeoTitle()
            : 'Usługi akwarystyczne | Sklep | Aikwarium';
        $seoDescription = $activeCategory !== null
            ? $activeCategory->effectiveSeoDescription()
            : 'Usługi akwarystyczne od zweryfikowanych firm: zakładanie i aranżacja, serwis i czyszczenie, opieka wakacyjna, szkolenia i przeprowadzki akwariów.';
        $heading = $activeCategory !== null ? $activeCategory->name : 'Usługi akwarystyczne';
        $intro = $activeCategory !== null
            ? $activeCategory->intro
            : 'Zleć zakładanie, serwis, opiekę lub przeprowadzkę akwarium zweryfikowanym firmom z Twojej okolicy.';
        $description = $activeCategory?->description;

        $chips = match (true) {
            $activeCategory !== null && $activeCategory->children !== [] => $activeCategory->children,
            $parentCategory !== null && $parentCategory->children !== [] => $parentCategory->children,
            default => $serviceTree,
        };

        return view('services.index', [
            'shopTree' => $shopTree,
            'totalShopOffers' => $totalShopOffers,
            'serviceTree' => $serviceTree,
            'totalServiceOffers' => $totalServiceOffers,
            'activeCategory' => $activeCategory,
            'parentCategory' => $parentCategory,
            'chips' => $chips,
            'services' => $listing->items,
            'shippingFallback' => $shippingFallback,
            'shippingFallbackCards' => $shippingFallbackCards,
            'showCityAlert' => $showCityAlert,
            'cityAlertCity' => $cityAlertCity,
            'cityAlertRequested' => $cityAlertRequested,
            'canCart' => $canCart,
            'guest' => $guest,
            'loginUrl' => $loginUrl,
            'paginator' => $paginator,
            'filterState' => $filterState,
            'modes' => ServiceMode::cases(),
            'sorts' => $filterState->sorts(),
            'breadcrumbs' => $breadcrumbs,
            'seoTitle' => $seoTitle,
            'seoDescription' => $seoDescription,
            'heading' => $heading,
            'intro' => $intro,
            'description' => $description,
            'action' => $baseUrl,
        ]);
    }
}
