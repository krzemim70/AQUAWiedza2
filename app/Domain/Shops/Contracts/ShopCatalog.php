<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\ShopCategorySummary;
use App\Domain\Shops\Data\ShopListingPage;
use App\Domain\Shops\Data\ShopOfferCard;
use App\Domain\Shops\Models\ShopCategory;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * Kontrakt publicznego katalogu ofert sklepu (`/sklep`, `/sklep/{dzial}`, `/sklep/{dzial}/{podkategoria}`).
 * Nie wykonuje zapytań do tabel KnowledgeBase; korzysta wyłącznie z kontraktu Catalog oraz PublicOffers.
 */
class ShopCatalog
{
    public function __construct(
        private Catalog $catalog,
        private PublicOffers $publicOffers,
        private Settings $settings,
    ) {}

    /**
     * Drzewo aktywnych działów z liczbami widocznych ofert.
     * Podkategorie bez aktywnych ofert są ukryte w drzewie.
     *
     * @return list<ShopCategorySummary>
     */
    public function tree(): array
    {
        return $this->buildTreeData()['tree'];
    }

    /**
     * Aktywny dział główny po slugu (wraz z liczbą ofert i niepustymi podkategoriami) lub null, gdy nie istnieje.
     */
    public function findDepartment(string $slug): ?ShopCategorySummary
    {
        $resolved = $this->resolve($slug);

        return $resolved['department'] ?? null;
    }

    /**
     * Aktywny dział i podkategoria po parze slugów lub null, gdy nie istnieje albo nie pasuje do działu.
     *
     * @return array{department: ShopCategorySummary, subcategory: ShopCategorySummary}|null
     */
    public function findSubcategory(string $departmentSlug, string $subcategorySlug): ?array
    {
        $resolved = $this->resolve($departmentSlug, $subcategorySlug);
        if ($resolved === null || $resolved['department'] === null || $resolved['subcategory'] === null) {
            return null;
        }

        return [
            'department' => $resolved['department'],
            'subcategory' => $resolved['subcategory'],
        ];
    }

    /**
     * Jedno wywołanie dla widoku `/sklep*`: drzewo kategorii, łączna liczba ofert i opcjonalnie aktywny dział/podkategoria.
     * Zwraca null, gdy podano nieistniejący lub nieaktywny slug działu bądź podkategorii.
     *
     * @return array{
     *     tree: list<ShopCategorySummary>,
     *     totalOffers: int,
     *     department: ShopCategorySummary|null,
     *     subcategory: ShopCategorySummary|null,
     * }|null
     */
    public function resolve(?string $departmentSlug = null, ?string $subcategorySlug = null): ?array
    {
        $data = $this->buildTreeData();

        if ($departmentSlug === null) {
            return [
                'tree' => $data['tree'],
                'totalOffers' => $data['totalOffers'],
                'department' => null,
                'subcategory' => null,
            ];
        }

        $department = $data['departmentsBySlug'][$departmentSlug] ?? null;
        if ($department === null) {
            return null;
        }

        if ($subcategorySlug === null) {
            return [
                'tree' => $data['tree'],
                'totalOffers' => $data['totalOffers'],
                'department' => $department,
                'subcategory' => null,
            ];
        }

        $subcategory = $data['subcategoriesByKey'][$departmentSlug.'/'.$subcategorySlug] ?? null;
        if ($subcategory === null) {
            return null;
        }

        return [
            'tree' => $data['tree'],
            'totalOffers' => $data['totalOffers'],
            'department' => $department,
            'subcategory' => $subcategory,
        ];
    }

