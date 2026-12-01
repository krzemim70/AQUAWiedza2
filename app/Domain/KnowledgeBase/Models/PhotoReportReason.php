<?php

namespace App\Domain\KnowledgeBase\Models;

enum PhotoReportReason: string
{
    case WrongSpecies = 'wrong_species';
    case PoorQuality = 'poor_quality';
    case RightsViolation = 'rights_violation';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::WrongSpecies => 'Inny gatunek',
            self::PoorQuality => 'Słaba jakość',
            self::RightsViolation => 'Naruszenie praw',
            self::Other => 'Inne',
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
