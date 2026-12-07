<?php

namespace App\Http\Controllers;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicShops;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/** robots.txt i sitemap.xml. Mapa jest w cache pod kluczem z ID aktywnej partii oraz skrótem sekcji mapy. */
class SeoController
{
    public function robots(): Response
    {
        $body = config('seo.indexable')
            ? "User-agent: *\nDisallow: /admin\nDisallow: /panel-sklepu\nDisallow: /moje-akwarium\nDisallow: /moje-konto\nDisallow: /koszyk\nDisallow: /zamowienia\nDisallow: /logowanie\nDisallow: /rejestracja\nDisallow: /haslo\n\nSitemap: ".route('sitemap')."\n"
            : "User-agent: *\nDisallow: /\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(Catalog $catalog, Settings $settings, PublicShops $shops): Response
    {
        /** @var array<string, bool> $sections */
        $sections = (array) $settings->get(SettingKey::SeoSitemapSections);
        $creatorEnabled = (bool) $settings->get(SettingKey::CreatorEnabled);
        $cacheKey = self::sitemapCacheKey($catalog->activeBatchId(), $sections, $creatorEnabled);

        $xml = Cache::remember($cacheKey, now()->addDay(), function () use ($catalog, $sections, $creatorEnabled, $shops): string {
            $lastmod = $catalog->activatedAt()?->toAtomString();
            $urls = [];

            if ($sections['static'] ?? true) {
                $urls[] = [route('home'), null];
                $urls[] = [route('drop.show'), null];
                $urls[] = [route('advisor'), null];
                $urls[] = [route('advisor.together'), null];

                $staticRoutes = [
                    ...($creatorEnabled ? ['creator.show'] : []),
                    'calculators.index',
                    'calculators.volume',
                    'calculators.dosage',
                    'calculators.co2',
                    'calculators.stocking',
                ];

                foreach ($staticRoutes as $routeName) {
                    if (Route::has($routeName)) {
                        $urls[] = [route($routeName), null];
                    }
                }
            }

            if ($sections['pages'] ?? true) {
                foreach (PageController::SLUGS as $slug) {
                    $urls[] = [route('page', $slug), null];
                }
            }

            if (($sections['promotions'] ?? true) && Route::has('promotions.index')) {
                $urls[] = [route('promotions.index'), null];
            }

            if (($sections['shops'] ?? true) && Route::has('shops.show')) {
                foreach ($shops->activeForSitemap() as $shop) {
                    $urls[] = [route('shops.show', $shop['slug']), $shop['updatedAt']?->toAtomString()];
                }
            }

            foreach (Area::cases() as $area) {
                if (! ($sections[$area->value] ?? true)) {
                    continue;
                }
                foreach ($catalog->snapshot($area) as $entry) {
                    $urls[] = [route('catalog.show', [$area->value, $entry->id]), $lastmod];
                }
            }

            $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
            foreach ($urls as [$loc, $mod]) {
                $out .= '<url><loc>'.e($loc).'</loc>'.($mod ? '<lastmod>'.$mod.'</lastmod>' : '').'</url>'."\n";
            }

            return $out.'</urlset>'."\n";
        });

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /** @param array<string, mixed> $sections */
    public static function sitemapCacheKey(?int $batchId, array $sections, bool $creatorEnabled = true): string
    {
        ksort($sections);
        $payload = $creatorEnabled ? $sections : ['sections' => $sections, 'creator' => false];
        $hash = substr(hash('xxh3', (string) json_encode($payload)), 0, 12);

        return 'sitemap.'.($batchId ?? 'none').'.'.$hash;
    }
}
