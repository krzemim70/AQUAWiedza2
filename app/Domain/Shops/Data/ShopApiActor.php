<?php

namespace App\Domain\Shops\Data;

/** Kontekst wywołania operacji domenowej z tokenu API przypiętego do sklepu (bez konta osoby). */
final readonly class ShopApiActor
{
    public function __construct(
        public int $shopId,
        public int $tokenId,
        public string $tokenName,
    ) {}

    public function auditLabel(): string
    {
        return "API token #{$this->tokenId} ({$this->tokenName})";
    }
}
