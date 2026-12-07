<?php

namespace App\Domain\Advisor\Engine;

/**
 * Czysty silnik doboru rekordów uzupełniających („Przyda się”) wyłącznie na podstawie danych bazy wiedzy z dowodem Evidence.
 * Obsługuje reguły oparte na katalogu dla Fauny i Flory; przy braku danych albo dla obszarów bez jednoznacznej reguły zwraca pustą listę.
 */
final class ComplementaryRecords
{
    /**
     * @param  array<string, list<CatalogRecord>>  $poolsByArea  klucz to wartość CatalogArea
     * @return list<RecommendedRecord>
     */
    public function find(CatalogRecord $target, array $poolsByArea, int $limit = 4, ?int $batch = null): array
    {
        if ($limit <= 0) {
            return [];
        }

        $buckets = match ($target->area) {
            CatalogArea::Fauna => $this->forFauna($target, $poolsByArea, $batch),
            CatalogArea::Flora => $this->forFlora($target, $poolsByArea, $batch),
            default => [],
        };

        return self::interleave($buckets, $limit);
    }

    /**
     * @param  array<string, list<CatalogRecord>>  $poolsByArea
     * @return list<list<RecommendedRecord>>
     */
    private function forFauna(CatalogRecord $target, array $poolsByArea, ?int $batch): array
    {
        $buckets = [];

        // 1. Pokarm z Care po kolumnie `obszar` (jak Verifier::supporting)
        $type = $target->raw('Typ');
        $foodUse = match ($type) {
            'Ryba' => 'Pokarmy dla ryb',
            'Skorupiak' => 'Pokarmy dla krewetek',
            default => null,
        };
        if ($foodUse !== null) {
            $foodBucket = [];
            foreach ($poolsByArea[CatalogArea::Care->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Care || $candidate->raw('obszar') !== $foodUse) {
                    continue;
                }
                $foodBucket[] = new RecommendedRecord(
                    area: CatalogArea::Care,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Pokarm dobrany do typu fauny z bazy wiedzy.',
                    evidence: [
                        new Evidence('Typ', $type, $target->id, $batch),
                        new Evidence('obszar', $foodUse, $candidate->id, $batch),
                    ],
                    score: 10,
                );
            }
            if ($foodBucket !== []) {
                $buckets[] = self::sortBucket($foodBucket);
            }
        }

        $targetSizes = SimilarRecords::parseTankSizes($target);
        $targetTypes = $target->tokens('TypAkwarium');

        // 2. Filtracja z Equipment zgodna z WielkośćAkwarium (i TypAkwarium gdy podany)
        if ($targetSizes['hasData']) {
            $filterBucket = [];
            foreach ($poolsByArea[CatalogArea::Equipment->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Equipment || $candidate->raw('kategoria_glowna') !== 'Filtracja') {
                    continue;
                }
                $candSizes = SimilarRecords::parseTankSizes($candidate);
                $sharedSizes = SimilarRecords::intersectTankSizes($targetSizes, $candSizes);
                if ($sharedSizes === null) {
                    continue;
                }
                $candTypes = $candidate->tokens('TypAkwarium');
                if ($targetTypes !== [] && $candTypes !== [] && ! SimilarRecords::hasSharedValue($targetTypes, $candTypes)) {
                    continue;
                }

                $filterBucket[] = new RecommendedRecord(
                    area: CatalogArea::Equipment,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Filtracja dopasowana do wielkości akwarium z bazy wiedzy.',
                    evidence: [
                        new Evidence('WielkośćAkwarium', $target->raw('WielkośćAkwarium'), $target->id, $batch),
                        new Evidence('kategoria_glowna', 'Filtracja', $candidate->id, $batch),
                        new Evidence('WielkośćAkwarium', $sharedSizes, $candidate->id, $batch),
                    ],
                    score: 8,
                );
            }
            if ($filterBucket !== []) {
                $buckets[] = self::sortBucket($filterBucket);
            }
        }

        // 3. Ogrzewanie z Equipment: tylko dla gatunków wymagających grzałki (nie zimnolubne, bez sprzeczności tabela-opis)
        $temp = TemperatureBand::fromLabel($target->raw('Temperatura'));
        if (
            $targetSizes['hasData']
            && $temp !== null
            && $temp !== TemperatureBand::Cold
            && ! SimilarRecords::hasTemperatureMismatch($target, $temp)
        ) {
            $heaterBucket = [];
            foreach ($poolsByArea[CatalogArea::Equipment->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Equipment || $candidate->raw('kategoria_glowna') !== 'Ogrzewanie') {
                    continue;
                }
                $candSizes = SimilarRecords::parseTankSizes($candidate);
                $sharedSizes = SimilarRecords::intersectTankSizes($targetSizes, $candSizes);
                if ($sharedSizes === null) {
                    continue;
                }

                $heaterBucket[] = new RecommendedRecord(
                    area: CatalogArea::Equipment,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Ogrzewanie dopasowane do zakresu temperatury i wielkości akwarium.',
                    evidence: [
                        new Evidence('Temperatura', $temp->label(), $target->id, $batch),
                        new Evidence('kategoria_glowna', 'Ogrzewanie', $candidate->id, $batch),
                        new Evidence('WielkośćAkwarium', $sharedSizes, $candidate->id, $batch),
                    ],
                    score: 8,
                );
            }
            if ($heaterBucket !== []) {
                $buckets[] = self::sortBucket($heaterBucket);
            }
        }

        // 4. Rośliny z Flora zgodne z WielkośćAkwarium i TypAkwarium
        if ($targetSizes['hasData'] && $targetTypes !== []) {
            $floraBucket = [];
            foreach ($poolsByArea[CatalogArea::Flora->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Flora) {
                    continue;
                }
                $candSizes = SimilarRecords::parseTankSizes($candidate);
                $sharedSizes = SimilarRecords::intersectTankSizes($targetSizes, $candSizes);
                if ($sharedSizes === null) {
                    continue;
                }
                $candTypes = $candidate->tokens('TypAkwarium');
                $sharedTypes = self::intersectLabels($targetTypes, $candTypes);
                if ($sharedTypes === null) {
                    continue;
                }

                $floraBucket[] = new RecommendedRecord(
                    area: CatalogArea::Flora,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: $candidate->latinName,
                    reason: 'Roślina pasująca do wielkości i typu akwarium z bazy wiedzy.',
                    evidence: [
                        new Evidence('WielkośćAkwarium', $sharedSizes, $candidate->id, $batch),
                        new Evidence('TypAkwarium', $sharedTypes, $candidate->id, $batch),
                    ],
                    score: 6,
                );
            }
            if ($floraBucket !== []) {
                $buckets[] = self::sortBucket($floraBucket);
            }
        }

        return $buckets;
    }