    /**
     * Stronicowana lista ofert dla całego sklepu lub wskazanej kategorii z filtrami i sortowaniem.
     */
    public function listOffers(
        ?ShopCategorySummary $category,
        OfferFilter $filter,
        int $page = 1,
        ?int $perPage = null,
    ): ShopListingPage {
        $effectiveFilter = $category !== null
            ? new OfferFilter(
                city: $filter->city,
                area: $category->area,
                inStockOnly: $filter->inStockOnly,
                deliveryOnly: $filter->deliveryOnly,
                shippingOnly: $filter->shippingOnly,
                minPriceGrosze: $filter->minPriceGrosze,
                maxPriceGrosze: $filter->maxPriceGrosze,
                sort: $filter->sort,
                shopId: $filter->shopId,
                latitude: $filter->latitude,
                longitude: $filter->longitude,
                radiusKm: $filter->radiusKm,
            )
            : $filter;

        $offers = $this->publicOffers->search($effectiveFilter);
        $fieldMap = $this->catalog->categoryFieldMap();

        $matched = [];
        foreach ($offers as $offer) {
            $entry = $fieldMap[$offer->area->value.':'.$offer->legacyId] ?? null;
            if ($entry === null) {
                continue;
            }
            if ($category !== null && ! $category->matchesEntry($offer->area, $entry['values'])) {
                continue;
            }
            $matched[] = ['offer' => $offer, 'name' => $entry['name']];
        }

        $perPage = max(1, $perPage ?? $this->defaultPerPage());
        $page = max(1, $page);
        $total = count($matched);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = array_slice($matched, ($page - 1) * $perPage, $perPage);

        $thumbnails = $this->thumbnailsForSlice($slice);

        $cards = [];
        foreach ($slice as $row) {
            $offer = $row['offer'];
            $thumb = $thumbnails[$offer->area->value.':'.$offer->legacyId] ?? null;
            $cards[] = new ShopOfferCard(
                offer: $offer,
                recordName: $row['name'],
                thumbnailUrl: $thumb !== null ? $thumb['url'] : null,
                thumbnailIsTest: $thumb !== null ? $thumb['is_test'] : false,
                thumbnailShopName: $thumb !== null ? $thumb['shop_name'] : null,
            );
        }

        return new ShopListingPage(
            items: $cards,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            lastPage: $lastPage,
        );
    }

    /** @param list<string> $recent
     * @return list<ShopOfferCard>
     */
    public function forRecent(array $recent): array
    {
        $page = $this->listOffers(null, new OfferFilter, perPage: PHP_INT_MAX);
        $cards = [];
        foreach ($recent as $key) {
            foreach ($page->items as $card) {
                if ($card->offer->area->value.':'.$card->offer->legacyId === $key) {
                    $cards[] = $card;
                    break;
                }
            }
        }

        return $cards;
    }

