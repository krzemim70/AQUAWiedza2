<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\StructuredData;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\ShopCatalog;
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

        $canOffers = $access->handle($request->user(), Feature::PublicOffers)->allowed;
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
            'parameters' => CatalogDetails::parameters($entry, $access->handle($request->user(), Feature::TankHitDescription)->allowed),
            'photo' => $photo,
            'photoDimensions' => $photoDimensions,
            'metaDescription' => $metaDescription,
            'returnTo' => AdvisorReturn::results($request->query->all()['wroc'] ?? null),
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => $jsonLd,
            'offers' => $offers,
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
}