    /**
     * @param  array<string, list<CatalogRecord>>  $poolsByArea
     * @return list<list<RecommendedRecord>>
     */
    private function forFlora(CatalogRecord $target, array $poolsByArea, ?int $batch): array
    {
        $buckets = [];

        // 1. Nawozy i preparaty wzbogacające z Care
        $fertilizerUses = ['Nawozy', 'Preparaty wzbogacające'];
        $careBucket = [];
        foreach ($poolsByArea[CatalogArea::Care->value] ?? [] as $candidate) {
            $use = $candidate->raw('obszar');
            if ($candidate->area !== CatalogArea::Care || ! in_array($use, $fertilizerUses, true)) {
                continue;
            }
            $careBucket[] = new RecommendedRecord(
                area: CatalogArea::Care,
                id: $candidate->id,
                name: $candidate->name,
                latinName: null,
                reason: 'Preparat do nawożenia roślin z bazy wiedzy.',
                evidence: [
                    new Evidence('Obszar', 'Flora', $target->id, $batch),
                    new Evidence('obszar', $use, $candidate->id, $batch),
                ],
                score: 10,
            );
        }
        if ($careBucket !== []) {
            $buckets[] = self::sortBucket($careBucket);
        }

        $targetSizes = SimilarRecords::parseTankSizes($target);
        $targetTypes = $target->tokens('TypAkwarium');

        // 2. Dozowanie CO2 z Equipment: wyłącznie przy CO2 Wskazany lub Niezbędny
        $co2 = Co2Need::fromLabel($target->raw('CO2'));
        if ($co2 === Co2Need::Recommended || $co2 === Co2Need::Required) {
            $co2Bucket = [];
            foreach ($poolsByArea[CatalogArea::Equipment->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Equipment || $candidate->raw('kategoria_glowna') !== 'Dozowanie CO2') {
                    continue;
                }
                $candSizes = SimilarRecords::parseTankSizes($candidate);
                $sharedSizes = null;
                if ($targetSizes['hasData'] && $candSizes['hasData']) {
                    $sharedSizes = SimilarRecords::intersectTankSizes($targetSizes, $candSizes);
                    if ($sharedSizes === null) {
                        continue;
                    }
                }

                $evidence = [
                    new Evidence('CO2', $co2->label(), $target->id, $batch),
                    new Evidence('kategoria_glowna', 'Dozowanie CO2', $candidate->id, $batch),
                ];
                if ($sharedSizes !== null) {
                    $evidence[] = new Evidence('WielkośćAkwarium', $sharedSizes, $candidate->id, $batch);
                }

                $co2Bucket[] = new RecommendedRecord(
                    area: CatalogArea::Equipment,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Zestaw CO2 dobrany do wymagań rośliny.',
                    evidence: $evidence,
                    score: 9,
                );
            }
            if ($co2Bucket !== []) {
                $buckets[] = self::sortBucket($co2Bucket);
            }
        }

        // 3. Podłoża lub dekoracje z Decorations wynikające ze strefy sadzenia
        $zones = $target->tokens('Strefa');
        $rootedZones = array_values(array_intersect($zones, ['Przód', 'Środek', 'Tło']));
        $decorBucket = [];
        if ($rootedZones !== []) {
            foreach ($poolsByArea[CatalogArea::Decorations->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Decorations || $candidate->raw('rodzaj') !== 'Podłoża') {
                    continue;
                }
                $decorBucket[] = new RecommendedRecord(
                    area: CatalogArea::Decorations,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Podłoże odpowiednie dla rośliny sadzonej w podłożu.',
                    evidence: [
                        new Evidence('Strefa', implode('; ', $rootedZones), $target->id, $batch),
                        new Evidence('rodzaj', 'Podłoża', $candidate->id, $batch),
                    ],
                    score: 7,
                );
            }
        } elseif (in_array('Na dekoracje', $zones, true)) {
            foreach ($poolsByArea[CatalogArea::Decorations->value] ?? [] as $candidate) {
                $kind = $candidate->raw('rodzaj');
                if ($candidate->area !== CatalogArea::Decorations || ! in_array($kind, ['Korzenie', 'Skały'], true)) {
                    continue;
                }
                $decorBucket[] = new RecommendedRecord(
                    area: CatalogArea::Decorations,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Dekoracja pasująca do rośliny mocowanej na dekoracjach.',
                    evidence: [
                        new Evidence('Strefa', 'Na dekoracje', $target->id, $batch),
                        new Evidence('rodzaj', $kind, $candidate->id, $batch),
                    ],
                    score: 7,
                );
            }
        }
        if ($decorBucket !== []) {
            $buckets[] = self::sortBucket($decorBucket);
        }

        // 4. Oświetlenie LED z Equipment zgodne z WielkośćAkwarium i TypAkwarium
        if ($targetSizes['hasData'] && $targetTypes !== []) {
            $lightBucket = [];
            foreach ($poolsByArea[CatalogArea::Equipment->value] ?? [] as $candidate) {
                if ($candidate->area !== CatalogArea::Equipment || $candidate->raw('kategoria_glowna') !== 'Oświetlenie LED') {
                    continue;
                }
                $candSizes = SimilarRecords::parseTankSizes($candidate);
                $sharedSizes = SimilarRecords::intersectTankSizes($targetSizes, $candSizes);
                if ($sharedSizes === null) {
                    continue;
                }
                $sharedTypes = self::intersectLabels($targetTypes, $candidate->tokens('TypAkwarium'));
                if ($sharedTypes === null) {
                    continue;
                }

                $lightBucket[] = new RecommendedRecord(
                    area: CatalogArea::Equipment,
                    id: $candidate->id,
                    name: $candidate->name,
                    latinName: null,
                    reason: 'Oświetlenie LED dopasowane do wielkości i typu akwarium.',
                    evidence: [
                        new Evidence('kategoria_glowna', 'Oświetlenie LED', $candidate->id, $batch),
                        new Evidence('WielkośćAkwarium', $sharedSizes, $candidate->id, $batch),
                        new Evidence('TypAkwarium', $sharedTypes, $candidate->id, $batch),
                    ],
                    score: 6,
                );
            }
            if ($lightBucket !== []) {
                $buckets[] = self::sortBucket($lightBucket);
            }
        }

        return $buckets;
    }

