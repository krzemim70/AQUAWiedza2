<?php

namespace App\Http\Middleware;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\Contracts\PublicSeo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 301: końcowy ukośnik (jak w WordPressie) i stare adresy z tabeli `seo_redirects`. Tylko GET/HEAD. */
class RedirectLegacyUrls
{
    public function __construct(
        private Catalog $catalog,
        private PublicSeo $seo,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            return $next($request);
        }

        $path = rtrim($request->getPathInfo(), '/');
        if ($path === '/up' || str_starts_with($path, '/up/')) {
            return $next($request);
        }

        if ($path === '/oferty-w-twojej-okolicy') {
            $target = $this->offer($request);
        } else {
            $target = $this->seo->redirectTarget($path === '' ? '/' : $path);
            if ($target !== null && ! str_contains($target, '?')) {
                $query = $request->getQueryString();
                if ($query !== null && $query !== '') {
                    $target .= '?'.$query;
                }
            }
        }

        if ($target === null && $path !== '' && $path !== $request->getPathInfo()) {
            $target = $path;
            $query = $request->getQueryString();
            $target .= $query === null ? '' : '?'.$query;
        }

        return $target === null ? $next($request) : redirect($target, 301);
    }

    private function offer(Request $request): string
    {
        $area = Area::tryFrom(strtolower((string) $request->query('aqs_db')));
        $id = (string) $request->query('rid');

        return $area !== null && $id !== '' && $this->catalog->find($area, $id) !== null
            ? route('catalog.show', [$area->value, $id], false)
            : '/doradca';
    }
}
