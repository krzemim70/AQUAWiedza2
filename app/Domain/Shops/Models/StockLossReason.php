<?php

namespace App\Domain\Shops\Models;

/** Powód odpisu straty magazynowej w protokole RW. */
enum StockLossReason: string
{
    case MortalityQuarantine = 'mortality_quarantine';
    case MortalityTank = 'mortality_tank';
    case PlantDecay = 'plant_decay';
    case Expired = 'expired';
    case Damage = 'damage';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::MortalityQuarantine => 'Śnięcie w kwarantannie',
            self::MortalityTank => 'Śnięcie w zbiorniku sprzedażowym',
            self::PlantDecay => 'Utrata kondycji / gnicie roślin',
            self::Expired => 'Przeterminowanie',
            self::Damage => 'Uszkodzenie / stłuczka',
            self::Other => 'Inna przyczyna',
        };
    }
}
