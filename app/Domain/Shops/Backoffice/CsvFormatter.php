<?php

namespace App\Domain\Shops\Backoffice;

/**
 * Formatowanie plików CSV zgodnych z Excelem (UTF-8 z BOM, separator `;`, kwoty w zł z przecinkiem)
 * oraz ochrona przed CSV injection (wartości zaczynające się od `=`, `+`, `-`, `@` poprzedzane apostrofem).
 */
final class CsvFormatter
{
    public const UTF8_BOM = "\xEF\xBB\xBF";

    public static function zl(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', '');
    }

    /**
     * Zabezpiecza wartość tekstową przed interpretacją jako formuła w arkuszach kalkulacyjnych.
     */
    public static function guardFormula(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $first = $value[0];
        if ($first === '=' || $first === '+' || $first === '-' || $first === '@' || $first === "\t" || $first === "\r") {
            return "'".$value;
        }

        return $value;
    }

    /**
     * Koduje pojedynczy wiersz CSV ze średnikiem jako separatorem i ochroną przed CSV injection.
     * Gdy `$preserveSignedNumbers` jest true, czyste ujemne liczby całkowite/kwoty (np. `-5`, `-12,34`) pozostają bez apostrofu.
     *
     * @param  list<string>  $fields
     */
    public static function encodeRow(array $fields, bool $preserveSignedNumbers = false): string
    {
        return implode(';', array_map(static function (string $value) use ($preserveSignedNumbers): string {
            if ($value !== '') {
                $isSignedNumber = $preserveSignedNumbers && preg_match('/^-\d+(?:,\d{1,2})?$/', $value) === 1;
                if (! $isSignedNumber) {
                    $value = self::guardFormula($value);
                }
            }

            if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
                return '"'.str_replace('"', '""', $value).'"';
            }

            return $value;
        }, $fields));
    }

    /**
     * Zwraca kompletny dokument CSV w UTF-8 z BOM dla Excela.
     *
     * @param  list<string>  $headers
     * @param  iterable<list<string>>  $rows
     */
    public static function document(array $headers, iterable $rows, bool $preserveSignedNumbers = false): string
    {
        $lines = [self::encodeRow($headers, false)];
        foreach ($rows as $row) {
            $lines[] = self::encodeRow($row, $preserveSignedNumbers);
        }

        return self::UTF8_BOM.implode("\n", $lines)."\n";
    }
}
