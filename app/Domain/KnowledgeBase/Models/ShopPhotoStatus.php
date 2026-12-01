<?php

namespace App\Domain\KnowledgeBase\Models;

enum ShopPhotoStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Oczekuje',
            self::Approved => 'Zatwierdzone',
            self::Rejected => 'Odrzucone',
        };
    }
}
