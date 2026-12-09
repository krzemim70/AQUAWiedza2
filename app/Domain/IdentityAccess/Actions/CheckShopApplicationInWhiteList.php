<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\IdentityAccess\Nip;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Sprawdzenie podmiotu z wniosku sklepu w publicznym Wykazie podatników VAT MF (Biała lista). */
class CheckShopApplicationInWhiteList
{
    public function handle(ShopApplication $application, ?User $actor = null): ShopApplication
    {
        if ($actor !== null) {
            Gate::forUser($actor)->authorize('manage-users');
        }

        $rawUrl = config('services.mf_white_list.url', '');
        $baseUrl = is_string($rawUrl) ? trim($rawUrl) : '';
        if ($baseUrl === '') {
            return $application;
        }

        $rawTimeout = config('services.mf_white_list.timeout', 10);
        $timeout = is_numeric($rawTimeout) ? max(1, (int) $rawTimeout) : 10;

        $rawTimezone = config('app.display_timezone', 'Europe/Warsaw');
        $timezone = is_string($rawTimezone) && $rawTimezone !== '' ? $rawTimezone : 'Europe/Warsaw';

        $nip = Nip::normalize($application->nip);
        $date = now()->timezone($timezone)->format('Y-m-d');
        $endpoint = rtrim($baseUrl, '/').'/api/search/nip/'.$nip;

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->get($endpoint, ['date' => $date]);
        } catch (Throwable $e) {
            return $this->persist($application, ShopApplication::REGISTRY_ERROR, [
                'code' => 'connection_error',
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Brak odpowiedzi z API Białej listy VAT.',
            ], $actor);
        }

        if (! $response->successful()) {
            $payload = $response->json();
            $payload = is_array($payload) ? $payload : [];

            return $this->persist($application, ShopApplication::REGISTRY_ERROR, [
                'code' => self::nonEmptyString($payload['code'] ?? null) ?? 'HTTP_'.$response->status(),
                'message' => self::nonEmptyString($payload['message'] ?? null) ?? 'API Białej listy VAT zwróciło błąd HTTP '.$response->status().'.',
            ], $actor);
        }

        $payload = $response->json();
        if (! is_array($payload) || ! array_key_exists('result', $payload) || ! is_array($payload['result'])) {
            return $this->persist($application, ShopApplication::REGISTRY_ERROR, [
                'code' => 'invalid_response',
                'message' => 'Nieprawidłowa odpowiedź z API Białej listy VAT.',
            ], $actor);
        }

        $result = $payload['result'];
        $requestId = self::nonEmptyString($result['requestId'] ?? null);
        $subject = $result['subject'] ?? null;

        if (! is_array($subject)) {
            return $this->persist($application, ShopApplication::REGISTRY_NOT_FOUND, [
                'name' => null,
                'statusVat' => null,
                'regon' => null,
                'krs' => null,
                'address' => null,
                'accountNumbers' => [],
                'requestId' => $requestId,
            ], $actor);
        }

        $name = self::nonEmptyString($subject['name'] ?? null);
        $statusVat = self::nonEmptyString($subject['statusVat'] ?? null);
        $address = self::nonEmptyString($subject['workingAddress'] ?? null)
            ?? self::nonEmptyString($subject['residenceAddress'] ?? null);

        $accountNumbers = [];
        if (is_array($subject['accountNumbers'] ?? null)) {
            foreach ($subject['accountNumbers'] as $accountNumber) {
                $clean = self::nonEmptyString($accountNumber);
                if ($clean !== null) {
                    $accountNumbers[] = $clean;
                }
            }
        }

        $data = [
            'name' => $name,
            'statusVat' => $statusVat,
            'regon' => self::nonEmptyString($subject['regon'] ?? null),
            'krs' => self::nonEmptyString($subject['krs'] ?? null),
            'address' => $address,
            'accountNumbers' => $accountNumbers,
            'requestId' => $requestId,
        ];

        $vatLower = $statusVat !== null ? mb_strtolower($statusVat, 'UTF-8') : '';
        if (! in_array($vatLower, ['czynny', 'zwolniony'], true)) {
            $status = ShopApplication::REGISTRY_INACTIVE;
        } elseif (self::namesMatch($application->company_name, $name)) {
            $status = ShopApplication::REGISTRY_MATCH;
        } else {
            $status = ShopApplication::REGISTRY_MISMATCH;
        }

        return $this->persist($application, $status, $data, $actor);
    }

    public static function namesMatch(string $applicationName, ?string $registryName): bool
    {
        if ($registryName === null) {
            return false;
        }

        $left = self::normalizeCompanyName($applicationName);
        $right = self::normalizeCompanyName($registryName);

        if ($left === '' || $right === '') {
            return false;
        }

        return str_contains($left, $right) || str_contains($right, $left);
    }

    public static function normalizeCompanyName(string $name): string
    {
        $value = mb_strtolower($name, 'UTF-8');
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '';
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $forms = [
            'spółka z ograniczoną odpowiedzialnością',
            'spolka z ograniczona odpowiedzialnoscia',
            'spółka komandytowa',
            'spolka komandytowa',
            'spółka akcyjna',
            'spolka akcyjna',
            'spółka cywilna',
            'spolka cywilna',
            'spółka jawna',
            'spolka jawna',
            'sp z o o',
            'sp z oo',
            'sp zoo',
            'sp j',
            'sp k',
            's a',
            'sa',
            's c',
            'sc',
        ];

        $pattern = '/(?<![\p{L}\p{N}])(?:'.implode('|', array_map(
            static fn (string $form): string => preg_quote($form, '/'),
            $forms,
        )).')(?![\p{L}\p{N}])/u';

        $value = preg_replace($pattern, ' ', $value) ?? '';

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
    }

    /** @param array<string, mixed> $data */
    private function persist(ShopApplication $application, string $status, array $data, ?User $actor): ShopApplication
    {
        $application->forceFill([
            'registry_status' => $status,
            'registry_data' => $data,
            'registry_checked_at' => now(),
        ])->save();

        $activity = activity('shop_applications')
            ->performedOn($application)
            ->event('registry_checked')
            ->withProperties(array_filter([
                'nip' => $application->nip,
                'status' => $status,
                'request_id' => $data['requestId'] ?? null,
                'error_code' => $data['code'] ?? null,
            ], static fn (mixed $value): bool => $value !== null));

        if ($actor !== null) {
            $activity->causedBy($actor);
        }

        $activity->log('Sprawdzono zgłoszenie sklepu w Białej liście VAT.');

        return $application;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
