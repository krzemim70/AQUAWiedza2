<?php

namespace App\Http\Controllers;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Contracts\ShopCatalog;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/** robots.txt, indeks mapy witryny (/sitemap.xml) oraz podmapy w pamięci podręcznej. */
class SeoController
{
    public function robots(): Response
    {
        $body = config('seo.indexable')
            ? "User-agent: *\nDisallow: /admin\nDisallow: /panel-sklepu\nDisallow: /moje-akwarium\nDisallow: /moje-konto\nDisallow: /koszyk\nDisallow: /zamowienia\nDisallow: /logowanie\nDisallow: /rejestracja\nDisallow: /haslo\n\nSitemap: ".route('sitemap')."\n"
            : "User-agent: *\nDisallow: /\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** Indeks mapy witryny (`/sitemap.xml`) wskazujący wyłącznie włączone i niepuste podmapy. */
    public function sitemap(
        Catalog $catalog,
        Settings $settings,
        PublicShops $shops,
        ShopCatalog $shopCatalog,
        Campaigns $campaigns,
        PublicServices $services,
        PublicOffers $publicOffers,
    ): Response {
        $sections = $this->sections($settings);
        $creatorEnabled = (bool) $settings->get(SettingKey::CreatorEnabled);
        $batchId = $catalog->activeBatchId();

        $categoriesMeta = ($sections['categories'] ?? true) && Route::has('shop.index')
            ? $shopCatalog->sitemapMeta()
            : ['count' => 0, 'lastmod' => null, 'signature' => 'off'];

        $shopsMeta = ($sections['shops'] ?? true) && Route::has('shops.show')
            ? $shops->sitemapMeta()
            : ['count' => 0, 'lastmod' => null, 'signature' => 'off'];

        $promotionsMeta = ($sections['promotions'] ?? true) && Route::has('promotions.index')
            ? $campaigns->sitemapMeta()
            : ['count' => 0, 'lastmod' => null, 'signature' => 'off'];

        $offersData = ($sections['offers'] ?? true) && Route::has('offers.show')
            ? $publicOffers->sitemapData()
            : null;
        $offersCount = $offersData !== null ? count($offersData['offers']) : 0;

        $servicesData = ($sections['services'] ?? true) && Route::has('services.show')
            ? $services->sitemapData()
            : null;
        $servicesCount = $servicesData !== null ? count($servicesData['offers']) : 0;

        $pagesSlugs = ($sections['pages'] ?? true) ? PageController::indexableSlugs() : [];

        $areaCounts = [];
        foreach (Area::cases() as $area) {
            $areaCounts[$area->value] = ($sections[$area->value] ?? true) && $batchId !== null
                ? $catalog->count($area)
                : 0;
        }

        $fingerprint = implode('|', [
            'pages:'.count($pagesSlugs),
            'cat:'.$categoriesMeta['signature'],
            'shops:'.$shopsMeta['signature'],
            'promo:'.$promotionsMeta['signature'],
            'offers:'.($offersData['signature'] ?? 'off'),
            'services:'.($servicesData['signature'] ?? 'off'),
            'areas:'.implode(',', $areaCounts),
        ]);

        $cacheKey = self::sitemapCacheKey($batchId, $sections, $creatorEnabled, $fingerprint);

        $xml = Cache::remember($cacheKey, now()->addHour(), function () use (
            $catalog,
            $sections,
            $pagesSlugs,
            $categoriesMeta,
            $shopsMeta,
            $promotionsMeta,
            $offersData,
            $offersCount,
            $servicesData,
            $servicesCount,
            $areaCounts,
        ): string {
            /** @var list<array{0: string, 1: string|null}> $sitemaps */
            $sitemaps = [];

            if (($sections['static'] ?? true) && Route::has('sitemap.static')) {
                $sitemaps[] = [route('sitemap.static'), null];
            }

            if ($pagesSlugs !== [] && Route::has('sitemap.pages')) {
                $sitemaps[] = [route('sitemap.pages'), null];
            }

            if (($sections['categories'] ?? true) && Route::has('shop.index') && Route::has('sitemap.categories')) {
                $sitemaps[] = [route('sitemap.categories'), $categoriesMeta['lastmod']?->toAtomString()];
            }

            if (($sections['promotions'] ?? true) && Route::has('promotions.index') && Route::has('sitemap.promotions')) {
                $sitemaps[] = [route('sitemap.promotions'), $promotionsMeta['lastmod']?->toAtomString()];
            }

            if (($sections['shops'] ?? true) && $shopsMeta['count'] > 0 && Route::has('shops.show') && Route::has('sitemap.shops')) {
                $sitemaps[] = [route('sitemap.shops'), $shopsMeta['lastmod']?->toAtomString()];
            }

            if ($offersData !== null && $offersCount > 0 && Route::has('sitemap.offers')) {
                $sitemaps[] = [route('sitemap.offers'), $offersData['lastmod']?->toAtomString()];
            }

            if ($servicesData !== null && $servicesCount > 0 && Route::has('sitemap.services')) {
                $sitemaps[] = [route('sitemap.services'), $servicesData['lastmod']?->toAtomString()];
            }

            $catalogLastmod = $catalog->activatedAt()?->toAtomString();
            foreach (Area::cases() as $area) {
                if ($areaCounts[$area->value] > 0 && Route::has('sitemap.catalog')) {
                    $sitemaps[] = [route('sitemap.catalog', $area->value), $catalogLastmod];
                }
            }

            return $this->renderIndex($sitemaps);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapStatic(Settings $settings): Response
    {
        $sections = $this->sections($settings);
        abort_unless($sections['static'] ?? true, 404);

        $creatorEnabled = (bool) $settings->get(SettingKey::CreatorEnabled);
        $cacheKey = self::submapCacheKey('static', $creatorEnabled ? '1' : '0');

        $xml = Cache::remember($cacheKey, now()->addDay(), function () use ($creatorEnabled): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [
                [route('home'), null],
                [route('drop.show'), null],
                [route('advisor'), null],
                [route('advisor.together'), null],
            ];

            $optionalRoutes = [
                'catalog.search',
                ...($creatorEnabled ? ['creator.show'] : []),
                'calculators.index',
                'calculators.volume',
                'calculators.dosage',
                'calculators.co2',
                'calculators.stocking',
            ];

            foreach ($optionalRoutes as $routeName) {
                if (Route::has($routeName)) {
                    $urls[] = [route($routeName), null];
                }
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapPages(Settings $settings): Response
    {
        $sections = $this->sections($settings);
        $slugs = ($sections['pages'] ?? true) ? PageController::indexableSlugs() : [];
        abort_if($slugs === [], 404);

        $cacheKey = self::submapCacheKey('pages', implode(',', $slugs));

        $xml = Cache::remember($cacheKey, now()->addDay(), function () use ($slugs): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [];
            foreach ($slugs as $slug) {
                $urls[] = [route('page', $slug), null];
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapCategories(Settings $settings, ShopCatalog $shopCatalog): Response
    {
        $sections = $this->sections($settings);
        abort_unless(($sections['categories'] ?? true) && Route::has('shop.index'), 404);

        $meta = $shopCatalog->sitemapMeta();
        $cacheKey = self::submapCacheKey('categories', $meta['signature']);

        $xml = Cache::remember($cacheKey, now()->addHour(), function () use ($shopCatalog, $meta): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [
                [route('shop.index'), $meta['lastmod']?->toAtomString()],
            ];

            foreach ($shopCatalog->activeForSitemap() as $category) {
                $loc = $category['parentSlug'] !== null
                    ? route('shop.subcategory', [$category['parentSlug'], $category['slug']])
                    : route('shop.department', $category['slug']);

                $urls[] = [$loc, $category['updatedAt']?->toAtomString()];
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapShops(Settings $settings, PublicShops $shops): Response
    {
        $sections = $this->sections($settings);
        abort_unless(($sections['shops'] ?? true) && Route::has('shops.show'), 404);

        $meta = $shops->sitemapMeta();
        abort_if($meta['count'] === 0, 404);

        $cacheKey = self::submapCacheKey('shops', $meta['signature']);

        $xml = Cache::remember($cacheKey, now()->addHour(), function () use ($shops): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [];
            $hasReviews = Route::has('shops.reviews.index');

            foreach ($shops->activeForSitemap() as $shop) {
                $urls[] = [route('shops.show', $shop['slug']), $shop['updatedAt']?->toAtomString()];
                if ($hasReviews) {
                    $urls[] = [route('shops.reviews.index', $shop['slug']), $shop['reviewsUpdatedAt']?->toAtomString()];
                }
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapOffers(Settings $settings, PublicOffers $publicOffers): Response
    {
        $sections = $this->sections($settings);
        abort_unless(($sections['offers'] ?? true) && Route::has('offers.show'), 404);

        $data = $publicOffers->sitemapData();
        abort_if($data['offers'] === [], 404);

        $cacheKey = self::submapCacheKey('offers', $data['signature']);

        $xml = Cache::remember($cacheKey, now()->addHour(), function () use ($data): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [];
            foreach ($data['offers'] as $offer) {
                $urls[] = [route('offers.show', [$offer['id'], $offer['slug']]), $offer['updatedAt']?->toAtomString()];
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapServices(Settings $settings, PublicServices $services): Response
    {
        $sections = $this->sections($settings);
        abort_unless(($sections['services'] ?? true) && Route::has('services.show'), 404);

        $data = $services->sitemapData();
        abort_if($data['offers'] === [], 404);

        $cacheKey = self::submapCacheKey('services', $data['signature']);

        $xml = Cache::remember($cacheKey, now()->addHour(), function () use ($data): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [[route('services.index'), $data['lastmod']?->toAtomString()]];

            foreach ($data['categories'] as $slug) {
                $urls[] = [route('services.category', $slug), null];
            }

            foreach ($data['offers'] as $offer) {
                $urls[] = [route('services.show', [$offer['id'], $offer['slug']]), $offer['updatedAt']?->toAtomString()];
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapPromotions(Settings $settings, Campaigns $campaigns): Response
    {
        $sections = $this->sections($settings);
        abort_unless(($sections['promotions'] ?? true) && Route::has('promotions.index'), 404);

        $meta = $campaigns->sitemapMeta();
        $cacheKey = self::submapCacheKey('promotions', $meta['signature']);

        $xml = Cache::remember($cacheKey, now()->addHour(), function () use ($campaigns, $meta): string {
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [
                [route('promotions.index'), $meta['lastmod']?->toAtomString()],
            ];

            if (Route::has('promotions.show')) {
                foreach ($campaigns->activeForSitemap() as $campaign) {
                    $urls[] = [route('promotions.show', $campaign['slug']), $campaign['updatedAt']?->toAtomString()];
                }
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    public function sitemapCatalog(Area $area, Catalog $catalog, Settings $settings): Response
    {
        $sections = $this->sections($settings);
        abort_unless($sections[$area->value] ?? true, 404);

        $batchId = $catalog->activeBatchId();
        abort_if($batchId === null || $catalog->count($area) === 0, 404);

        $cacheKey = self::submapCacheKey('catalog-'.$area->value, (string) $batchId);

        $xml = Cache::remember($cacheKey, now()->addDay(), function () use ($area, $catalog): string {
            $lastmod = $catalog->activatedAt()?->toAtomString();
            /** @var list<array{0: string, 1: string|null}> $urls */
            $urls = [];

            foreach ($catalog->snapshot($area) as $entry) {
                $urls[] = [route('catalog.show', [$area->value, $entry->id]), $lastmod];
            }

            return $this->renderUrlset($urls);
        });

        return $this->xmlResponse($xml);
    }

    /** @param array<string, mixed> $sections */
    public static function sitemapCacheKey(?int $batchId, array $sections, bool $creatorEnabled = true, string $fingerprint = ''): string
    {
        ksort($sections);
        $payload = [
            'sections' => $sections,
            'creator' => $creatorEnabled,
            'fingerprint' => $fingerprint,
        ];
        $hash = substr(hash('xxh3', (string) json_encode($payload)), 0, 12);

        return 'sitemap.'.($batchId ?? 'none').'.'.$hash;
    }

    public static function submapCacheKey(string $name, string $version): string
    {
        $hash = substr(hash('xxh3', $version), 0, 12);

        return 'sitemap.sub.'.$name.'.'.$hash;
    }

    /** @return array<string, bool> */
    private function sections(Settings $settings): array
    {
        /** @var array<string, bool> */
        return (array) $settings->get(SettingKey::SeoSitemapSections);
    }

    /** @param list<array{0: string, 1: string|null}> $sitemaps */
    private function renderIndex(array $sitemaps): string
    {
        $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($sitemaps as [$loc, $mod]) {
            $out .= '<sitemap><loc>'.e($loc).'</loc>'
                .($mod !== null ? '<lastmod>'.e($mod).'</lastmod>' : '')
                .'</sitemap>'."\n";
        }

        return $out.'</sitemapindex>'."\n";
    }

    /** @param list<array{0: string, 1: string|null}> $urls */
    private function renderUrlset(array $urls): string
    {
        $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($urls as [$loc, $mod]) {
            $out .= '<url><loc>'.e($loc).'</loc>'
                .($mod !== null ? '<lastmod>'.e($mod).'</lastmod>' : '')
                .'</url>'."\n";
        }

        return $out.'</urlset>'."\n";
    }

    private function xmlResponse(string $xml): Response
    {
        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
