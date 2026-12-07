<?php

use App\Domain\Advisor\Engine\CatalogArea;
use App\Domain\Advisor\Engine\CatalogRecord;
use App\Domain\Advisor\Engine\ComplementaryRecords;
use App\Domain\Advisor\Engine\Evidence;
use App\Domain\Advisor\Engine\SimilarRecords;

function engineRecord(CatalogArea $area, string $id, string $name, array $fields, ?string $description = null): CatalogRecord
{
    $values = [];
    foreach ($fields as $column => $raw) {
        $parts = array_values(array_filter(array_map('trim', explode(';', (string) $raw)), static fn (string $v): bool => $v !== ''));
        if ($parts !== []) {
            $values[$column] = $parts;
        }
    }

    return new CatalogRecord(
        area: $area,
        id: $id,
        name: $name,
        latinName: null,
        fields: $fields,
        values: $values,
        description: $description,
    );
}

it('finds similar fauna with matching parameters and evidence, skipping missing data and description mismatches', function () {
    $engine = new SimilarRecords;

    $guppy = engineRecord(CatalogArea::Fauna, 'FN0001', 'Gupik', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'pH' => 'Woda obojętna (6.8 - 7.5)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
        'TypAkwarium' => 'Ogólne / Towarzyskie',
        'Strefa' => 'Górna',
    ]);

    $platy = engineRecord(CatalogArea::Fauna, 'FN0004', 'Platka', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'pH' => 'Woda obojętna (6.8 - 7.5)',
        'WielkośćAkwarium' => 'Małe (40L - 100L);Średnie (101L - 250L)',
        'TypAkwarium' => 'Ogólne / Towarzyskie',
        'Strefa' => 'Górna',
    ]);

    $differentPh = engineRecord(CatalogArea::Fauna, 'FN0012', 'Neon czerwony', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'pH' => 'Woda kwaśna (poniżej 6.8)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ]);

    $differentKind = engineRecord(CatalogArea::Fauna, 'FN0150', 'Krewetka Red Cherry', [
        'Typ' => 'Skorupiak',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'pH' => 'Woda obojętna (6.8 - 7.5)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ]);

    $mismatchedDescription = engineRecord(CatalogArea::Fauna, 'FN0099', 'Gatunek sprzeczny', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'pH' => 'Woda obojętna (6.8 - 7.5)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ], 'Optymalna temperatura 16-20 °C w akwarium zimnowodnym.');

    $results = $engine->find($guppy, [$guppy, $platy, $differentPh, $differentKind, $mismatchedDescription], 4, 7);

    expect($results)->toHaveCount(1);
    expect($results[0]->id)->toBe('FN0004');
    expect($results[0]->evidence)->not->toBeEmpty();
    expect($results[0]->evidence[0])->toBeInstanceOf(Evidence::class);
    expect($results[0]->evidence[0]->batch)->toBe(7);

    // Sprzeczność opisu w rekordzie źródłowym powoduje całkowite pominięcie
    expect($engine->find($mismatchedDescription, [$guppy, $platy, $mismatchedDescription]))->toBe([]);

    // Zakres z opisu nakładający się na przedział z tabeli nie jest sprzecznością
    $overlapping = engineRecord(CatalogArea::Fauna, 'FN0098', 'Gatunek z szerszym opisem', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'pH' => 'Woda obojętna (6.8 - 7.5)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ], 'Optymalna temperatura 24-28 °C.');
    expect(collect($engine->find($guppy, [$guppy, $overlapping]))->pluck('id')->all())->toContain('FN0098');

    // Brak wymaganych parametrów w rekordzie źródłowym powoduje pominięcie
    $incomplete = engineRecord(CatalogArea::Fauna, 'FN0999', 'Niepełny', ['Typ' => 'Ryba']);
    expect($engine->find($incomplete, [$guppy, $platy]))->toBe([]);
});

it('finds similar records across flora, equipment, care and decorations with evidence and skips missing data', function () {
    $engine = new SimilarRecords;

    // Flora
    $floraTarget = engineRecord(CatalogArea::Flora, 'FL0001', 'Rotala', [
        'CO2' => 'Wskazany',
        'Strefa' => 'Środek',
        'Wielkość' => 'Wysoka (>30 cm)',
        'WielkośćAkwarium' => 'Małe (40L - 100L);Średnie (101L - 250L)',
    ]);
    $floraMatch = engineRecord(CatalogArea::Flora, 'FL0003', 'Rotala Green', [
        'CO2' => 'Wskazany',
        'Strefa' => 'Środek',
        'Wielkość' => 'Wysoka (>30 cm)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ]);
    $floraDifferentCo2 = engineRecord(CatalogArea::Flora, 'FL0004', 'Bakopa', [
        'CO2' => 'Zbędny',
        'Strefa' => 'Środek',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ]);
    $floraResults = $engine->find($floraTarget, [$floraTarget, $floraMatch, $floraDifferentCo2]);
    expect(array_map(fn ($r) => $r->id, $floraResults))->toBe(['FL0003']);
    expect($floraResults[0]->evidence)->not->toBeEmpty();
    expect($engine->find(engineRecord(CatalogArea::Flora, 'FL0999', 'Brak', []), [$floraMatch]))->toBe([]);

    // Equipment
    $eqTarget = engineRecord(CatalogArea::Equipment, 'SP0001', 'Filtr A', [
        'kategoria_glowna' => 'Filtracja',
        'rodzaj' => 'Filtr zewnętrzny',
        'WielkośćAkwarium' => 'Średnie (101L - 250L)',
    ]);
    $eqMatch = engineRecord(CatalogArea::Equipment, 'SP0005', 'Filtr B', [
        'kategoria_glowna' => 'Filtracja',
        'rodzaj' => 'Filtr zewnętrzny',
        'WielkośćAkwarium' => 'Średnie (101L - 250L);Duże (251L - 500L)',
    ]);
    $eqWrongSize = engineRecord(CatalogArea::Equipment, 'SP0014', 'Filtr Nano', [
        'kategoria_glowna' => 'Filtracja',
        'rodzaj' => 'Filtr zewnętrzny',
        'WielkośćAkwarium' => 'Nano (< 40L)',
    ]);
    $eqResults = $engine->find($eqTarget, [$eqTarget, $eqMatch, $eqWrongSize]);
    expect(array_map(fn ($r) => $r->id, $eqResults))->toBe(['SP0005']);
    expect($engine->find(engineRecord(CatalogArea::Equipment, 'SP0999', 'Brak', []), [$eqMatch]))->toBe([]);

    // Care
    $careTarget = engineRecord(CatalogArea::Care, 'CH0015', 'Pokarm A', [
        'kategoria_zadania' => 'Pielęgnacja na co dzień',
        'rodzaj_zadania' => 'Karmienie fauny',
        'obszar' => 'Pokarmy dla ryb',
    ]);
    $careMatch = engineRecord(CatalogArea::Care, 'CH0016', 'Pokarm B', [
        'kategoria_zadania' => 'Pielęgnacja na co dzień',
        'rodzaj_zadania' => 'Karmienie fauny',
        'obszar' => 'Pokarmy dla ryb',
    ]);
    $careOtherUse = engineRecord(CatalogArea::Care, 'CH0007', 'Pokarm Krewetki', [
        'kategoria_zadania' => 'Pielęgnacja na co dzień',
        'rodzaj_zadania' => 'Karmienie fauny',
        'obszar' => 'Pokarmy dla krewetek',
    ]);
    $careResults = $engine->find($careTarget, [$careTarget, $careMatch, $careOtherUse]);
    expect(array_map(fn ($r) => $r->id, $careResults))->toBe(['CH0016']);
    expect($engine->find(engineRecord(CatalogArea::Care, 'CH0999', 'Brak', []), [$careMatch]))->toBe([]);

    // Decorations
    $decTarget = engineRecord(CatalogArea::Decorations, 'DK0001', 'Korzeń A', ['rodzaj' => 'Korzenie']);
    $decMatch = engineRecord(CatalogArea::Decorations, 'DK0002', 'Korzeń B', ['rodzaj' => 'Korzenie']);
    $decOther = engineRecord(CatalogArea::Decorations, 'DK0003', 'Skała A', ['rodzaj' => 'Skały']);
    $decResults = $engine->find($decTarget, [$decTarget, $decMatch, $decOther]);
    expect(array_map(fn ($r) => $r->id, $decResults))->toBe(['DK0002']);
    expect($decResults[0]->evidence[0]->column)->toBe('rodzaj');
    expect($engine->find(engineRecord(CatalogArea::Decorations, 'DK0999', 'Brak', []), [$decMatch]))->toBe([]);
});

it('finds complementary records strictly from knowledge base data with evidence and hides unsupported areas', function () {
    $engine = new ComplementaryRecords;

    $pools = [
        CatalogArea::Care->value => [
            engineRecord(CatalogArea::Care, 'CH0015', 'Algae Wafers', ['obszar' => 'Pokarmy dla ryb']),
            engineRecord(CatalogArea::Care, 'CH0007', 'Shrimp King', ['obszar' => 'Pokarmy dla krewetek']),
            engineRecord(CatalogArea::Care, 'CH0031', 'V30 Complete', ['obszar' => 'Nawozy']),
        ],
        CatalogArea::Equipment->value => [
            engineRecord(CatalogArea::Equipment, 'SP0014', 'Filtosmart 60', [
                'kategoria_glowna' => 'Filtracja',
                'WielkośćAkwarium' => 'Nano (< 40L);Małe (40L - 100L)',
                'TypAkwarium' => 'Ogólne / Towarzyskie;Roślinne',
            ]),
            engineRecord(CatalogArea::Equipment, 'SP0107', 'Flow Heater', [
                'kategoria_glowna' => 'Ogrzewanie',
                'WielkośćAkwarium' => 'Małe (40L - 100L);Średnie (101L - 250L)',
            ]),
            engineRecord(CatalogArea::Equipment, 'SP0099', 'Aquario Blue CO2', [
                'kategoria_glowna' => 'Dozowanie CO2',
                'WielkośćAkwarium' => 'Małe (40L - 100L);Średnie (101L - 250L)',
            ]),
            engineRecord(CatalogArea::Equipment, 'SP0089', 'Aquael 16W Plant', [
                'kategoria_glowna' => 'Oświetlenie LED',
                'WielkośćAkwarium' => 'Małe (40L - 100L);Średnie (101L - 250L)',
                'TypAkwarium' => 'Roślinne',
            ]),
        ],
        CatalogArea::Flora->value => [
            engineRecord(CatalogArea::Flora, 'FL0001', 'Rotala', [
                'WielkośćAkwarium' => 'Małe (40L - 100L)',
                'TypAkwarium' => 'Ogólne / Towarzyskie',
            ]),
        ],
        CatalogArea::Decorations->value => [
            engineRecord(CatalogArea::Decorations, 'DK0010', 'Podłoże aktywne', ['rodzaj' => 'Podłoża']),
            engineRecord(CatalogArea::Decorations, 'DK0020', 'Korzeń Driftwood', ['rodzaj' => 'Korzenie']),
        ],
    ];

    // Fauna (Ryba ciepłolubna): pokarm dla ryb, filtracja, ogrzewanie, roślina
    $fish = engineRecord(CatalogArea::Fauna, 'FN0001', 'Gupik', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Grzałka często (22-25,5)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
        'TypAkwarium' => 'Ogólne / Towarzyskie',
    ]);
    $fishComplementary = $engine->find($fish, $pools, 4, 3);
    expect(array_map(fn ($r) => $r->id, $fishComplementary))->toBe(['CH0015', 'SP0014', 'SP0107', 'FL0001']);
    foreach ($fishComplementary as $item) {
        expect($item->evidence)->not->toBeEmpty();
    }

    // Fauna zimnolubna: bez grzałki
    $coldFish = engineRecord(CatalogArea::Fauna, 'FN0088', 'Zimnolubna', [
        'Typ' => 'Ryba',
        'Temperatura' => 'Zimnolubne (poniżej 18)',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
    ]);
    expect(array_map(fn ($r) => $r->id, $engine->find($coldFish, $pools, 4)))->not->toContain('SP0107');

    // Skorupiak: pokarm dla krewetek, nie dla ryb
    $shrimp = engineRecord(CatalogArea::Fauna, 'FN0150', 'Krewetka', [
        'Typ' => 'Skorupiak',
        'WielkośćAkwarium' => 'Nano (< 40L)',
    ]);
    $shrimpIds = array_map(fn ($r) => $r->id, $engine->find($shrimp, $pools, 4));
    expect($shrimpIds)->toContain('CH0007', 'SP0014')->not->toContain('CH0015');

    // Flora wymagająca CO2 i sadzona w podłożu: nawóz, zestaw CO2, podłoże, oświetlenie LED
    $co2Plant = engineRecord(CatalogArea::Flora, 'FL0011', 'Limnofila', [
        'CO2' => 'Niezbędny',
        'Strefa' => 'Środek',
        'WielkośćAkwarium' => 'Małe (40L - 100L)',
        'TypAkwarium' => 'Roślinne',
    ]);
    expect(array_map(fn ($r) => $r->id, $engine->find($co2Plant, $pools, 4)))
        ->toBe(['CH0031', 'SP0099', 'DK0010', 'SP0089']);

    // Flora bez CO2 i pływająca: dostaje nawóz, ale NIE zestaw CO2 i NIE podłoże
    $floatingPlant = engineRecord(CatalogArea::Flora, 'FL0026', 'Jezierza', [
        'CO2' => 'Zbędny',
        'Strefa' => 'Pływające',
        'WielkośćAkwarium' => 'Wszystkie',
        'TypAkwarium' => 'Ogólne / Towarzyskie',
    ]);
    $floatingIds = array_map(fn ($r) => $r->id, $engine->find($floatingPlant, $pools, 4));
    expect($floatingIds)->toBe(['CH0031']);

    // Flora mocowana na dekoracjach: korzeń zamiast podłoża
    $epiphyte = engineRecord(CatalogArea::Flora, 'FL0050', 'Anubias', [
        'CO2' => 'Zbędny',
        'Strefa' => 'Na dekoracje',
    ]);
    expect(array_map(fn ($r) => $r->id, $engine->find($epiphyte, $pools, 4)))->toBe(['CH0031', 'DK0020']);

    // Pozostałe obszary (Equipment, Care, Decorations): brak wymyślonych reguł -> pusta lista
    expect($engine->find(engineRecord(CatalogArea::Equipment, 'SP0014', 'Filtr', ['kategoria_glowna' => 'Filtracja']), $pools))->toBe([]);
    expect($engine->find(engineRecord(CatalogArea::Care, 'CH0015', 'Pokarm', ['obszar' => 'Pokarmy dla ryb']), $pools))->toBe([]);
    expect($engine->find(engineRecord(CatalogArea::Decorations, 'DK0010', 'Podłoże', ['rodzaj' => 'Podłoża']), $pools))->toBe([]);
});
