<?php

namespace App\Domain\Shops\Data;

/** Liczniki widocznych i ukrytych opinii o sklepach. */
final readonly class ShopModerationSummary
{
    public function __construct(
        public int $visibleReviews,
        public int $hiddenReviews,
    ) {}
}
