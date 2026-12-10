<?php

namespace App\Domain\KnowledgeBase;

use RuntimeException;

/**
 * Czytnik plików CSV UTF-8 (z obsługą BOM i pól wieloliniowych).
 * Wszystkie wartości zwraca jako znormalizowane ciągi znaków (bez rzutowania na liczby).
 */
final class CsvReader
{
    /**
     * @return array{headers: list<string>, rows: list<array{row: int, data: array<string, string>}>}
     */
    public static function read(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Nie można odczytać pliku CSV: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Nie można otworzyć pliku CSV: {$path}");
        }

        try {
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $rawHeaders = fgetcsv($handle, null, ',', '"', '');
            if ($rawHeaders === false) {
                throw new RuntimeException("Plik CSV jest pusty: {$path}");
            }

            $headers = [];
            foreach ($rawHeaders as $header) {
                $clean = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header ?? ''));
                $headers[] = trim((string) $clean);
            }

            $rows = [];
            $rowNumber = 1;
            while (($raw = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $rowNumber++;

                if ($raw === [null]) {
                    continue;
                }

                $data = [];
                $hasAnyValue = false;
                foreach ($headers as $index => $header) {
                    if ($header === '') {
                        continue;
                    }
                    $value = trim(TextNormalizer::normalize((string) ($raw[$index] ?? '')));
                    if ($value !== '') {
                        $hasAnyValue = true;
                    }
                    $data[$header] = $value;
                }

                if (! $hasAnyValue) {
                    continue;
                }

                $rows[] = ['row' => $rowNumber, 'data' => $data];
            }

            return ['headers' => $headers, 'rows' => $rows];
        } finally {
            fclose($handle);
        }
    }
}
