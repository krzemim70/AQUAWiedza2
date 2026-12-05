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

    /**
     * Wylicza dokładne sumy brutto, netto i podatku VAT w groszach w podziale na stawki PTU (`23%`, `8%`, `5%`, `zw`).
     *
     * @param  iterable<array{vat_rate: VatRate, gross_grosze: int}>  $lines
     * @return array<int|string, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>
     */
    public static function summarizePtu(iterable $lines): array
    {
        $grossByRate = [];
        foreach ($lines as $line) {
            $rate = $line['vat_rate'];
            $grossByRate[$rate->value] = ($grossByRate[$rate->value] ?? 0) + $line['gross_grosze'];
        }

        $summary = [];
        foreach ([VatRate::Rate23, VatRate::Rate8, VatRate::Rate5, VatRate::Exempt] as $rate) {
            if (! array_key_exists($rate->value, $grossByRate)) {
                continue;
            }

            $gross = $grossByRate[$rate->value];
            $net = self::netFromGross($gross, $rate);
            $summary[$rate->value] = [
                'rate' => $rate->value,
                'label' => $rate->label(),
                'gross_grosze' => $gross,
                'net_grosze' => $net,
                'vat_grosze' => $gross - $net,
            ];
        }

        return $summary;
    }
}