    /**
     * @param  list<RecommendedRecord>  $items
     * @return list<RecommendedRecord>
     */
    private static function sortBucket(array $items): array
    {
        usort($items, static fn (RecommendedRecord $a, RecommendedRecord $b): int => [$b->score, $a->id] <=> [$a->score, $b->id]);

        return $items;
    }

    /**
     * Wybiera rotacyjnie z każdego kubła, aby wynik łączył różne grupy uzupełniające bez dublowania rekordów.
     *
     * @param  list<list<RecommendedRecord>>  $buckets
     * @return list<RecommendedRecord>
     */
    private static function interleave(array $buckets, int $limit): array
    {
        $selected = [];
        $seen = [];
        $index = 0;

        while (count($selected) < $limit) {
            $addedInRound = false;
            foreach ($buckets as $bucket) {
                if (! isset($bucket[$index])) {
                    continue;
                }
                $item = $bucket[$index];
                $key = $item->area->value.':'.$item->id;
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $selected[] = $item;
                    if (count($selected) >= $limit) {
                        break 2;
                    }
                }
                $addedInRound = true;
            }
            if (! $addedInRound) {
                break;
            }
            $index++;
        }

        return $selected;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function intersectLabels(array $a, array $b): ?string
    {
        if ($a === [] || $b === []) {
            return null;
        }
        if (in_array(Vocabulary::WILDCARD, $a, true) && in_array(Vocabulary::WILDCARD, $b, true)) {
            return Vocabulary::WILDCARD;
        }
        if (in_array(Vocabulary::WILDCARD, $a, true)) {
            return implode('; ', $b);
        }
        if (in_array(Vocabulary::WILDCARD, $b, true)) {
            return implode('; ', $a);
        }

        $shared = array_values(array_intersect($a, $b));

        return $shared === [] ? null : implode('; ', $shared);
    }
}
