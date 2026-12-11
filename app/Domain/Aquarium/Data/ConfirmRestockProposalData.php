<?php

namespace App\Domain\Aquarium\Data;

final readonly class ConfirmRestockProposalData
{
    public function __construct(
        public ?int $tankId = null,
        public ?string $catalogId = null,
        public ?string $unit = null,
        public ?string $packageAmount = null,
        public ?int $purchasedQty = null,
    ) {}
}
