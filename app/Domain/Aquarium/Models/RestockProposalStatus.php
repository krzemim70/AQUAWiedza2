<?php

namespace App\Domain\Aquarium\Models;

enum RestockProposalStatus: string
{
    case Pending = 'pending';
    case Applied = 'applied';
    case Confirmed = 'confirmed';
    case Dismissed = 'dismissed';
}
