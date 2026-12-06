<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Data\ParsedDeliveryCsvRow;
use App\Domain\Shops\OfferImport\ImportRow;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Czytnik i walidator plików CSV dostaw PZ (obsługa UTF-8 z/bez BOM oraz Windows-1250 z Excela).
 */
final class DeliveryCsv
{
    public const HEADERS = [
        'kod_ean',
        'id_katalogu',
        'nazwa',
        'wariant',
        'ilosc',
        'cena_zakupu_netto',
        'cena_zakupu_brutto',
        'vat',
        'cena_detaliczna_brutto',
        'data_waznosci',
        'kwarantanna',
        'nr_partii',
        'dokument_pochodzenia',
    ];

    public static function template(): string
    {
        return implode(';', [
            'kod_ean',
            'id_katalogu',
            'nazwa',
            'wariant',
            'ilosc',
            'cena_zakupu_netto',
            'vat',
            'cena_detaliczna_brutto',
            'data_waznosci',
            'kwarantanna',
            'nr_partii',
            'dokument_pochodzenia',
        ])."\n"
            .";FN0001;Neon Innesa;M;30;3,20;8;7,50;;tak;IMP-2026-06;PLW/2026/104\n"
            ."5901234567893;CH0047;Pokarm płatkowy;;12;14,50;5;24,90;2027-03-31;nie;LOT-88;\n";
    }

    /**
     * @return array{
     *     encoding: string,
     *     separator: string,
     *     rows: list<ParsedDeliveryCsvRow>,
     *     errors: array<int, list<string>>,
     * }
     */
    public function parse(string $bytes, int $maxBytes, int $maxRows, int $maxQty, int $maxPriceGrosze): array
    {
        if (strlen($bytes) > $maxBytes) {
            throw new InvalidArgumentException("Plik może mieć najwyżej {$maxBytes} bajtów.");
        }

        $encoding = 'UTF-8';
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        } elseif (! mb_check_encoding($bytes, 'UTF-8')) {
            $encoding = 'Windows-1250';
            $converted = preg_match('/[\x81\x83\x88\x90\x98]/', $bytes) ? false : iconv($encoding, 'UTF-8', $bytes);
            if ($converted === false) {
                throw new InvalidArgumentException('Zapisz plik jako CSV w kodowaniu UTF-8 lub Windows-1250.');
            }
            $bytes = $converted;
        }

        if (! mb_check_encoding($bytes, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{FFFD}]/u', $bytes)) {
            throw new InvalidArgumentException('Zapisz plik jako CSV w kodowaniu UTF-8 lub Windows-1250.');
        }

        $bytes = str_replace(["\r\n", "\r"], "\n", $bytes);
        $header = strstr($bytes, "\n", true);
        $header = $header === false ? $bytes : $header;
        if (trim($header) === '') {
            throw new InvalidArgumentException('Brak nagłówka CSV.');
        }

        $separator = null;
        $columns = null;
        foreach ([';', ','] as $candidate) {
            $pattern = $this->recordPattern($candidate);
            if (preg_match($pattern, $header) !== 1) {
                continue;
            }
            $parsedCols = array_map(static fn (string $c): string => Str::lower(trim($c)), str_getcsv($header, $candidate, '"', ''));
            $hasRequired = ! array_diff(['ilosc', 'cena_zakupu_netto'], $parsedCols);
            $hasIdentifier = array_intersect(['kod_ean', 'id_katalogu', 'nazwa'], $parsedCols) !== [];
            $allKnown = array_diff($parsedCols, self::HEADERS) === [];
            $unique = count($parsedCols) === count(array_unique($parsedCols));

            if ($hasRequired && $hasIdentifier && $allKnown && $unique) {
                $separator = $candidate;
                $columns = $parsedCols;
                break;
            }
        }

