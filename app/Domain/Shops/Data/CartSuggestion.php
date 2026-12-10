<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;

/** Pojedyncza proponowana oferta do dorzucenia do koszyka z tej samej placówki. */
final readonly class CartSuggestion
{
    public function __construct(
        public PublicOffer $offer,
        public string $recordName,
        public Area $area,
        public ?string $thumbnailUrl = null,
        public bool $thumbnailIsFallback = false,
    ) {}
}
