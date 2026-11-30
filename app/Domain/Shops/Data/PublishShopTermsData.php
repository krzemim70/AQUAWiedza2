<?php

namespace App\Domain\Shops\Data;

use Carbon\CarbonInterface;

final readonly class PublishShopTermsData
{
    public function __construct(
        public string $version,
        public string $title,
        public string $summary,
        public string $body,
        public CarbonInterface $effectiveFrom,
    ) {}
}
