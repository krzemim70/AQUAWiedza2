<?php

namespace App\Domain\Shops\Services\Models;

enum ServicePhotoVerificationState: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Oczekuje na zatwierdzenie',
            self::Approved => 'Zatwierdzone',
            self::Rejected => 'Odrzucone',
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
