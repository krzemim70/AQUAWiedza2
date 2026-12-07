<?php

namespace App\Domain\Shops\Services\Models;

enum ServiceOfferState: string
{
    case Draft = 'draft';
    case PendingModeration = 'pending_moderation';
    case Published = 'published';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Szkic',
            self::PendingModeration => 'Oczekuje na moderację',
            self::Published => 'Opublikowana',
            self::Rejected => 'Odrzucona',
            self::Withdrawn => 'Wycofana',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
