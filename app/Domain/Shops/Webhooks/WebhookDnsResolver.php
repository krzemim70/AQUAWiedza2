<?php

namespace App\Domain\Shops\Webhooks;

/** Rozwiązywanie adresów IP (A/AAAA) dla walidacji SSRF wychodzących webhooków. */
interface WebhookDnsResolver
{
    /**
     * @return list<string> lista adresów IPv4/IPv6 dla podanej nazwy hosta
     */
    public function resolve(string $host): array;
}