        if ($separator === null || $columns === null) {
            throw new InvalidArgumentException(
                'Nagłówek CSV dostawy musi zawierać kolumny ilosc, cena_zakupu_netto oraz co najmniej jedną z kolumn: kod_ean, id_katalogu, nazwa (bez powtórzeń i nieznanych kolumn).',
            );
        }

        $rawRows = $this->readRawRows($bytes, strlen($header) + 1, $separator, $columns, $maxRows);

        $rows = [];
        $errors = [];

        foreach ($rawRows as $line => $fields) {
            if ($fields === null) {
                $errors[$line] = ['Sprawdź liczbę kolumn i cudzysłowy w wierszu.'];

                continue;
            }

            $lineErrors = [];

            $ean = self::nullableTrim($fields['kod_ean'] ?? null);
            if ($ean !== null && preg_match('/^[0-9]{8,14}$/', $ean) !== 1) {
                $lineErrors[] = 'Kod EAN musi składać się z 8 do 14 cyfr.';
            }

            $catalogId = self::nullableTrim($fields['id_katalogu'] ?? null);
            $name = self::nullableTrim($fields['nazwa'] ?? null);
            if ($name !== null && mb_strlen($name) > 255) {
                $lineErrors[] = 'Nazwa pozycji może mieć najwyżej 255 znaków.';
            }

            if ($ean === null && $catalogId === null && $name === null) {
                $lineErrors[] = 'Podaj kod_ean, id_katalogu albo nazwę pozycji.';
            }

            $variant = Str::squish($fields['wariant'] ?? '');
            if (mb_strlen($variant) > 120 || mb_strlen(ImportRow::variantKey($variant)) > 120) {
                $lineErrors[] = 'Wariant może mieć najwyżej 120 znaków.';
            }

            $qtyRaw = trim($fields['ilosc'] ?? '');
            $qtyTrimmed = ltrim($qtyRaw, '0');
            $qty = ($qtyRaw !== '' && ctype_digit($qtyRaw) && strlen($qtyTrimmed) <= 7) ? (int) $qtyRaw : null;
            if ($qty === null || $qty < 1 || $qty > $maxQty) {
                $lineErrors[] = "Podaj całkowitą ilość w zakresie 1-{$maxQty}.";
            }

            $netPrice = ImportRow::price($fields['cena_zakupu_netto'] ?? '');
            if ($netPrice === null || $netPrice < 0 || $netPrice > $maxPriceGrosze) {
                $lineErrors[] = sprintf('Podaj cenę zakupu netto w zakresie 0,00-%.2f zł.', $maxPriceGrosze / 100);
            }

            $grossRaw = trim($fields['cena_zakupu_brutto'] ?? '');
            $grossPrice = null;
            if ($grossRaw !== '') {
                $grossPrice = ImportRow::price($grossRaw);
                if ($grossPrice === null || $grossPrice < 0 || $grossPrice > $maxPriceGrosze) {
                    $lineErrors[] = sprintf('Podaj cenę zakupu brutto w zakresie 0,00-%.2f zł.', $maxPriceGrosze / 100);
                }
            }

            $vatRaw = trim($fields['vat'] ?? '');
            $vatRate = null;
            if ($vatRaw !== '') {
                $vatRate = VatCalculator::parseRate($vatRaw);
                if ($vatRate === null) {
                    $lineErrors[] = 'W kolumnie vat wpisz jedną ze stawek: 23, 8, 5 albo zw.';
                }
            }

            $retailRaw = trim($fields['cena_detaliczna_brutto'] ?? '');
            $retailPrice = null;
            if ($retailRaw !== '') {
                $retailPrice = ImportRow::price($retailRaw);
                if ($retailPrice === null || $retailPrice < 1 || $retailPrice > $maxPriceGrosze) {
                    $lineErrors[] = sprintf('Podaj cenę detaliczną brutto w zakresie 0,01-%.2f zł.', $maxPriceGrosze / 100);
                }
            }

            $expiresRaw = trim($fields['data_waznosci'] ?? '');
            $expiresAt = null;
            if ($expiresRaw !== '') {
                $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $expiresRaw);
                if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $expiresRaw || $expiresRaw < '2000-01-01' || $expiresRaw > '2100-12-31') {
                    $lineErrors[] = 'Podaj datę ważności w formacie RRRR-MM-DD.';
                } else {
                    $expiresAt = $expiresRaw;
                }
            }

            $quarantineRaw = Str::lower(trim($fields['kwarantanna'] ?? ''));
            $toQuarantine = match ($quarantineRaw) {
                '', 'nie', 'n', '0', 'false', 'no' => false,
                'tak', 't', '1', 'true', 'yes' => true,
                default => null,
            };
            if ($toQuarantine === null) {
                $lineErrors[] = 'W kolumnie kwarantanna wpisz tak albo nie.';
            }

            $batchCode = self::nullableTrim($fields['nr_partii'] ?? null);
            if ($batchCode !== null && mb_strlen($batchCode) > 64) {
                $lineErrors[] = 'Numer partii może mieć najwyżej 64 znaki.';
            }

            $originDocRef = self::nullableTrim($fields['dokument_pochodzenia'] ?? null);
            if ($originDocRef !== null && mb_strlen($originDocRef) > 120) {
                $lineErrors[] = 'Numer dokumentu pochodzenia (CITES/PLW) może mieć najwyżej 120 znaków.';
            }

            if ($lineErrors !== []) {
                $errors[$line] = $lineErrors;

                continue;
            }

            $rows[] = new ParsedDeliveryCsvRow(
                line: $line,
                ean: $ean,
                catalogId: $catalogId,
                name: $name,
                variant: $variant,
                qty: (int) $qty,
                unitCostNetGrosze: (int) $netPrice,
                unitCostGrossGrosze: $grossPrice,
                vatRate: $vatRate,
                retailPriceGrosze: $retailPrice,
                expiresAt: $expiresAt,
                toQuarantine: (bool) $toQuarantine,
                batchCode: $batchCode,
                originDocRef: $originDocRef,
            );
        }

        return [
            'encoding' => $encoding,
            'separator' => $separator,
            'rows' => $rows,
            'errors' => $errors,
        ];
    }

    /**
     * @param  list<string>  $columns
     * @return array<int, array<string, string>|null>
     */
    private function readRawRows(string $bytes, int $offset, string $separator, array $columns, int $maxRows): array
    {
        $line = 2;
        $rows = [];
        $size = strlen($bytes);
        $pattern = $this->recordPattern($separator);

        while ($offset < $size) {
            $valid = preg_match($pattern, $bytes, $match, offset: $offset) === 1;
            if ($valid) {
                $raw = $match[0];
            } else {
                $lineBreak = strpos($bytes, "\n", $offset);
                $raw = substr($bytes, $offset, ($lineBreak === false ? $size : $lineBreak + 1) - $offset);
            }

            $offset += strlen($raw);
            $number = $line;
            $line += substr_count($raw, "\n");

            if (trim($raw) === '') {
                continue;
            }

            if (count($rows) >= $maxRows) {
                throw new InvalidArgumentException("Plik może zawierać najwyżej {$maxRows} wierszy danych.");
            }

            $values = $valid ? str_getcsv(rtrim($raw, "\n"), $separator, '"', '') : [];
            $rows[$number] = count($values) === count($columns)
                ? array_combine($columns, array_map(trim(...), $values))
                : null;
        }

        if ($rows === []) {
            throw new InvalidArgumentException('Plik CSV nie zawiera wierszy danych.');
        }

        return $rows;
    }

    private function recordPattern(string $separator): string
    {
        $field = '(?:"(?:[^"]++|"")*+"|[^"'.$separator.'\n]*+)';
        $additionalColumns = count(self::HEADERS) - 1;

        return '/\G'.$field.'(?:'.$separator.$field.'){0,'.$additionalColumns.'}+(?:\n|\z)/A';
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
