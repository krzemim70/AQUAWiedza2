<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Models\ShopState;
use App\Http\ListingFilters;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Publiczna strona sklepu `/sklepy/{slug}` oraz przekierowanie 301 z `/sklepy/{id}`. */
class PublicShopController
{
    public function __construct(
        private PublicShops $publicShops,
        private ShopCatalog $shopCatalog,
        private ListingFilters $listingFilters,
        private ResolveAccess $access,
    ) {}

    public function redirectLegacy(Request $request, int $id): RedirectResponse|Response
    {
        $resolved = $this->publicShops->resolveById($id);
        if ($resolved === null) {
            abort(404);
        }

        if (in_array($resolved['state'], [ShopState::Suspended, ShopState::Ended], true)) {
            return $this->goneResponse();
        }

        abort_if($resolved['state'] !== ShopState::Active, 404);

        $target = route('shops.show', $resolved['slug']);
        $query = $request->getQueryString();
        if ($query !== null && $query !== '') {
            $target .= '?'.$query;
        }

        return redirect()->to($target, 301);
    }

    public function show(Request $request, string $shop): View|Response
    {
        $profile = $this->publicShops->findBySlug($shop);
        if ($profile === null) {
            abort(404);
        }

        if ($profile->isGone()) {
            return $this->goneResponse();
        }

        abort_if(! $profile->isActive(), 404);

        $baseUrl = route('shops.show', $profile->slug);
        $filterState = $this->listingFilters->fromRequest(
            request: $request,
            baseUrl: $baseUrl,
            defaultUserCity: false,
            allowAreaFilter: true,
            shopId: $profile->id,
        );

        $perPage = $this->listingFilters->shopPerPage();
        $listing = $this->shopCatalog->listOffers(
            category: null,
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
        $canCart = $user !== null && $this->access->handle($user, Feature::ShopCart)->allowed;
        $guest = $user === null;
        $loginUrl = str_replace('%2F', '/', route('login', ['wroc' => $request->getRequestUri()]));

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Sklep', 'url' => route('shop.index')],
            ['name' => $profile->name, 'url' => $baseUrl],
        ];

        $breadcrumbJsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(
                static fn (array $item, int $index): array => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $item['name'],
                    'item' => $item['url'],
                ],
                $breadcrumbs,
                array_keys($breadcrumbs),
            ),
        ];

        $cities = $profile->cities();
        $deliveryModes = ['odbiór osobisty'];
        if ($profile->offersDelivery()) {
            $deliveryModes[] = 'dowóz lokalny';
        }
        if ($profile->offersShipping()) {
            $deliveryModes[] = 'wysyłka kurierska';
        }

        $seoTitle = $profile->name.' | Sklep akwarystyczny | Aikwarium';
        $seoDescription = Str::limit(
            $profile->name
            .($cities !== [] ? ' ('.implode(', ', $cities).')' : '')
            .': aktualne oferty akwarystyczne w Aikwarium. Formy realizacji: '
            .implode(', ', $deliveryModes).'.',
            160,
            '…',
            preserveWords: true,
        );

        return view('shops.show', [
            'shop' => $profile,
            'cards' => $listing->items,
            'paginator' => $paginator,
            'filterState' => $filterState,
            'areas' => Area::cases(),
            'sorts' => OfferSort::cases(),
            'canCart' => $canCart,
            'guest' => $guest,
            'loginUrl' => $loginUrl,
            'breadcrumbs' => $breadcrumbs,
            'breadcrumbJsonLd' => $breadcrumbJsonLd,
            'seoTitle' => $seoTitle,
            'seoDescription' => $seoDescription,
            'action' => $baseUrl,
        ]);
    }

    private function goneResponse(): Response
    {
        return response()->view('errors.410', [
            'heading' => 'Ten sklep nie jest już dostępny',
            'description' => 'Strona sklepu została zawieszona lub zamknięta. Aktualne oferty innych sklepów znajdziesz w katalogu.',
        ], 410);
    }
}
