<?php

namespace App\Domain\Shops\Webhooks;

/** Podpisywanie i weryfikacja nagłówka `X-Aikwarium-Signature` (HMAC-SHA256 z dwukluczową rotacją). */
final class WebhookSigner
{
    public static function sign(int $timestamp, string $rawBody, string $secret, ?string $previousSecret = null): string
    {
        $signedPayload = "{$timestamp}.{$rawBody}";
        $signatures = ['t='.$timestamp, 'v1='.hash_hmac('sha256', $signedPayload, $secret)];

        if ($previousSecret !== null && $previousSecret !== '') {
            $signatures[] = 'v1='.hash_hmac('sha256', $signedPayload, $previousSecret);
        }

        return implode(',', $signatures);
    }

    public static function verify(
        string $signatureHeader,
        string $rawBody,
        string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null,
    ): bool {
        $timestamp = null;
        $candidates = [];

        foreach (explode(',', $signatureHeader) as $part) {
            $piece = trim($part);
            if (str_starts_with($piece, 't=')) {
                $rawT = substr($piece, 2);
                if (ctype_digit($rawT)) {
                    $timestamp = (int) $rawT;
                }
            } elseif (str_starts_with($piece, 'v1=')) {
                $candidates[] = substr($piece, 3);
            }
        }

        if ($timestamp === null || $candidates === []) {
            return false;
        }

        $current = $now ?? time();
        if (abs($current - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);

        foreach ($candidates as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
