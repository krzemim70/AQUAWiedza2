<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Data\ImportSpeciesPhotoFromUrlData;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Pobiera zdjęcie gatunku z zewnętrznego adresu URL, sprawdza typ i rozmiar oraz zapisuje lokalnie. */
class ImportSpeciesPhotoFromUrl
{
    private const TIMEOUT_SECONDS = 10;

    private const MAX_REDIRECTS = 3;

    private const DIRECTORY = 'photos/species';

    /** @var list<string> */
    private const ALLOWED_CONTENT_TYPES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];

    public function __construct(
        private UploadSpeciesPhoto $upload,
        private Settings $settings,
    ) {}

    public function handle(ImportSpeciesPhotoFromUrlData $data): Photo
    {
        Gate::forUser($data->actor)->authorize('manage-knowledge');

        $imageUrl = trim($data->imageUrl);
        $author = self::normalize($data->author);
        $licence = self::normalize($data->licence);
        $sourceUrl = self::normalize($data->sourceUrl) ?? ($imageUrl !== '' ? $imageUrl : null);

        Validator::make([
            'image_url' => $imageUrl,
            'author' => $author,
            'licence' => $licence,
            'source_url' => $sourceUrl,
            'is_test' => $data->isTest,
        ], [
            'image_url' => ['required', 'string', 'max:512', 'url'],
            'author' => [$data->isTest ? 'nullable' : 'required', 'string', 'max:255'],
            'licence' => [$data->isTest ? 'nullable' : 'required', 'string', 'max:255'],
            'source_url' => ['nullable', 'string', 'max:512'],
            'is_test' => ['boolean'],
        ], [
            'image_url.required' => 'Podaj adres URL zdjęcia.',
            'image_url.url' => 'Podaj poprawny adres URL zdjęcia.',
            'author.required' => 'Podaj autora dla zdjęcia zweryfikowanego.',
            'licence.required' => 'Podaj licencję dla zdjęcia zweryfikowanego.',
        ])->validate();

        $rawMaxMb = $this->settings->get(SettingKey::SpeciesPhotoMaxMb);
        $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
        $maxBytes = $maxMb * 1024 * 1024;

        $response = $this->download($imageUrl);

        $contentLength = $response->header('Content-Length');
        if ($contentLength !== '' && is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
            throw ValidationException::withMessages([
                'image_url' => ['Plik jest za duży.'],
            ]);
        }

        $body = $response->body();
        if ($body === '') {
            throw ValidationException::withMessages([
                'image_url' => ['Nie udało się pobrać zdjęcia.'],
            ]);
        }

        if (strlen($body) > $maxBytes) {
            throw ValidationException::withMessages([
                'image_url' => ['Plik jest za duży.'],
            ]);
        }

        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
        if ($contentType !== '' && ! in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw ValidationException::withMessages([
                'image_url' => ['Adres nie wskazuje na obraz JPG/PNG/WebP.'],
            ]);
        }

        $imageInfo = @getimagesizefromstring($body);
        $detectedMime = is_array($imageInfo) ? ($imageInfo['mime'] ?? null) : null;
        $extension = match ($detectedMime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };

        if ($extension === null) {
            throw ValidationException::withMessages([
                'image_url' => ['Adres nie wskazuje na obraz JPG/PNG/WebP.'],
            ]);
        }

        $disk = Storage::disk('public');
        $filePath = self::DIRECTORY.'/'.Str::random(40).'.'.$extension;
        if (! $disk->put($filePath, $body)) {
            throw ValidationException::withMessages([
                'image_url' => ['Nie udało się pobrać zdjęcia.'],
            ]);
        }

        try {
            return $this->upload->handle(new UploadSpeciesPhotoData(
                actor: $data->actor,
                record: $data->record,
                filePath: $filePath,
                author: $author,
                licence: $licence,
                sourceUrl: $sourceUrl,
                isTest: $data->isTest,
            ));
        } catch (Throwable $e) {
            $disk->delete($filePath);

            throw $e;
        }
    }

    private function download(string $url): Response
    {
        $currentUrl = $url;

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $this->assertSafeUrl($currentUrl);

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(5)
                    ->withOptions(['allow_redirects' => false])
                    ->get($currentUrl);
            } catch (Throwable) {
                throw ValidationException::withMessages([
                    'image_url' => ['Nie udało się pobrać zdjęcia.'],
                ]);
            }

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $location = trim($response->header('Location'));
                if ($location === '' || $redirects === self::MAX_REDIRECTS) {
                    throw ValidationException::withMessages([
                        'image_url' => ['Nie udało się pobrać zdjęcia.'],
                    ]);
                }

                $currentUrl = self::resolveRedirectUrl($currentUrl, $location);

                continue;
            }

            if (! $response->successful()) {
                throw ValidationException::withMessages([
                    'image_url' => ['Nie udało się pobrać zdjęcia.'],
                ]);
            }

            return $response;
        }

        throw ValidationException::withMessages([
            'image_url' => ['Nie udało się pobrać zdjęcia.'],
        ]);
    }

    private function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw ValidationException::withMessages([
                'image_url' => ['Podaj poprawny adres URL zdjęcia.'],
            ]);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw ValidationException::withMessages([
                'image_url' => ['Dozwolone są wyłącznie adresy http lub https.'],
            ]);
        }

        $rawHost = (string) ($parts['host'] ?? '');
        $host = trim($rawHost, '[]');
        $normalizedHost = rtrim(strtolower($host), '.');

        if ($normalizedHost === '' || $normalizedHost === 'localhost' || str_ends_with($normalizedHost, '.localhost')) {
            throw ValidationException::withMessages([
                'image_url' => ['Adres lokalny lub prywatny jest niedozwolony.'],
            ]);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! self::isPublicIp($host)) {
                throw ValidationException::withMessages([
                    'image_url' => ['Adres lokalny lub prywatny jest niedozwolony.'],
                ]);
            }

            return;
        }

        $long = ip2long($host);
        if ($long !== false) {
            if (! self::isPublicIp(long2ip($long))) {
                throw ValidationException::withMessages([
                    'image_url' => ['Adres lokalny lub prywatny jest niedozwolony.'],
                ]);
            }

            return;
        }

        foreach ($this->resolveHostIps($normalizedHost) as $ip) {
            if (! self::isPublicIp($ip)) {
                throw ValidationException::withMessages([
                    'image_url' => ['Adres lokalny lub prywatny jest niedozwolony.'],
                ]);
            }
        }
    }

    /** @return list<string> */
    private function resolveHostIps(string $host): array
    {
        $ips = [];

        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            foreach ($ipv4 as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        // Rozpakowanie adresów IPv4 mapowanych w IPv6 (::ffff:a.b.c.d)
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")) {
            $mappedIpv4 = inet_ntop(substr($packed, 12, 4));

            return $mappedIpv4 !== false && self::isPublicIp($mappedIpv4);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Zakres CGNAT 100.64.0.0/10 (RFC 6598)
        if (strlen($packed) === 4) {
            $firstOctet = ord($packed[0]);
            $secondOctet = ord($packed[1]);
            if ($firstOctet === 100 && $secondOctet >= 64 && $secondOctet <= 127) {
                return false;
            }
        }

        return true;
    }

    private static function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (preg_match('/^https?:\/\//i', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
            return $location;
        }

        $scheme = $base['scheme'];
        $host = $base['host'];
        $port = isset($base['port']) ? ':'.$base['port'] : '';

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        $origin = $scheme.'://'.$host.$port;
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $basePath = $base['path'] ?? '/';
        $pos = strrpos($basePath, '/');
        $dir = $pos === false ? '/' : substr($basePath, 0, $pos + 1);

        return $origin.$dir.$location;
    }

    private static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
