<?php

namespace App\Domain\Seo\Actions;

use App\Domain\Seo\Contracts\PublicSeo;
use App\Domain\Seo\Data\SaveSeoRedirectData;
use App\Domain\Seo\Models\SeoRedirect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Zapisuje przekierowanie 301 z walidacją Open Redirect, ścieżek zastrzeżonych i wykrywaniem pętli. */
class SaveSeoRedirect
{
    private const RESERVED_EXACT = [
        '/',
        '/robots.txt',
        '/sitemap.xml',
        '/up',
        '/oferty-w-twojej-okolicy',
    ];

    private const RESERVED_PREFIXES = [
        '/admin',
        '/panel-sklepu',
        '/livewire',
    ];

    private const MAX_HOPS = 5;

    public function __construct(private PublicSeo $publicSeo) {}

    public function handle(SaveSeoRedirectData $data): SeoRedirect
    {
        Gate::forUser($data->actor)->authorize('manage-settings');

        $sourcePath = $this->normalizeSource($data->sourcePath);
        $targetPath = $this->normalizeTarget($data->targetPath);
        $reason = $data->reason === null ? null : SaveSeoEntry::cleanText($data->reason);
        if ($reason === '') {
            $reason = null;
        }
        if ($reason !== null && mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Powód nie może przekraczać 255 znaków.']);
        }

        $targetBase = PublicSeo::normalizePath(Str::before($targetPath, '?'));
        if ($sourcePath === $targetBase) {
            throw ValidationException::withMessages(['target_path' => 'Ścieżka docelowa nie może wskazywać na ścieżkę źródłową.']);
        }

        return DB::transaction(function () use ($data, $sourcePath, $targetPath, $reason): SeoRedirect {
            $redirect = $data->id !== null
                ? SeoRedirect::query()->lockForUpdate()->findOrFail($data->id)
                : null;

            $duplicate = SeoRedirect::query()
                ->where('source_path', $sourcePath)
                ->when($redirect !== null, fn ($q) => $q->where('id', '!=', $redirect->id))
                ->lockForUpdate()
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages(['source_path' => 'Przekierowanie dla tej ścieżki źródłowej już istnieje.']);
            }

            if ($data->active) {
                /** @var array<string, string> $activeMap */
                $activeMap = SeoRedirect::query()->active()->lockForUpdate()->pluck('target_path', 'source_path')->all();
                if ($redirect !== null) {
                    unset($activeMap[$redirect->source_path]);
                }
                $activeMap[$sourcePath] = $targetPath;
                $this->assertAcyclicAndBounded($activeMap);
            }

            $isNew = $redirect === null;
            $old = $redirect === null ? null : [
                'source_path' => $redirect->source_path,
                'target_path' => $redirect->target_path,
                'active' => $redirect->active,
                'reason' => $redirect->reason,
            ];

            if ($redirect === null) {
                $redirect = SeoRedirect::query()->create([
                    'source_path' => $sourcePath,
                    'target_path' => $targetPath,
                    'active' => $data->active,
                    'reason' => $reason,
                    'updated_by' => $data->actor->id,
                ]);
            } else {
                $redirect->fill([
                    'source_path' => $sourcePath,
                    'target_path' => $targetPath,
                    'active' => $data->active,
                    'reason' => $reason,
                    'updated_by' => $data->actor->id,
                ]);
                $redirect->save();
            }

            activity('seo_redirects')
                ->performedOn($redirect)
                ->causedBy($data->actor)
                ->event($isNew ? 'created' : 'updated')
                ->withProperties([
                    'old' => $old,
                    'new' => [
                        'source_path' => $redirect->source_path,
                        'target_path' => $redirect->target_path,
                        'active' => $redirect->active,
                        'reason' => $redirect->reason,
                    ],
                ])
                ->log($isNew ? 'Dodano przekierowanie 301.' : 'Zaktualizowano przekierowanie 301.');

            DB::afterCommit(fn () => $this->publicSeo->forgetRedirects());

            return $redirect->refresh();
        });
    }

    private function normalizeSource(string $raw): string
    {
        $value = $this->validateRelativePath($raw, 'source_path', allowQuery: false);
        $normalized = PublicSeo::normalizePath($value);

        if (in_array($normalized, self::RESERVED_EXACT, true)) {
            throw ValidationException::withMessages(['source_path' => 'Ta ścieżka jest zastrzeżona dla działania serwisu.']);
        }

        foreach (self::RESERVED_PREFIXES as $prefix) {
            if ($normalized === $prefix || str_starts_with($normalized, $prefix.'/')) {
                throw ValidationException::withMessages(['source_path' => 'Ścieżki paneli i techniczne są zastrzeżone.']);
            }
        }

        return $normalized;
    }

    private function normalizeTarget(string $raw): string
    {
        $value = $this->validateRelativePath($raw, 'target_path', allowQuery: true);

        if (! str_contains($value, '?')) {
            return PublicSeo::normalizePath($value);
        }

        [$pathPart, $queryPart] = explode('?', $value, 2);
        $normalizedPath = PublicSeo::normalizePath($pathPart);

        return $queryPart === '' ? $normalizedPath : $normalizedPath.'?'.$queryPart;
    }

    private function validateRelativePath(string $raw, string $field, bool $allowQuery): string
    {
        $value = trim($raw);

        if ($value === '') {
            throw ValidationException::withMessages([$field => 'Podaj ścieżkę zaczynającą się od /.']);
        }

        if (mb_strlen($value) > 255) {
            throw ValidationException::withMessages([$field => 'Ścieżka nie może przekraczać 255 znaków.']);
        }

        if (
            ! str_starts_with($value, '/')
            || str_starts_with($value, '//')
            || str_contains($value, '://')
            || str_contains($value, '\\')
            || preg_match('/\s/u', $value) === 1
            || str_contains($value, '#')
        ) {
            throw ValidationException::withMessages([$field => 'Dozwolona jest wyłącznie względna ścieżka w serwisie zaczynająca się od pojedynczego /.']);
        }

        if (! $allowQuery && str_contains($value, '?')) {
            throw ValidationException::withMessages([$field => 'Ścieżka źródłowa nie może zawierać parametrów zapytania (?).']);
        }

        return $value;
    }

    /** @param array<string, string> $activeMap */
    private function assertAcyclicAndBounded(array $activeMap): void
    {
        foreach (array_keys($activeMap) as $start) {
            $cursor = $start;
            $seen = [$start => true];
            $hops = 0;

            while (isset($activeMap[$cursor])) {
                $hops++;
                if ($hops > self::MAX_HOPS) {
                    throw ValidationException::withMessages(['target_path' => 'Łańcuch przekierowań 301 nie może przekraczać 5 skoków.']);
                }

                $next = PublicSeo::normalizePath(Str::before($activeMap[$cursor], '?'));
                if (isset($seen[$next])) {
                    throw ValidationException::withMessages(['target_path' => 'Wykryto pętlę przekierowań 301.']);
                }

                $seen[$next] = true;
                $cursor = $next;
            }
        }
    }
}
