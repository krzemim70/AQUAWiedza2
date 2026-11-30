<?php

namespace App\Domain\Campaigns\Models;

enum CampaignState: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Szkic',
            self::Published => 'Opublikowana',
            self::Ended => 'Zakończona',
        };
    }
}
