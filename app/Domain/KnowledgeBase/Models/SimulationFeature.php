<?php

namespace App\Domain\KnowledgeBase\Models;

enum SimulationFeature: string
{
    case Maturation = 'maturation';
    case Growth = 'growth';
    case Population = 'population';
    case Zone = 'zone';
    case Schooling = 'schooling';

    public function label(): string
    {
        return match ($this) {
            self::Maturation => 'Dojrzewanie zbiornika',
            self::Growth => 'Wysokość rośliny',
            self::Population => 'Liczebność',
            self::Zone => 'Strefa',
            self::Schooling => 'Stadność',
        };
    }

    public function unit(): ?string
    {
        return match ($this) {
            self::Growth => 'cm',
            self::Population => 'szt.',
            default => null,
        };
    }

    public function allows(?Area $area): bool
    {
        return match ($this) {
            self::Maturation => $area === null,
            self::Growth => $area === Area::Flora,
            self::Population, self::Schooling => $area === Area::Fauna,
            self::Zone => $area === Area::Fauna || $area === Area::Flora,
        };
    }
}
