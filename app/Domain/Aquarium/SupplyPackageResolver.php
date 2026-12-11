<?php

namespace App\Domain\Aquarium;

use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use Illuminate\Support\Str;

/**
 * Rozpoznaje jednostkę i wielkość opakowania produktu pielęgnacji wyłącznie z jawnych danych oferty
 * lub zweryfikowanej specyfikacji bazy wiedzy. Nigdy nie zgaduje jednostek ani wielkości.
 */
final class SupplyPackageResolver
{
    /** @return array{unit: SupplyUnit|null, package_amount: float|null} */
    public static function resolve(?StructuredSpec $spec, ?string $offerEan, string $offerVariant): array
    {
        $ean = $offerEan !== null ? trim($offerEan) : '';
        $variant = trim($offerVariant);

        if ($spec !== null && $ean !== '') {
            $byEan = self::matchSpecByEan($spec, $ean);
            if ($byEan !== null) {
                return $byEan;
            }
        }

        if ($spec !== null && $variant !== '') {
            $byLabel = self::matchSpecByVariantLabel($spec, $variant);
            if ($byLabel !== null) {
                return $byLabel;
            }
        }

        if ($variant !== '') {
            $fromVariant = self::parseExplicitVariant($variant);
            if ($fromVariant !== null) {
                return $fromVariant;
            }
        }

        if ($spec !== null && $variant === '') {
            $packages = $spec->packages();
            if (count($packages) === 1) {
                $only = $packages[0];
                $unit = SupplyUnit::tryFrom($only['unit']);
                if ($unit !== null && $only['package_amount'] > 0.0 && $only['package_amount'] <= 999999.0) {
                    return [
                        'unit' => $unit,
                        'package_amount' => round($only['package_amount'], 2),
                    ];
                }
            } elseif ($packages === []) {
                $attrAmount = $spec->attributes['package_amount'] ?? null;
                $attrUnit = $spec->attributes['unit'] ?? null;
                $unit = is_string($attrUnit) ? SupplyUnit::tryFrom($attrUnit) : null;
                if ($unit !== null && is_numeric($attrAmount) && (float) $attrAmount > 0.0 && (float) $attrAmount <= 999999.0) {
                    return [
                        'unit' => $unit,
                        'package_amount' => round((float) $attrAmount, 2),
                    ];
                }
            }
        }

        // Gdy nie znamy wielkości opakowania, możemy zwrócić samą zweryfikowaną jednostkę z bazy,
        // ale tylko gdy nie ma sprzeczności między wariantami.
        if ($spec !== null) {
            $packages = $spec->packages();
            if ($packages !== []) {
                $units = array_values(array_unique(array_map(static fn (array $p): string => $p['unit'], $packages)));
                if (count($units) === 1) {
                    $unit = SupplyUnit::tryFrom($units[0]);
                    if ($unit !== null) {
                        return ['unit' => $unit, 'package_amount' => null];
                    }
                }
            } elseif (isset($spec->attributes['unit']) && is_string($spec->attributes['unit'])) {
                $unit = SupplyUnit::tryFrom($spec->attributes['unit']);
                if ($unit !== null) {
                    return ['unit' => $unit, 'package_amount' => null];
                }
            }
        }

        return ['unit' => null, 'package_amount' => null];
    }

    /** @return array{unit: SupplyUnit, package_amount: float}|null */
    private static function matchSpecByEan(StructuredSpec $spec, string $ean): ?array
    {
        $candidates = self::eanCandidates($ean);

        foreach ($spec->packages() as $package) {
            if (in_array($package['ean'], $candidates, true)) {
                $unit = SupplyUnit::tryFrom($package['unit']);
                if ($unit !== null && $package['package_amount'] > 0.0 && $package['package_amount'] <= 999999.0) {
                    return [
                        'unit' => $unit,
                        'package_amount' => round($package['package_amount'], 2),
                    ];
                }
            }
        }

        if (
            $spec->ean !== null
            && in_array($spec->ean, $candidates, true)
            && isset($spec->attributes['package_amount'], $spec->attributes['unit'])
            && is_numeric($spec->attributes['package_amount'])
            && is_string($spec->attributes['unit'])
        ) {
            $unit = SupplyUnit::tryFrom($spec->attributes['unit']);
            $amount = (float) $spec->attributes['package_amount'];
            if ($unit !== null && $amount > 0.0 && $amount <= 999999.0) {
                return [
                    'unit' => $unit,
                    'package_amount' => round($amount, 2),
                ];
            }
        }

        return null;
    }

    /** @return array{unit: SupplyUnit, package_amount: float}|null */
    private static function matchSpecByVariantLabel(StructuredSpec $spec, string $variant): ?array
    {
        $needle = Str::lower(Str::squish($variant));
        if ($needle === '') {
            return null;
        }

        foreach ($spec->packages() as $package) {
            if (Str::lower(Str::squish($package['label'])) === $needle) {
                $unit = SupplyUnit::tryFrom($package['unit']);
                if ($unit !== null && $package['package_amount'] > 0.0 && $package['package_amount'] <= 999999.0) {
                    return [
                        'unit' => $unit,
                        'package_amount' => round($package['package_amount'], 2),
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Odczytuje wielkość i jednostkę wyłącznie z jawnego zapisu wariantu oferty (np. „250 ml”, „100 g”, „20 szt.”).
     * Nie zgaduje brakujących ani spoza słownika jednostek.
     *
     * @return array{unit: SupplyUnit, package_amount: float}|null
     */
    private static function parseExplicitVariant(string $variant): ?array
    {
        $normalized = Str::squish($variant);
        if (preg_match('/^(?:opakowanie\s+|butelka\s+|saszetka\s+|puszka\s+|wiadro\s+)?([0-9]+(?:[.,][0-9]{1,2})?)\s*(ml|g|szt\.?|krople|kropli)$/iu', $normalized, $matches) !== 1) {
            return null;
        }

        $amount = (float) str_replace(',', '.', $matches[1]);
        if ($amount <= 0.0 || $amount > 999999.0) {
            return null;
        }

        $unitToken = Str::lower(rtrim($matches[2], '.'));
        $unit = match ($unitToken) {
            'ml' => SupplyUnit::Ml,
            'g' => SupplyUnit::Gram,
            'szt' => SupplyUnit::Piece,
            'krople', 'kropli' => SupplyUnit::Drop,
            default => null,
        };

        if ($unit === null) {
            return null;
        }

        return [
            'unit' => $unit,
            'package_amount' => round($amount, 2),
        ];
    }

    /** @return list<string> */
    private static function eanCandidates(string $code): array
    {
        $candidates = [$code];
        if (preg_match('/^[0-9]{12}$/', $code) === 1) {
            $candidates[] = '0'.$code;
        } elseif (preg_match('/^0[0-9]{12}$/', $code) === 1) {
            $candidates[] = substr($code, 1);
        }

        return $candidates;
    }
}
