<?php

namespace App\Domain\Advisor\Engine;

use App\Domain\Advisor\Engine\WaterHints\DescriptionRange;
use App\Domain\Advisor\Engine\WaterHints\Range;

/**
 * Czysty silnik doboru podobnych rekordów w ramach tego samego obszaru (5 obszarów).
 * Działa wyłącznie na danych bazy wiedzy z dowodem Evidence; brak danych albo sprzeczność tabela-opis powoduje pominięcie.
 */
final class SimilarRecords
{
    /**
     * @param  list<CatalogRecord>  $candidates
     * @return list<RecommendedRecord>
     */
    public function find(CatalogRecord $target, array $candidates, int $limit = 4, ?int $batch = null): array
    {
        if ($limit <= 0) {
            return [];
        }

        $matches = match ($target->area) {
            CatalogArea::Fauna => $this->forFauna($target, $candidates, $batch),
            CatalogArea::Flora => $this->forFlora($target, $candidates, $batch),
            CatalogArea::Equipment => $this->forEquipment($target, $candidates, $batch),
            CatalogArea::Care => $this->forCare($target, $candidates, $batch),
            CatalogArea::Decorations => $this->forDecorations($target, $candidates, $batch),
        };

        usort($matches, static fn (RecommendedRecord $a, RecommendedRecord $b): int => [$b->score, $a->id] <=> [$a->score, $b->id]);

        return array_slice($matches, 0, $limit);
    }

    /**
     * @param  list<CatalogRecord>  $candidates
     * @return list<RecommendedRecord>
     */
    private function forFauna(CatalogRecord $target, array $candidates, ?int $batch): array
    {
        $type = $target->raw('Typ');
        $temp = TemperatureBand::fromLabel($target->raw('Temperatura'));
        $ph = self::parsePh($target);
        if (
            $type === ''
            || $temp === null
            || $ph === null
            || self::hasTemperatureMismatch($target, $temp)
            || self::hasPhMismatch($target, $ph)
        ) {
            return [];
        }

        $targetSizes = self::parseTankSizes($target);
        $targetTypes = $target->tokens('TypAkwarium');
        $targetZone = $target->raw('Strefa');
        $targetTemperament = $target->raw('Temperament');
        $targetSize = $target->raw('Wielkość');
        $targetRegion = $target->raw('Region');

        $out = [];
        foreach ($candidates as $candidate) {
            if ($candidate->area !== CatalogArea::Fauna || $candidate->id === $target->id) {
                continue;
            }
            if ($candidate->raw('Typ') !== $type) {
                continue;
            }

            $candTemp = TemperatureBand::fromLabel($candidate->raw('Temperatura'));
            if ($candTemp !== $temp || self::hasTemperatureMismatch($candidate, $candTemp)) {
                continue;
            }

            $candPh = self::parsePh($candidate);
            if ($candPh === null || self::hasPhMismatch($candidate, $candPh)) {
                continue;
            }

            $sharedPh = self::intersectPh($ph, $candPh);
            if ($sharedPh === []) {
                continue;
            }

            $candSizes = self::parseTankSizes($candidate);
            $sharedSizes = null;
            if ($targetSizes['hasData'] && $candSizes['hasData']) {
                $sharedSizes = self::intersectTankSizes($targetSizes, $candSizes);
                if ($sharedSizes === null) {
                    continue;
                }
            }

            $score = 10;
            if ($sharedSizes !== null) {
                $score += 3;
            }
            if (self::hasSharedValue($targetTypes, $candidate->tokens('TypAkwarium'))) {
                $score += 2;
            }
            if ($targetZone !== '' && $candidate->raw('Strefa') === $targetZone) {
                $score += 2;
            }
            if ($targetTemperament !== '' && $candidate->raw('Temperament') === $targetTemperament) {
                $score += 1;
            }
            if ($targetSize !== '' && $candidate->raw('Wielkość') === $targetSize) {
                $score += 1;
            }
            if ($targetRegion !== '' && $candidate->raw('Region') === $targetRegion) {
                $score += 1;
            }

            $phLabels = implode('; ', array_map(static fn (PhBand $b): string => $b->label(), $sharedPh));
            $evidence = [
                new Evidence('Typ', $type, $candidate->id, $batch),
                new Evidence('Temperatura', $candTemp->label(), $candidate->id, $batch),
                new Evidence('pH', $phLabels, $candidate->id, $batch),
            ];
            if ($sharedSizes !== null) {
                $evidence[] = new Evidence('WielkośćAkwarium', $sharedSizes, $candidate->id, $batch);
            }

            $out[] = new RecommendedRecord(
                area: CatalogArea::Fauna,
                id: $candidate->id,
                name: $candidate->name,
                latinName: $candidate->latinName,
                reason: $sharedSizes !== null
                    ? 'Zgodny typ, temperatura, pH i wielkość akwarium.'
                    : 'Zgodny typ, temperatura i pasmo pH.',
                evidence: $evidence,
                score: $score,
            );
        }

        return $out;
    }

