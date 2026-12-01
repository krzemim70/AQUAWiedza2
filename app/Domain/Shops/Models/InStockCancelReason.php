<?php

namespace App\Domain\Shops\Models;

use App\Domain\KnowledgeBase\Models\Area;

/** Słownik obowiązkowych powodów anulowania opłaconego zamówienia „Na stanie” przez sklep. */
enum InStockCancelReason: string
{
    case LivestockMortalityOrIllness = 'livestock_mortality_or_illness';
    case DamagedOrExpired = 'damaged_or_expired';
    case StockDiscrepancy = 'stock_discrepancy';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::LivestockMortalityOrIllness => 'Śnięcie lub choroba żywych zwierząt / roślin przed wydaniem',
            self::DamagedOrExpired => 'Uszkodzenie towaru lub przeterminowanie przy kompletacji',
            self::StockDiscrepancy => 'Brak fizyczny towaru (rozjazd stanu)',
            self::Other => 'Inna przyczyna (opis obowiązkowy)',
        };
    }

    public function recordsStockLoss(): bool
    {
        return in_array($this, [self::LivestockMortalityOrIllness, self::DamagedOrExpired], true);
    }

    public function zerosIntegrationStock(): bool
    {
        return in_array($this, [self::LivestockMortalityOrIllness, self::DamagedOrExpired, self::StockDiscrepancy], true);
    }

    public function toStockLossReason(Area $area): StockLossReason
    {
        return match ($this) {
            self::LivestockMortalityOrIllness => $area === Area::Flora ? StockLossReason::PlantDecay : StockLossReason::MortalityTank,
            self::DamagedOrExpired => StockLossReason::Damage,
            self::StockDiscrepancy, self::Other => StockLossReason::Other,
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
