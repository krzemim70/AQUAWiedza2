<?php

namespace App\Domain\Advisor;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;

/**
 * Deterministyczny słownik synonimów nazw budowany wyłącznie z istniejących rekordów aktywnej partii
 * (nazwy polskie, człony po ukośniku, nazwy łacińskie, nazwy produktów oraz odmiany fleksyjne).
 */
class CatalogSynonyms
{
    /** @var array<string, list<string>> mapowanie pierwszego członu nazwy na popularne formy potoczne/mnogie */
    private const PLURAL_PREFIXES = [
        'neon' => ['neonki', 'neonek', 'neony'],
        'kirysek' => ['kiryski', 'kirys'],
        'gupik' => ['gupiki'],
        'bojownik' => ['bojownik', 'bojowniki'],
        'skalar' => ['skalary'],
        'molinezja' => ['molinezje'],
        'mieczyk' => ['mieczyki'],
        'platka' => ['platki'],
        'razbora' => ['razbory'],
        'brzanka' => ['brzanki'],
        'bystrzyk' => ['bystrzyki'],
        'zbrojnik' => ['zbrojniki', 'glonojad', 'glonojady'],
        'otosek' => ['otoski'],
        'bocja' => ['bocje'],
        'piskorek' => ['piskorki'],
        'pielegniczka' => ['pielegniczki'],
        'pielegnica' => ['pielegnice'],
        'pyszczak' => ['pyszczaki'],
        'pretnik' => ['pretniki'],
        'paletka' => ['paletki'],
        'dyskowiec' => ['dyskowce'],
        'krewetka' => ['krewetki'],
        'slimak' => ['slimaki'],
        'tetra' => ['tetry'],
        'danio' => ['danio'],
        'teczanka' => ['teczanki'],
        'gurami' => ['gurami'],
    ];

    /** @var array<string, string> jawna normalizacja popularnych form odmienionych i zdrobnień */
    private const TOKEN_CANONICAL = [
        'neonki' => 'neon',
        'neonek' => 'neon',
        'neonka' => 'neon',
        'neonkiem' => 'neon',
        'neonkow' => 'neon',
        'neonkom' => 'neon',
        'neonkami' => 'neon',
        'neonkach' => 'neon',
        'neony' => 'neon',
        'neonem' => 'neon',
        'kiryski' => 'kirysek',
        'kiryskow' => 'kirysek',
        'kiryska' => 'kirysek',
        'kiryskiem' => 'kirysek',
        'kiryskami' => 'kirysek',
        'kiryskom' => 'kirysek',
        'kirys' => 'kirysek',
        'krewetki' => 'krewetka',
        'krewetek' => 'krewetka',
        'krewetke' => 'krewetka',
        'krewetkom' => 'krewetka',
        'krewetkami' => 'krewetka',
        'krewetce' => 'krewetka',
        'gupiki' => 'gupik',
        'gupikow' => 'gupik',
        'gupika' => 'gupik',
        'gupikiem' => 'gupik',
        'gupikami' => 'gupik',
        'bojowniki' => 'bojownik',
        'bojownikow' => 'bojownik',
        'bojownika' => 'bojownik',
        'bojownikiem' => 'bojownik',
        'bojownikami' => 'bojownik',
        'skalary' => 'skalar',
        'skalarow' => 'skalar',
        'skalara' => 'skalar',
        'skalarem' => 'skalar',
        'molinezje' => 'molinezja',
        'molinezji' => 'molinezja',
        'platki' => 'platka',
        'platek' => 'platka',
        'platke' => 'platka',
        'mieczyki' => 'mieczyk',
        'mieczykow' => 'mieczyk',
        'mieczyka' => 'mieczyk',
        'mieczykiem' => 'mieczyk',
        'razbory' => 'razbora',
        'razbor' => 'razbora',
        'razbore' => 'razbora',
        'brzanki' => 'brzanka',
        'brzanek' => 'brzanka',
        'brzanke' => 'brzanka',
        'bystrzyki' => 'bystrzyk',
        'bystrzykow' => 'bystrzyk',
        'bystrzyka' => 'bystrzyk',
        'zbrojniki' => 'zbrojnik',
        'zbrojnikow' => 'zbrojnik',
        'zbrojnika' => 'zbrojnik',
        'zbrojnikiem' => 'zbrojnik',
        'glonojad' => 'zbrojnik',
        'glonojady' => 'zbrojnik',
        'otoski' => 'otosek',
        'otoskow' => 'otosek',
        'otoska' => 'otosek',
        'otoskiem' => 'otosek',
        'bocje' => 'bocja',
        'bocji' => 'bocja',
        'piskorki' => 'piskorek',
        'piskorkow' => 'piskorek',
        'piskorka' => 'piskorek',
        'pielegniczki' => 'pielegniczka',
        'pielegniczek' => 'pielegniczka',
        'pielegniczke' => 'pielegniczka',
        'pielegnice' => 'pielegnica',
        'pielegnic' => 'pielegnica',
        'pyszczaki' => 'pyszczak',
        'pyszczakow' => 'pyszczak',
        'pyszczaka' => 'pyszczak',
        'pretniki' => 'pretnik',
        'pretnikow' => 'pretnik',
        'pretnika' => 'pretnik',
        'paletki' => 'paletka',
        'paletek' => 'paletka',
        'dyskowce' => 'dyskowiec',
        'dyskowcow' => 'dyskowiec',
        'slimaki' => 'slimak',
        'slimakow' => 'slimak',
        'slimaka' => 'slimak',
        'slimakiem' => 'slimak',
        'tetry' => 'tetra',
        'teczanki' => 'teczanka',
        'teczanek' => 'teczanka',
        'grzalke' => 'grzalka',
        'grzalki' => 'grzalka',
        'grzalek' => 'grzalka',
        'grzalkami' => 'grzalka',
        'filtry' => 'filtr',
        'filtrow' => 'filtr',
        'filtra' => 'filtr',
        'filtrem' => 'filtr',
        'kubelkowy' => 'zewnetrzny',
        'kubelkowego' => 'zewnetrzny',
        'pokarmy' => 'pokarm',
        'pokarmow' => 'pokarm',
        'pokarmu' => 'pokarm',
        'nawozy' => 'nawoz',
        'nawozow' => 'nawoz',
        'nawozu' => 'nawoz',
        'uzdatniacze' => 'uzdatniacz',
        'uzdatniaczy' => 'uzdatniacz',
        'uzdatniacza' => 'uzdatniacz',
    ];

