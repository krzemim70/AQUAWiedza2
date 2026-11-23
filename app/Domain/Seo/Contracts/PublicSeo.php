<?php

namespace App\Domain\Seo\Contracts;

use App\Domain\Seo\Data\SeoMetadata;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Seo\Models\SeoRedirect;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Publiczny odczyt nadpisań metadanych SEO i aktywnych przekierowań 301 z pamięcią podręczną. */
class PublicSeo
{
    private const ENTRIES_CACHE_KEY = 'seo.entries';

    private const REDIRECTS_CACHE_KEY = 'seo.redirects';

    private const MAX_REDIRECT_HOPS = 5;

    public function forPath(string $path): ?SeoMetadata
    {
        $normalized = self::normalizePath($path);
        $entry = $this->entries()[$normalized] ?? null;

        return $entry === null ? null : new SeoMetadata($entry['title'], $entry['description']);
    }

    public function redirectTarget(string $path): ?string
    {
        $current = self::normalizePath($path);
        $redirects = $this->redirects();

        if (! isset($redirects[$current])) {
            return null;
        }

        $visited = [$current => true];
        $target = $redirects[$current];
        $hops = 1;

        while ($hops < self::MAX_REDIRECT_HOPS) {
            $nextPath = self::normalizePath(Str::before($target, '?'));
            if (isset($visited[$nextPath]) || ! isset($redirects[$nextPath])) {
                break;
            }

            $visited[$nextPath] = true;
            $nextTarget = $redirects[$nextPath];
            if (str_contains($target, '?') && ! str_contains($nextTarget, '?')) {
                $nextTarget .= '?'.Str::after($target, '?');
            }
            $target = $nextTarget;
            $hops++;
        }

        return $target;
    }

    public function forgetEntries(): void
    {
        Cache::forget(self::ENTRIES_CACHE_KEY);
    }

    public function forgetRedirects(): void
    {
        Cache::forget(self::REDIRECTS_CACHE_KEY);
    }

    public static function normalizePath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || $trimmed === '/') {
            return '/';
        }

        $normalized = rtrim($trimmed, '/');

        return $normalized === '' ? '/' : $normalized;
    }

    /** @return array<string, array{title: string, description: string}> */
    private function entries(): array
    {
        /** @var array<string, array{title: string, description: string}> */
        return Cache::remember(self::ENTRIES_CACHE_KEY, now()->addDay(), function (): array {
            $map = [];
            foreach (SeoEntry::query()->get(['path', 'title', 'description']) as $entry) {
                $map[$entry->path] = [
                    'title' => $entry->title,
                    'description' => $entry->description,
                ];
            }

            return $map;
        });
    }

    /** @return array<string, string> */
    private function redirects(): array
    {
        /** @var array<string, string> */
        return Cache::remember(self::REDIRECTS_CACHE_KEY, now()->addDay(), function (): array {
            /** @var array<string, string> $map */
            $map = SeoRedirect::query()->active()->pluck('target_path', 'source_path')->all();

            return $map;
        });
    }
}
