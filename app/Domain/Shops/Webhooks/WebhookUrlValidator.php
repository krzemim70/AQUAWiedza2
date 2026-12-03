<?php

namespace App\Domain\Shops\Webhooks;

use Illuminate\Validation\ValidationException;

/**
 * Walidacja adresu URL wychodzącego webhooka wraz z ochroną przed SSRF:
 * - wyłącznie `https://` na porcie `443` (wyjątek `http://` tylko w środowiskach `local`/`testing`),
 * - zakaz adresów prywatnych, pętli zwrotnej, link-local, CGNAT oraz metadanych chmurowych na IP i wynikach DNS A/AAAA.
 */
class WebhookUrlValidator
{
    /** @var list<array{string, int}> */
    private const BLOCKED_IPV4_CIDRS = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ];

    /** @var list<array{string, int}> */
    private const BLOCKED_IPV6_CIDRS = [
        ['::', 128],
        ['::1', 128],
        ['fc00::', 7],
        ['fe80::', 10],
        ['ff00::', 8],
        ['2001:db8::', 32],
    ];

    public function __construct(private ?WebhookDnsResolver $dns = null) {}

    /**
     * Sprawdza poprawność URL i zwraca powód odrzucenia albo `null`, gdy adres jest bezpieczny.
     */
    public function failureReason(string $url, ?bool $allowHttp = null): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '' || mb_strlen($trimmed) > 512) {
            return 'Podaj poprawny adres URL webhooka (maksymalnie 512 znaków).';
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return 'Adres URL webhooka ma nieprawidłowy format.';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $httpAllowed = $allowHttp ?? app()->environment('local', 'testing');

        if ($scheme !== 'https' && ! ($httpAllowed && $scheme === 'http')) {
            return 'Adres webhooka musi używać bezpiecznego protokołu HTTPS.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Adres webhooka nie może zawierać poświadczeń w URL.';
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return 'Adres webhooka musi zawierać poprawną nazwę hosta.';
        }

        $port = $parts['port'] ?? null;
        if ($scheme === 'https' && $port !== null && $port !== 443) {
            return 'Adres webhooka HTTPS musi korzystać ze standardowego portu 443.';
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'Adres webhooka nie może wskazywać na host lokalny ani wewnętrzny.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::isBlockedIp($host)) {
                return 'Adres webhooka nie może wskazywać na prywatny lub lokalny adres IP.';
            }

            return null;
        }

        $ips = ($this->dns ?? app(WebhookDnsResolver::class))->resolve($host);
        if ($ips === []) {
            return 'Nie udało się rozwiązać nazwy hosta webhooka w DNS.';
        }

        foreach ($ips as $ip) {
            if (self::isBlockedIp($ip)) {
                return 'Nazwa hosta webhooka rozwiązuje się na niedozwolony prywatny lub lokalny adres IP.';
            }
        }

        return null;
    }

    public function assertValid(string $url, ?bool $allowHttp = null): void
    {
        $reason = $this->failureReason($url, $allowHttp);
        if ($reason !== null) {
            throw ValidationException::withMessages(['url' => $reason]);
        }
    }

    public static function isBlockedIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 4) {
            return self::matchesAnyCidr($packed, self::BLOCKED_IPV4_CIDRS);
        }

        if (strlen($packed) === 16) {
            // IPv4-mapped IPv6 (::ffff:0:0/96)
            if (substr($packed, 0, 12) === str_repeat("\x00", 10)."\xff\xff") {
                return self::matchesAnyCidr(substr($packed, 12, 4), self::BLOCKED_IPV4_CIDRS);
            }

            return self::matchesAnyCidr($packed, self::BLOCKED_IPV6_CIDRS);
        }

        return true;
    }

    /**
     * @param  list<array{string, int}>  $cidrs
     */
    private static function matchesAnyCidr(string $packedIp, array $cidrs): bool
    {
        $ipLen = strlen($packedIp);

        foreach ($cidrs as [$network, $prefix]) {
            $packedNet = @inet_pton($network);
            if ($packedNet === false || strlen($packedNet) !== $ipLen) {
                continue;
            }

            if (self::inCidr($packedIp, $packedNet, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function inCidr(string $packedIp, string $packedNet, int $prefix): bool
    {
        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNet, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNet[$fullBytes]) & $mask);
    }
}
