<?php

namespace App\Domain\Shops\Services\Data;

/** Publicznie widoczne, zatwierdzone zdjęcie oferty usługi. */
final readonly class PublicServicePhoto
{
    public function __construct(
        public int $id,
        public string $url,
        public string $altText,
        public int $sortOrder,
    ) {}
}