    public function defaultPerPage(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['shop_per_page'] ?? 12));
    }

    /**
     * Aktywny dział główny sklepu odpowiadający obszarowi bazy wiedzy (do okruszków i linków).
     *
     * @return array{slug: string, name: string}|null
     */
    public function departmentLinkForArea(Area $area): ?array
    {
        $category = ShopCategory::query()
            ->active()
            ->roots()
            ->where('area', $area->value)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first(['slug', 'name']);

        if ($category === null) {
            return null;
        }

        return [
            'slug' => $category->slug,
            'name' => $category->name,
        ];
    }

    /**
     * Aktywny dział główny i dopasowana podkategoria dla rekordu bazy wiedzy (do okruszków na karcie oferty).
     *
     * @return array{
     *     department: array{slug: string, name: string}|null,
     *     subcategory: array{slug: string, name: string}|null,
     * }
     */
    public function categoryLinksForRecord(Area $area, string $legacyId): array
    {
        $department = ShopCategory::query()
            ->active()
            ->roots()
            ->where('area', $area->value)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        if ($department === null) {
            return ['department' => null, 'subcategory' => null];
        }

        $departmentLink = [
            'slug' => $department->slug,
            'name' => $department->name,
        ];

        $entry = $this->catalog->categoryFieldMap()[$area->value.':'.$legacyId] ?? null;
        if ($entry === null) {
            return ['department' => $departmentLink, 'subcategory' => null];
        }

        $children = ShopCategory::query()
            ->active()
            ->where('parent_id', $department->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($children as $child) {
            if ($child->matchesEntry($area, $entry['values'])) {
                return [
                    'department' => $departmentLink,
                    'subcategory' => [
                        'slug' => $child->slug,
                        'name' => $child->name,
                    ],
                ];
            }
        }

        return ['department' => $departmentLink, 'subcategory' => null];
    }

    /**
     * Inne dostępne oferty tego samego sklepu (z priorytetem dla tej samej placówki), bez bieżącej oferty.
     * Limit pochodzi z ustawienia `advisor.search.listing` (`similar_limit`).
     *
     * @return list<ShopOfferCard>
     */
    public function moreFromShop(int $shopId, int $locationId, int $excludeOfferId, ?int $limit = null): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);
        $max = max(1, $limit ?? (int) ($config['similar_limit'] ?? 4));

        $offers = $this->publicOffers->search(new OfferFilter(
            shopId: $shopId,
        ));

        $candidates = array_values(array_filter(
            $offers,
            static fn (PublicOffer $offer): bool => $offer->id !== $excludeOfferId && $offer->freeQty > 0,
        ));

        if ($candidates === []) {
            return [];
        }

        usort($candidates, static fn (PublicOffer $a, PublicOffer $b): int => [
            $a->locationId !== $locationId,
            ! $a->inStock,
            $a->priceGrosze,
            $a->id,
        ] <=> [
            $b->locationId !== $locationId,
            ! $b->inStock,
            $b->priceGrosze,
            $b->id,
        ]);

        $fieldMap = $this->catalog->categoryFieldMap();
        /** @var list<array{offer: PublicOffer, name: string}> $selected */
        $selected = [];
        foreach ($candidates as $offer) {
            $entry = $fieldMap[$offer->area->value.':'.$offer->legacyId] ?? null;
            if ($entry === null) {
                continue;
            }
            $selected[] = ['offer' => $offer, 'name' => $entry['name']];
            if (count($selected) >= $max) {
                break;
            }
        }

        if ($selected === []) {
            return [];
        }

        $thumbnails = $this->thumbnailsForSlice($selected);

        $cards = [];
        foreach ($selected as $row) {
            $offer = $row['offer'];
            $thumb = $thumbnails[$offer->area->value.':'.$offer->legacyId] ?? null;
            $cards[] = new ShopOfferCard(
                offer: $offer,
                recordName: $row['name'],
                thumbnailUrl: $thumb !== null ? $thumb['url'] : null,
                thumbnailIsTest: $thumb !== null ? $thumb['is_test'] : false,
                thumbnailShopName: $thumb !== null ? $thumb['shop_name'] : null,
            );
        }

        return $cards;
    }

    /**
     * Aktywne działy i podkategorie (wyłącznie gdy dział nadrzędny jest aktywny) do mapy witryny.
     *
     * @return list<array{slug: string, parentSlug: string|null, updatedAt: Carbon|null}>
     */
    public function activeForSitemap(): array
    {
        $categories = ShopCategory::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'slug', 'updated_at']);

        /** @var array<int, string> $rootSlugs */
        $rootSlugs = [];
        /** @var list<array{slug: string, parentSlug: string|null, updatedAt: Carbon|null}> $rows */
        $rows = [];

        foreach ($categories as $category) {
            if ($category->parent_id === null) {
                $rootSlugs[$category->id] = $category->slug;
                $rows[] = [
                    'slug' => $category->slug,
                    'parentSlug' => null,
                    'updatedAt' => $category->updated_at,
                ];
            }
        }

        foreach ($categories as $category) {
            if ($category->parent_id !== null && isset($rootSlugs[$category->parent_id])) {
                $rows[] = [
                    'slug' => $category->slug,
                    'parentSlug' => $rootSlugs[$category->parent_id],
                    'updatedAt' => $category->updated_at,
                ];
            }
        }

        return $rows;
    }

    /**
     * Lekki podpis i ostatnia data aktualizacji aktywnych kategorii do cache i lastmod mapy witryny.
     *
     * @return array{count: int, lastmod: Carbon|null, signature: string}
     */
    public function sitemapMeta(): array
    {
        $items = $this->activeForSitemap();
        $lastmod = null;
        foreach ($items as $item) {
            if ($item['updatedAt'] !== null && ($lastmod === null || $item['updatedAt']->gt($lastmod))) {
                $lastmod = $item['updatedAt'];
            }
        }

        return [
            'count' => count($items),
            'lastmod' => $lastmod,
            'signature' => count($items).':'.($lastmod?->toAtomString() ?? ''),
        ];
    }

    /**
     * @return array{
     *     tree: list<ShopCategorySummary>,
     *     totalOffers: int,
     *     departmentsBySlug: array<string, ShopCategorySummary>,
     *     subcategoriesByKey: array<string, ShopCategorySummary>,
     * }
     */
    private function buildTreeData(): array
    {
        /** @var EloquentCollection<int, ShopCategory> $categories */
        $categories = ShopCategory::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $allOffers = $this->publicOffers->search(new OfferFilter);
        $fieldMap = $this->catalog->categoryFieldMap();

        $offersWithValues = [];
        foreach ($allOffers as $offer) {
            $entry = $fieldMap[$offer->area->value.':'.$offer->legacyId] ?? null;
            if ($entry === null) {
                continue;
            }
            $offersWithValues[] = [
                'area' => $offer->area,
                'values' => $entry['values'],
            ];
        }

        /** @var array<int, list<ShopCategory>> $childrenByParent */
        $childrenByParent = [];
        /** @var list<ShopCategory> $roots */
        $roots = [];

        foreach ($categories as $category) {
            if ($category->parent_id === null) {
                $roots[] = $category;
            } else {
                $childrenByParent[$category->parent_id][] = $category;
            }
        }

        $tree = [];
        $departmentsBySlug = [];
        $subcategoriesByKey = [];

        foreach ($roots as $root) {
            $rootCount = $this->countMatching($root, $offersWithValues);
            $visibleChildren = [];

            foreach ($childrenByParent[$root->id] ?? [] as $child) {
                $childCount = $this->countMatching($child, $offersWithValues);
                $childSummary = $this->toSummary($child, $root->slug, $childCount, []);
                $subcategoriesByKey[$root->slug.'/'.$child->slug] = $childSummary;

                if ($childCount > 0) {
                    $visibleChildren[] = $childSummary;
                }
            }

            $rootSummary = $this->toSummary($root, null, $rootCount, $visibleChildren);
            $tree[] = $rootSummary;
            $departmentsBySlug[$root->slug] = $rootSummary;
        }

        return [
            'tree' => $tree,
            'totalOffers' => count($offersWithValues),
            'departmentsBySlug' => $departmentsBySlug,
            'subcategoriesByKey' => $subcategoriesByKey,
        ];
    }

    /**
     * @param  list<array{area: Area, values: array<string, list<string>>}>  $offersWithValues
     */
    private function countMatching(ShopCategory $category, array $offersWithValues): int
    {
        $count = 0;
        foreach ($offersWithValues as $item) {
            if ($category->matchesEntry($item['area'], $item['values'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<ShopCategorySummary>  $children
     */
    private function toSummary(ShopCategory $category, ?string $parentSlug, int $offerCount, array $children): ShopCategorySummary
    {
        return new ShopCategorySummary(
            id: $category->id,
            parentId: $category->parent_id,
            slug: $category->slug,
            parentSlug: $parentSlug,
            name: $category->name,
            area: $category->area,
            filterColumn: $category->filter_column,
            filterValue: $category->filter_value,
            intro: $category->intro,
            description: $category->description,
            seoTitle: $category->seo_title,
            seoDescription: $category->seo_description,
            sortOrder: $category->sort_order,
            offerCount: $offerCount,
            children: $children,
        );
    }

    /**
     * @param  list<array{offer: PublicOffer, name: string}>  $slice
     * @return array<string, array{url: string, is_test: bool, shop_name: string|null}>
     */
    private function thumbnailsForSlice(array $slice): array
    {
        /** @var array<string, list<string>> $idsByArea */
        $idsByArea = [];
        foreach ($slice as $row) {
            $offer = $row['offer'];
            $idsByArea[$offer->area->value][] = $offer->legacyId;
        }

        $result = [];
        foreach ($idsByArea as $areaValue => $ids) {
            $area = Area::from($areaValue);
            $uniqueIds = array_values(array_unique($ids));
            foreach ($this->catalog->thumbnailPhotos($area, $uniqueIds) as $legacyId => $photo) {
                $result[$areaValue.':'.$legacyId] = $photo;
            }
        }

        return $result;
    }
}