    /**
     * @param  list<CatalogRecord>  $candidates
     * @return list<RecommendedRecord>
     */
    private function forFlora(CatalogRecord $target, array $candidates, ?int $batch): array
    {
        $co2 = Co2Need::fromLabel($target->raw('CO2'));
        $targetZones = $target->tokens('Strefa');
        $targetSize = $target->raw('Wielkość');
        if ($co2 === null || ($targetZones === [] && $targetSize === '')) {
            return [];
        }

        $targetTankSizes = self::parseTankSizes($target);
        $targetTypes = $target->tokens('TypAkwarium');
        $targetDifficulty = $target->raw('Trudność');

        $out = [];
        foreach ($candidates as $candidate) {
            if ($candidate->area !== CatalogArea::Flora || $candidate->id === $target->id) {
                continue;
            }

            $candCo2 = Co2Need::fromLabel($candidate->raw('CO2'));
            if ($candCo2 !== $co2) {
                continue;
            }

            $sharedZones = array_values(array_intersect($targetZones, $candidate->tokens('Strefa')));
            $sameSize = $targetSize !== '' && $candidate->raw('Wielkość') === $targetSize;
            if ($sharedZones === [] && ! $sameSize) {
                continue;
            }

            $candTankSizes = self::parseTankSizes($candidate);
            $sharedTankSizes = null;
            if ($targetTankSizes['hasData'] && $candTankSizes['hasData']) {
                $sharedTankSizes = self::intersectTankSizes($targetTankSizes, $candTankSizes);
                if ($sharedTankSizes === null) {
                    continue;
                }
            }

            $score = 6;
            if ($sharedZones !== []) {
                $score += 4;
            }
            if ($sameSize) {
                $score += 3;
            }
            if ($sharedTankSizes !== null) {
                $score += 2;
            }
            if (self::hasSharedValue($targetTypes, $candidate->tokens('TypAkwarium'))) {
                $score += 2;
            }
            if ($targetDifficulty !== '' && $candidate->raw('Trudność') === $targetDifficulty) {
                $score += 1;
            }

            $evidence = [
                new Evidence('CO2', $candCo2->label(), $candidate->id, $batch),
            ];
            if ($sharedZones !== []) {
                $evidence[] = new Evidence('Strefa', implode('; ', $sharedZones), $candidate->id, $batch);
            }
            if ($sameSize) {
                $evidence[] = new Evidence('Wielkość', $targetSize, $candidate->id, $batch);
            }
            if ($sharedTankSizes !== null) {
                $evidence[] = new Evidence('WielkośćAkwarium', $sharedTankSizes, $candidate->id, $batch);
            }

            $out[] = new RecommendedRecord(
                area: CatalogArea::Flora,
                id: $candidate->id,
                name: $candidate->name,
                latinName: $candidate->latinName,
                reason: 'Zgodne zapotrzebowanie na CO2 i strefa lub wielkość rośliny.',
                evidence: $evidence,
                score: $score,
            );
        }

        return $out;
    }

