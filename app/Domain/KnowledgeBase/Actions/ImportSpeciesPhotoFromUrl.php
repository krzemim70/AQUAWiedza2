<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Data\ImportSpeciesPhotoFromUrlData;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psr\Http\Message\UriInterface;
use Throwable;

/** Pobiera zdjęcie gatunku z zewnętrznego adresu URL, sprawdza typ i rozmiar oraz zapisuje lokalnie. */
class ImportSpeciesPhotoFromUrl
{
    private const TIMEOUT_SECONDS = 10;

    private const MAX_REDIRECTS = 3;

    private const DIRECTORY = 'photos/species';

    public function __construct(
        private UploadSpeciesPhoto $upload,
        private Settings $settings,
    ) {}

    public function handle(ImportSpeciesPhotoFromUrlData $data): Photo
    {
        if ($data->shopSubmission !== null) {
            Gate::forUser($data->actor)->authorize('submitByShop', [Photo::class, $data->shopSubmission->shopId]);
        } else {
            Gate::forUser($data->actor)->authorize('create', Photo::class);
        }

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
            'image_url' => ['required', 'string', 'max:512', 'url:http,https'],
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

        try {
            $response = $this->download($imageUrl, $maxBytes);
        } catch (MalformedUriException) {
            throw ValidationException::withMessages([
                'image_url' => ['Podaj poprawny adres URL zdjęcia.'],
            ]);
        }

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

        /** @var list<string> $allowedMimes */
        $allowedMimes = $this->settings->get(SettingKey::SpeciesPhotoAllowedMimes);
        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
        $normalizedContentType = $contentType === 'image/jpg' ? 'image/jpeg' : $contentType;
        if ($normalizedContentType !== '' && ! in_array($normalizedContentType, $allowedMimes, true)) {
            throw ValidationException::withMessages([
                'image_url' => ['Adres nie wskazuje na obraz JPG/PNG/WebP.'],
            ]);
        }

        $imageInfo = @getimagesizefromstring($body);
        $detectedMime = is_array($imageInfo) ? strtolower($imageInfo['mime']) : null;
        if ($detectedMime === 'image/jpg') {
            $detectedMime = 'image/jpeg';
        }
        $extension = null;
        if ($detectedMime !== null && in_array($detectedMime, $allowedMimes, true)) {
            $extension = match ($detectedMime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                'image/avif' => 'avif',
                default => null,
            };
        }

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
                shopSubmission: $data->shopSubmission,
            ));
        } catch (Throwable $e) {
            $disk->delete($filePath);

            throw $e;
        }
    }

    private function download(string $url, int $maxBytes): Response
    {
        $uri = new Uri($url);

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $ip = $this->publicAddress($uri);
            $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            $tooLarge = false;

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(5)
                    ->setHandler(new CurlHandler)
                    ->withOptions([
                        'allow_redirects' => false,
                        'proxy' => '',
                        'decode_content' => false,
                        // Połączenie używa sprawdzonego IP, a TLS nadal sprawdza nazwę z URL.
                        'curl' => [CURLOPT_CONNECT_TO => ['::'.$address.':']],
                        'progress' => static function (int $total, int $received) use ($maxBytes, &$tooLarge): bool {
                            return $tooLarge = max($total, $received) > $maxBytes;
                        },
                    ])
                    ->get((string) $uri);
            } catch (Throwable) {
                throw ValidationException::withMessages([
                    'image_url' => [$tooLarge ? 'Plik jest za duży.' : 'Nie udało się pobrać zdjęcia.'],
                ]);
            }

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $location = trim($response->header('Location'));
                if ($location === '' || $redirects === self::MAX_REDIRECTS) {
                    throw ValidationException::withMessages([
                        'image_url' => ['Nie udało się pobrać zdjęcia.'],
                    ]);
                }

                $uri = UriResolver::resolve($uri, new Uri($location));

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

    private function publicAddress(UriInterface $uri): string
    {
        if ($uri->getUserInfo() !== '') {
            throw ValidationException::withMessages([
                'image_url' => ['Podaj poprawny adres URL zdjęcia.'],
            ]);
        }

        if (! in_array($uri->getScheme(), ['http', 'https'], true)) {
            throw ValidationException::withMessages([
                'image_url' => ['Dozwolone są wyłącznie adresy http lub https.'],
            ]);
        }

        $host = rtrim(trim($uri->getHost(), '[]'), '.');

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw ValidationException::withMessages([
                'image_url' => ['Adres lokalny lub prywatny jest niedozwolony.'],
            ]);
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : $this->resolveHostIps($host);

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw ValidationException::withMessages([
                    'image_url' => ['Adres lokalny lub prywatny jest niedozwolony.'],
                ]);
            }
        }

        return $ips[0] ?? throw ValidationException::withMessages([
            'image_url' => ['Nie udało się pobrać zdjęcia.'],
        ]);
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

        // Dopuszczamy adresy unicast, z pominięciem m.in. prefiksów translacji IPv6.
        $firstOctet = ord($packed[0]);
        $isUnicast = strlen($packed) === 4 ? $firstOctet < 224 : ($firstOctet & 0xE0) === 0x20;

        return $isUnicast && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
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
