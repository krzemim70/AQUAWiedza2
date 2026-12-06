<?php

namespace App\Domain\Shops\Services\Data;

final readonly class ServiceOfferPhotoData
{
    public function __construct(
        public string $path,
        public ?string $altText = null,
        public int $sortOrder = 0,
        public ?int $id = null,
    ) {}
}
