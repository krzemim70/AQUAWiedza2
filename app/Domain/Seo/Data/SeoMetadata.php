<?php

namespace App\Domain\Seo\Data;

final readonly class SeoMetadata
{
    public function __construct(
        public string $title,
        public string $description,
    ) {}
}