    /**
     * @param  list<CatalogRecord>  $candidates
     * @return list<RecommendedRecord>
     */
    private function forEquipment(CatalogRecord $target, array $candidates, ?int $batch): array
    {
        $category = $target->raw('kategoria_glowna');
        $kind = $target->raw('rodzaj');
        if ($category === '' || $kind === '') {
            return [];
        }

        $targetTankSizes = self::parseTankSizes($target);
        $targetTypes = $target->tokens('TypAkwarium');
        $targetBrand = $target->raw('Marka');

        $out = [];
        foreach ($candidates as $candidate) {
            if ($candidate->area !== CatalogArea::Equipment || $candidate->id === $target->id) {
                continue;
            }
            if ($candidate->raw('kategoria_glowna') !== $category || $candidate->raw('rodzaj') !== $kind) {
                continue;
            }

            $candTankSizes = self::parseTankSizes($candidate);
            $sharedTankSizes = null;
            if ($targetTankSizes['hasData']) {
                if (! $candTankSizes['hasData']) {
                    continue;
                }
                $sharedTankSizes = self::intersectTankSizes($targetTankSizes, $candTankSizes);
                if ($sharedTankSizes === null) {
                    continue;
                }
            }

            $score = 8;
            if ($sharedTankSizes !== null) {
                $score += 3;
            }
            if (self::hasSharedValue($targetTypes, $candidate->tokens('TypAkwarium'))) {
                $score += 2;
            }
            if ($targetBrand !== '' && $candidate->raw('Marka') === $targetBrand) {
                $score += 1;
            }

            $evidence = [
                new Evidence('kategoria_glowna', $category, $candidate->id, $batch),
                new Evidence('rodzaj', $kind, $candidate->id, $batch),
            ];
            if ($sharedTankSizes !== null) {
                $evidence[] = new Evidence('WielkośćAkwarium', $sharedTankSizes, $candidate->id, $batch);
            }

            $out[] = new RecommendedRecord(
                area: CatalogArea::Equipment,
                id: $candidate->id,
                name: $candidate->name,
                latinName: null,
                reason: $sharedTankSizes !== null
                    ? 'Ten sam rodzaj sprzętu i zgodna wielkość akwarium.'
                    : 'Ta sama kategoria i rodzaj sprzętu.',
                evidence: $evidence,
                score: $score,
            );
        }

        return $out;
    }

    /**
     * @param  list<CatalogRecord>  $candidates
     * @return list<RecommendedRecord>
     */
    private function forCare(CatalogRecord $target, array $candidates, ?int $batch): array
    {
        $category = $target->raw('kategoria_zadania');
        $action = $target->raw('rodzaj_zadania');
        if ($category === '' || $action === '') {
            return [];
        }

        $areaUse = $target->raw('obszar');
        $targetBrand = $target->raw('Marka');

        $out = [];
        foreach ($candidates as $candidate) {
            if ($candidate->area !== CatalogArea::Care || $candidate->id === $target->id) {
                continue;
            }
            if ($candidate->raw('kategoria_zadania') !== $category || $candidate->raw('rodzaj_zadania') !== $action) {
                continue;
            }
            if ($areaUse !== '' && $candidate->raw('obszar') !== $areaUse) {
                continue;
            }

            $score = 8;
            if ($areaUse !== '') {
                $score += 3;
            }
            if ($targetBrand !== '' && $candidate->raw('Marka') === $targetBrand) {
                $score += 1;
            }

            $evidence = [
                new Evidence('kategoria_zadania', $category, $candidate->id, $batch),
                new Evidence('rodzaj_zadania', $action, $candidate->id, $batch),
            ];
            if ($areaUse !== '') {
                $evidence[] = new Evidence('obszar', $areaUse, $candidate->id, $batch);
            }

            $out[] = new RecommendedRecord(
                area: CatalogArea::Care,
                id: $candidate->id,
                name: $candidate->name,
                latinName: null,
                reason: 'Ten sam rodzaj zadania i zastosowanie w pielęgnacji.',
                evidence: $evidence,
                score: $score,
            );
        }

        return $out;
    }

