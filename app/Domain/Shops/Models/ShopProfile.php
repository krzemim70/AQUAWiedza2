<?php

namespace App\Domain\Shops\Models;

enum ShopProfile: string
{
    case Shop = 'shop';
    case ServiceProvider = 'service_provider';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Shop => 'Sklep',
            self::ServiceProvider => 'Usługodawca',
            self::Both => 'Sklep i usługodawca',
        };
    }

    public function supportsProducts(): bool
    {
        return $this === self::Shop || $this === self::Both;
    }

    public function supportsServices(): bool
    {
        return $this === self::ServiceProvider || $this === self::Both;
    }

    public function requiresProhibitedSpeciesDeclaration(): bool
    {
        return $this->supportsProducts();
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