    /** @var list<string> */
    private const SUFFIXES = [
        'ami',
        'ach',
        'iem',
        'owi',
        'ego',
        'emu',
        'ych',
        'imi',
        'ow',
        'om',
        'em',
        'ie',
        'y',
        'i',
        'a',
        'e',
        'u',
        'o',
    ];

    public function __construct(private Catalog $catalog) {}

    public static function normalize(string $text): string
    {
        $folded = Catalog::fold($text);
        $cleaned = preg_replace('/[^a-z0-9]+/', ' ', $folded);

        return trim($cleaned ?? '');
    }

    /** @return list<string> */
    public static function stemTokens(string $text): array
    {
        $normalized = self::normalize($text);
        if ($normalized === '') {
            return [];
        }

        $parts = explode(' ', $normalized);
        $tokens = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $tokens[] = self::stemToken($part);
        }

        return $tokens;
    }

    public static function stemToken(string $token): string
    {
        if (isset(self::TOKEN_CANONICAL[$token])) {
            return self::TOKEN_CANONICAL[$token];
        }

        foreach (self::SUFFIXES as $suffix) {
            $suffixLen = strlen($suffix);
            if (strlen($token) - $suffixLen >= 4 && str_ends_with($token, $suffix)) {
                return substr($token, 0, -$suffixLen);
            }
        }

        return $token;
    }

    /**
     * Wszystkie znormalizowane formy i synonimy dla jednego rekordu katalogu.
     *
     * @return list<string>
     */
    public static function aliasesForEntry(CatalogEntry $entry): array
    {
        $rawVariants = [$entry->name];

        if (str_contains($entry->name, '/')) {
            foreach (explode('/', $entry->name) as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $rawVariants[] = $trimmed;
                }
            }
        }

        if ($entry->nameLatin !== null && trim($entry->nameLatin) !== '') {
            $rawVariants[] = $entry->nameLatin;
        }

        if (in_array($entry->area, [Area::Equipment, Area::Care], true)) {
            $producer = trim($entry->fields['producent'] ?? '');
            $product = trim($entry->fields['produkt'] ?? '');
            if ($product !== '') {
                $rawVariants[] = $product;
            }
            if ($producer !== '' && $product !== '') {
                $rawVariants[] = $producer.' '.$product;
            }
        }

        $aliases = [];
        foreach ($rawVariants as $variant) {
            $norm = self::normalize($variant);
            if ($norm === '') {
                continue;
            }
            $aliases[$norm] = true;

            $words = explode(' ', $norm);
            $first = $words[0];
            if (isset(self::PLURAL_PREFIXES[$first])) {
                $rest = array_slice($words, 1);
                foreach (self::PLURAL_PREFIXES[$first] as $prefixVariant) {
                    if ($rest !== []) {
                        $aliases[$prefixVariant.' '.implode(' ', $rest)] = true;
                    } else {
                        $aliases[$prefixVariant] = true;
                    }
                }
            }
        }

        return array_keys($aliases);
    }

    /**
     * Buduje słownik synonimów dla paczki offline z istniejących rekordów.
     *
     * @param  list<CatalogEntry>  $entries
     * @return array<string, list<array{area: string, id: string, name: string}>>
     */
    public function buildDictionary(array $entries): array
    {
        /** @var array<string, array<string, array{area: string, id: string, name: string}>> $map */
        $map = [];

        foreach ($entries as $entry) {
            $targetKey = $entry->area->value.':'.$entry->id;
            $target = [
                'area' => $entry->area->value,
                'id' => $entry->id,
                'name' => $entry->name,
            ];

            foreach (self::aliasesForEntry($entry) as $alias) {
                $map[$alias][$targetKey] = $target;
            }
        }

        ksort($map);

        $result = [];
        foreach ($map as $alias => $targets) {
            $list = array_values($targets);
            usort($list, static fn (array $a, array $b): int => [$a['area'], $a['id']] <=> [$b['area'], $b['id']]);
            $result[$alias] = $list;
        }

        return $result;
    }

    /**
     * Dopasowuje frazę (nazwę polską, łacińską, ID, produkt lub formę odmienioną) do rekordów aktywnej partii.
     *
     * @param  list<Area>|null  $areas
     * @return list<array{entry: CatalogEntry, confidence: float}>
     */
    public function matchEntries(string $phrase, ?array $areas = null, ?int $batch = null, int $limit = 5): array
    {
        $normalizedQuery = self::normalize($phrase);
        if ($normalizedQuery === '' || strlen($normalizedQuery) < 2) {
            return [];
        }

        $queryStems = self::stemTokens($normalizedQuery);
        if ($queryStems === []) {
            return [];
        }

        $targetAreas = $areas ?? [Area::Fauna, Area::Flora, Area::Equipment, Area::Care];
        $scored = [];

        foreach ($targetAreas as $area) {
            foreach ($this->catalog->snapshot($area, $batch) as $entry) {
                $confidence = $this->scoreEntry($entry, $normalizedQuery, $queryStems);
                if ($confidence !== null) {
                    $scored[] = [
                        'entry' => $entry,
                        'confidence' => $confidence,
                    ];
                }
            }
        }

        usort(
            $scored,
            static fn (array $a, array $b): int => [
                -$a['confidence'],
                Catalog::fold($a['entry']->name),
                $a['entry']->id,
            ] <=> [
                -$b['confidence'],
                Catalog::fold($b['entry']->name),
                $b['entry']->id,
            ],
        );

        return array_slice($scored, 0, max(1, $limit));
    }

    /**
     * Zwraca rekordy pasujące po synonimach i odmianach (do wzbogacenia wyszukiwarki).
     *
     * @param  list<Area>|null  $areas
     * @return list<CatalogEntry>
     */
    public function searchEntries(string $phrase, ?array $areas = null, ?int $batch = null, int $limit = 20): array
    {
        $matches = $this->matchEntries($phrase, $areas, $batch, $limit);

        return array_values(array_map(
            static fn (array $item): CatalogEntry => $item['entry'],
            array_filter($matches, static fn (array $item): bool => $item['confidence'] >= 0.75),
        ));
    }

    /**
     * @param  list<string>  $queryStems
     */
    private function scoreEntry(CatalogEntry $entry, string $normalizedQuery, array $queryStems): ?float
    {
        if (strtolower($entry->id) === $normalizedQuery) {
            return 1.0;
        }

        $aliases = self::aliasesForEntry($entry);
        $best = null;

        foreach ($aliases as $alias) {
            if ($alias === $normalizedQuery) {
                return 1.0;
            }

            $aliasStems = self::stemTokens($alias);
            if ($aliasStems === []) {
                continue;
            }

            if ($aliasStems === $queryStems) {
                $best = max($best ?? 0.0, 0.94);

                continue;
            }

            // Wszystkie rdzenie zapytania występują w aliasie (np. "bojownikiem" -> "bojownik syjamski")
            if ($this->allStemsPresent($queryStems, $aliasStems)) {
                $coverage = count($queryStems) / max(1, count($aliasStems));
                $score = count($queryStems) >= 2
                    ? round(0.86 + min(0.06, $coverage * 0.06), 2)
                    : ($aliasStems[0] === $queryStems[0] ? 0.85 : 0.78);
                $best = max($best ?? 0.0, $score);

                continue;
            }

            // Wszystkie rdzenie zapytania pasują jako prefiksy słów aliasu (min. 4 znaki)
            if ($this->allStemsPrefixMatch($queryStems, $aliasStems)) {
                $best = max($best ?? 0.0, 0.76);
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $needle
     * @param  list<string>  $haystack
     */
    private function allStemsPresent(array $needle, array $haystack): bool
    {
        foreach ($needle as $token) {
            if (! in_array($token, $haystack, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $needle
     * @param  list<string>  $haystack
     */
    private function allStemsPrefixMatch(array $needle, array $haystack): bool
    {
        foreach ($needle as $token) {
            if (strlen($token) < 4) {
                return false;
            }
            $matched = false;
            foreach ($haystack as $candidate) {
                if (str_starts_with($candidate, $token) || str_starts_with($token, $candidate)) {
                    if (min(strlen($candidate), strlen($token)) >= 4) {
                        $matched = true;
                        break;
                    }
                }
            }
            if (! $matched) {
                return false;
            }
        }

        return true;
    }
}
