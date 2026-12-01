<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Models\VatRate;

/** Przeliczenia netto/brutto w całkowitych groszach dla grup stawek VAT sklepu. */
final class VatCalculator
{
    public static function grossFromNet(int $netGrosze, VatRate $rate): int
    {
        $percent = $rate->percent();
        if ($percent === null || $percent === 0) {
            return $netGrosze;
        }

        return (int) round($netGrosze * (100 + $percent) / 100);
    }

    public static function netFromGross(int $grossGrosze, VatRate $rate): int
    {
        $percent = $rate->percent();
        if ($percent === null || $percent === 0) {
            return $grossGrosze;
        }

        return (int) round($grossGrosze * 100 / (100 + $percent));
    }

    public static function parseRate(string $raw): ?VatRate
    {
        $normalized = strtolower(trim(str_replace('%', '', $raw)));

        return match ($normalized) {
            '23' => VatRate::Rate23,
            '8' => VatRate::Rate8,
            '5' => VatRate::Rate5,
            'zw' => VatRate::Exempt,
            default => null,
        };
    }
}
