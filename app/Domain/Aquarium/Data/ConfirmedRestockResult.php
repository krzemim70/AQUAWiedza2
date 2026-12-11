<?php

namespace App\Domain\Aquarium\Data;

use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;

final readonly class ConfirmedRestockResult
{
    public function __construct(
        public TankSupplyRestockProposal $proposal,
        public TankSupply $supply,
        public TankSupplyEvent $event,
        public bool $wasAlreadyConfirmed = false,
    ) {}
}
