<?php

namespace App\Domain\Shops\Models;

/** Grupa stawki VAT pozycji w kartotece sklepu. */
enum VatRate: string
{
    case Rate23 = '23';
    case Rate8 = '8';
    case Rate5 = '5';
    case Exempt = 'zw';

    public function label(): string
    {
        return match ($this) {
            self::Rate23 => '23%',
            self::Rate8 => '8%',
            self::Rate5 => '5%',
            self::Exempt => 'zw',
        };
    }

    public function percent(): ?int
    {
        return match ($this) {
            self::Rate23 => 23,
            self::Rate8 => 8,
            self::Rate5 => 5,
            self::Exempt => null,
        };
    }
}