    /**
     * @param  list<CatalogRecord>  $candidates
     * @return list<RecommendedRecord>
     */
    private function forDecorations(CatalogRecord $target, array $candidates, ?int $batch): array
    {
        $kind = $target->raw('rodzaj');
        if ($kind === '') {
            return [];
        }

        $out = [];
        foreach ($candidates as $candidate) {
            if ($candidate->area !== CatalogArea::Decorations || $candidate->id === $target->id) {
                continue;
            }
            if ($candidate->raw('rodzaj') !== $kind) {
                continue;
            }

            $out[] = new RecommendedRecord(
                area: CatalogArea::Decorations,
                id: $candidate->id,
                name: $candidate->name,
                latinName: null,
                reason: 'Ten sam rodzaj dekoracji w katalogu.',
                evidence: [
                    new Evidence('rodzaj', $kind, $candidate->id, $batch),
                ],
                score: 5,
            );
        }

        return $out;
    }

    /**
     * @return list<PhBand>|null null oznacza brak danych lub nierozpoznane pasmo pH
     */
    public static function parsePh(CatalogRecord $record): ?array
    {
        $tokens = $record->tokens('pH');
        if ($tokens === []) {
            return null;
        }

        $bands = [];
        foreach ($tokens as $token) {
            $band = PhBand::fromLabel($token);
            if ($band === null) {
                return null;
            }
            $bands[$band->value] = $band;
        }

        return array_values($bands);
    }

    /** Sprzeczność tylko wtedy, gdy zakres z opisu i przedział z tabeli są rozłączne. */
    public static function hasTemperatureMismatch(CatalogRecord $record, TemperatureBand $band): bool
    {
        $described = DescriptionRange::extract($record->description, false);
        if ($described === null) {
            return false;
        }

        return Range::forBand($band)->intersect(new Range($described[1], $described[2])) === null;
    }

    /** @param list<PhBand> $bands */
    public static function hasPhMismatch(CatalogRecord $record, array $bands): bool
    {
        if (count($bands) !== 1) {
            return false;
        }

        $described = DescriptionRange::extract($record->description, true);
        if ($described === null) {
            return false;
        }

        return Range::forBand($bands[0])->intersect(new Range($described[1], $described[2])) === null;
    }

    /**
     * @param  list<PhBand>  $a
     * @param  list<PhBand>  $b
     * @return list<PhBand>
     */
    private static function intersectPh(array $a, array $b): array
    {
        $bValues = array_map(static fn (PhBand $band): string => $band->value, $b);
        $shared = [];
        foreach ($a as $band) {
            if (in_array($band->value, $bValues, true)) {
                $shared[] = $band;
            }
        }

        return $shared;
    }

    /**
     * @return array{hasData: bool, any: bool, bands: list<TankBand>}
     */
    public static function parseTankSizes(CatalogRecord $record): array
    {
        $tokens = $record->tokens('WielkośćAkwarium');
        if ($tokens === []) {
            return ['hasData' => false, 'any' => false, 'bands' => []];
        }

        $any = in_array(Vocabulary::WILDCARD, $tokens, true);
        $bands = [];
        foreach ($tokens as $token) {
            $band = TankBand::fromLabel($token);
            if ($band !== null) {
                $bands[$band->value] = $band;
            }
        }

        return [
            'hasData' => $any || $bands !== [],
            'any' => $any,
            'bands' => array_values($bands),
        ];
    }

    /**
     * @param  array{hasData: bool, any: bool, bands: list<TankBand>}  $a
     * @param  array{hasData: bool, any: bool, bands: list<TankBand>}  $b
     */
    public static function intersectTankSizes(array $a, array $b): ?string
    {
        if (! $a['hasData'] || ! $b['hasData']) {
            return null;
        }

        if ($a['any'] && $b['any']) {
            return Vocabulary::WILDCARD;
        }
        if ($a['any']) {
            return implode('; ', array_map(static fn (TankBand $band): string => $band->label(), $b['bands']));
        }
        if ($b['any']) {
            return implode('; ', array_map(static fn (TankBand $band): string => $band->label(), $a['bands']));
        }

        $bValues = array_map(static fn (TankBand $band): string => $band->value, $b['bands']);
        $shared = [];
        foreach ($a['bands'] as $band) {
            if (in_array($band->value, $bValues, true)) {
                $shared[] = $band->label();
            }
        }

        return $shared === [] ? null : implode('; ', $shared);
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function hasSharedValue(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        if (in_array(Vocabulary::WILDCARD, $a, true) || in_array(Vocabulary::WILDCARD, $b, true)) {
            return true;
        }

        return array_intersect($a, $b) !== [];
    }
}
