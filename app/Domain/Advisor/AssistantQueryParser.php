<?php

namespace App\Domain\Advisor;

use App\Domain\Advisor\Data\ParsedAssistantQuery;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\EanNumber;

/**
 * Deterministyczny parser regułowy zapytań po polsku.
 * Zamienia zdanie na ustrukturyzowany JSON jednej z 8 intencji z projektu (albo `unknown`),
 * dopasowuje rekordy z aktywnej partii katalogu oraz wskazuje braki i niejasności do doprecyzowania.
 * Nie wywołuje usług zewnętrznych i nie zapisuje treści zapytań w bazie ani logach.
 */
class AssistantQueryParser
{
    public const INTENT_STOCKING_ADVICE = 'dobor_obsady';

    public const INTENT_COMPATIBILITY = 'sprawdz_zgodnosc';

    public const INTENT_MEASUREMENT = 'pomiar';

    public const INTENT_SUPPLY = 'zapas';

    public const INTENT_REMINDER = 'przypomnienie';

    public const INTENT_CALCULATOR = 'kalkulator';

    public const INTENT_SEARCH = 'szukaj_produktu';

    public const INTENT_OUT_OF_SCOPE = 'poza_zakresem';

    public const INTENT_UNKNOWN = 'unknown';

    /** @var list<string> */
    private const MEDICAL_PATTERNS = [
        '/\bbiale\s+kropki\b/',
        '/\bbialy\s+nalot\b/',
        '/\bosp[aey]\s+rybi/',
        '/\bmartwic[aey]/',
        '/\bplesniaw/',
        '/\bgnici[ea]\s+pletw/',
        '/\bpuchlin[aey]/',
        '/\bwytrzeszcz/',
        '/\bposocznic/',
        '/\bgrzybic/',
        '/\bpasozyt/',
        '/\binfekcj/',
        '/\bzakazeni/',
        '/\bchorob/',
        '/\bchor[ae]\s+ryb/',
        '/\bryb[ay]\s+(?:chor|pad|zdych|umier|ma\s+biale|plywa\s+bokiem|lezy\s+na\s+dnie)/',
        '/\b(?:jaki|jakie|podac|podawac|dawka|dawkowanie)\s+lek/',
        '/\bczym\s+leczyc\b/',
        '/\bjak\s+leczyc\b/',
        '/\bleczeni[ea]\s+(?:ryb|chorob|ospy|plesniawki)/',
        '/\b(?:lek|leki|leku|lekow|lekiem|lekami)\b/',
        '/\b(?:antybiotyk|diagnoz)/',
    ];

    public function __construct(
        private Catalog $catalog,
        private StructuredSpecs $structuredSpecs,
        private CatalogSynonyms $synonyms,
    ) {}

    public function parse(string $rawText): ParsedAssistantQuery
    {
        $text = trim(preg_replace('/\s+/u', ' ', $rawText) ?? '');
        if ($text === '') {
            return $this->unknownResult();
        }

        $folded = Catalog::fold($text);

        // 1. Twarda blokada diagnoz i doboru leków (najwyższy priorytet).
        if ($this->isMedicalOrTreatment($folded)) {
            return new ParsedAssistantQuery(
                intent: self::INTENT_OUT_OF_SCOPE,
                query: [
                    'intent' => self::INTENT_OUT_OF_SCOPE,
                    'reason' => 'diagnosis_or_treatment',
                ],
                matchedRecords: [],
                ambiguities: [],
                notice: 'Brak danych w bazie Aikwarium. Aplikacja nie stawia diagnoz ani nie podaje dawek leków.',
            );
        }

        // 2. Przypomnienie / harmonogram prac.
        if ($this->isReminder($folded)) {
            return $this->parseReminder($folded);
        }

        // 3. Kalkulator (CO2, Redfield, litraż, dawkowanie).
        if ($this->isCalculator($folded)) {
            return $this->parseCalculator($folded);
        }

        // 4. Zapasy (skan/dodanie/sprawdzenie kiedy się skończy/zużycie/dokupienie).
        if ($this->isSupply($folded)) {
            return $this->parseSupply($text, $folded);
        }

        // 5. Zgodność gatunków („czy ... mogą być razem ...”).
        if ($this->isCompatibility($folded)) {
            return $this->parseCompatibility($text, $folded);
        }

        // 6. Dobór obsady / roślin / sprzętu.
        if ($this->isStockingAdvice($folded)) {
            return $this->parseStockingAdvice($folded);
        }

        // 7. Pomiar wody (jawne słowo pomiaru lub pary parametr + liczba).
        $readings = $this->extractMeasurementReadings($folded);
        if ($this->isMeasurement($folded, $readings)) {
            return $this->parseMeasurement($text, $folded, $readings);
        }

        // 8. Wyszukiwanie produktu lub gatunku w katalogu.
        $search = $this->tryParseSearch($text, $folded);
        if ($search !== null) {
            return $search;
        }

        return $this->unknownResult();
    }

    private function isMedicalOrTreatment(string $folded): bool
    {
        foreach (self::MEDICAL_PATTERNS as $pattern) {
            if (preg_match($pattern, $folded) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isReminder(string $folded): bool
    {
        return preg_match('/\b(przypominaj|przypomnij|przypomnieni|harmonogram|kalendarz)/', $folded) === 1;
    }

    private function parseReminder(string $folded): ParsedAssistantQuery
    {
        $isList = preg_match('/\b(pokaz|lista|jakie\s+mam|nadchodzace|zalegle)\b/', $folded) === 1
            && preg_match('/\b(przypominaj|przypomnij|ustaw|dodaj|utworz)\b/', $folded) !== 1;
        $action = $isList ? 'list' : 'create';

        $kind = match (true) {
            preg_match('/\bpodmian/', $folded) === 1 => 'water_change',
            preg_match('/\b(test|pomiar|badani|zmierz)/', $folded) === 1 => 'water_test',
            preg_match('/\b(filtr|plukani|czyszczeni)/', $folded) === 1 => 'filter_cleaning',
            preg_match('/\bnawoz/', $folded) === 1 => 'fertilization',
            $action === 'list' => null,
            default => 'other',
        };

        $intervalDays = null;
        if (preg_match('/\bco\s+(\d+)\s*dn/', $folded, $m) === 1) {
            $intervalDays = (int) $m[1];
        } elseif (preg_match('/\bco\s+(\d+)\s*tygodn/', $folded, $m) === 1) {
            $intervalDays = (int) $m[1] * 7;
        } elseif (preg_match('/\bco\s+tydzien\b/', $folded) === 1) {
            $intervalDays = 7;
        } elseif (preg_match('/\bco\s+miesiac\b/', $folded) === 1) {
            $intervalDays = 30;
        } elseif (preg_match('/\bcodziennie\b/', $folded) === 1) {
            $intervalDays = 1;
        }

        $dueInDays = null;
        if (preg_match('/\bza\s+(\d+)\s*dn/', $folded, $m) === 1) {
            $dueInDays = (int) $m[1];
        } elseif (preg_match('/\bza\s+tydzien\b/', $folded) === 1) {
            $dueInDays = 7;
        } elseif (preg_match('/\bjutro\b/', $folded) === 1) {
            $dueInDays = 1;
        } elseif (preg_match('/\bpojutrze\b/', $folded) === 1) {
            $dueInDays = 2;
        } elseif (preg_match('/\bdzis(iaj)?\b/', $folded) === 1) {
            $dueInDays = 0;
        } elseif ($intervalDays !== null) {
            $dueInDays = $intervalDays;
        }

        $ambiguities = [];
        if ($action === 'create' && $dueInDays === null) {
            $ambiguities[] = [
                'field' => 'due_in_days',
                'code' => 'missing_schedule',
                'message' => 'Podaj termin lub częstotliwość przypomnienia w dniach.',
            ];
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_REMINDER,
            query: [
                'intent' => self::INTENT_REMINDER,
                'action' => $action,
                'kind' => $kind,
                'due_in_days' => $dueInDays,
                'interval_days' => $intervalDays,
            ],
            matchedRecords: [],
            ambiguities: $ambiguities,
        );
    }

    private function isCalculator(string $folded): bool
    {
        if (preg_match('/\b(policz|oblicz|przelicz|kalkulator|redfield)/', $folded) === 1) {
            return true;
        }

        if (preg_match('/\b\d+(?:[.,]\d+)?\s*[x*]\s*\d+(?:[.,]\d+)?\s*[x*]\s*\d+(?:[.,]\d+)?/', $folded) === 1) {
            return true;
        }

        return preg_match('/\b(ile\s+co2|ile\s+litrow|jaki\s+litraz|objetosc\s+akwarium)\b/', $folded) === 1;
    }

    private function parseCalculator(string $folded): ParsedAssistantQuery
    {
        $dimensions = null;
        if (preg_match('/\b(\d+(?:[.,]\d+)?)\s*(?:cm)?\s*[x*]\s*(\d+(?:[.,]\d+)?)\s*(?:cm)?\s*[x*]\s*(\d+(?:[.,]\d+)?)\s*(?:cm)?\b/', $folded, $m) === 1) {
            $dimensions = [
                $this->toNumber($m[1]),
                $this->toNumber($m[2]),
                $this->toNumber($m[3]),
            ];
        }

        $kh = $this->extractSingleParam($folded, 'kh');
        $ph = $this->extractSingleParam($folded, 'ph');
        $no3 = $this->extractSingleParam($folded, 'no3');
        $po4 = $this->extractSingleParam($folded, 'po4');

        $doseAmount = null;
        $dosePerLiters = null;
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:ml|g|kropl[a-z]*|tabletk[a-z]*|miark[a-z]*)\s*(?:na|\/)\s*(\d+(?:[.,]\d+)?)\s*(?:l|litr[a-z]*)\b/', $folded, $m) === 1) {
            $doseAmount = $this->toNumber($m[1]);
            $dosePerLiters = $this->toNumber($m[2]);
        }

        $volumeL = $this->extractVolumeLiters($folded, excludeLiters: $dosePerLiters);

        $calcKind = match (true) {
            preg_match('/\bco2\b/', $folded) === 1 => 'co2',
            preg_match('/\bredfield/', $folded) === 1 || ($no3 !== null && $po4 !== null) => 'redfield',
            preg_match('/\bdawk/', $folded) === 1 || $doseAmount !== null => 'dosage',
            default => 'volume',
        };

        $ambiguities = [];
        if ($calcKind === 'co2' && ($kh === null || $ph === null)) {
            $ambiguities[] = [
                'field' => $kh === null ? 'kh' : 'ph',
                'code' => 'missing_calculator_input',
                'message' => 'Do oszacowania CO2 podaj jednocześnie KH i pH.',
            ];
        } elseif ($calcKind === 'redfield' && ($no3 === null || $po4 === null)) {
            $ambiguities[] = [
                'field' => $no3 === null ? 'no3' : 'po4',
                'code' => 'missing_calculator_input',
                'message' => 'Do obliczenia stosunku Redfielda podaj jednocześnie NO3 i PO4.',
            ];
        } elseif ($calcKind === 'volume' && $dimensions === null) {
            $ambiguities[] = [
                'field' => 'dimensions_cm',
                'code' => 'missing_calculator_input',
                'message' => 'Podaj wymiary zbiornika w centymetrach (np. 60x30x35 cm).',
            ];
        } elseif ($calcKind === 'dosage' && ($doseAmount === null || $volumeL === null)) {
            $ambiguities[] = [
                'field' => 'dose_amount',
                'code' => 'missing_calculator_input',
                'message' => 'Podaj dawkę z etykiety (np. 5 ml na 100 l) oraz litraż zbiornika.',
            ];
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_CALCULATOR,
            query: [
                'intent' => self::INTENT_CALCULATOR,
                'calc_kind' => $calcKind,
                'dimensions_cm' => $dimensions,
                'kh' => $kh,
                'ph' => $ph,
                'no3' => $no3,
                'po4' => $po4,
                'dose_amount' => $doseAmount,
                'dose_per_liters' => $dosePerLiters,
                'volume_l' => $volumeL,
            ],
            matchedRecords: [],
            ambiguities: $ambiguities,
        );
    }

    private function isSupply(string $folded): bool
    {
        return preg_match('/\b(zapas|szafk|skonczy|konczy\s+mi\s+sie|ile\s+zostalo|zastosowal|otworzyl|nowe\s+opakowani|uzupelnij\s+zapas|dokup)/', $folded) === 1;
    }

    private function parseSupply(string $text, string $folded): ParsedAssistantQuery
    {
        $action = match (true) {
            preg_match('/\b(dodaj|nowe\s+opakowani|otworzyl)/', $folded) === 1 => 'add',
            preg_match('/\b(zastosowal|uzyl|wlal|podal)/', $folded) === 1 => 'use',
            preg_match('/\b(uzupelnij|uzupelnienie)/', $folded) === 1 => 'restock',
            preg_match('/\b(dokup|kup|zamow)/', $folded) === 1 => 'buy',
            default => 'check',
        };

        $ean = $this->extractEan($folded);
        $packageAmount = null;
        $unit = null;
        if (preg_match('/\b(\d+(?:[.,]\d+)?)\s*(ml|g|szt\.?|kropl[a-z]*)\b/', $folded, $m) === 1) {
            $packageAmount = $this->toNumber($m[1]);
            $rawUnit = rtrim($m[2], '.');
            $unit = str_starts_with($rawUnit, 'kropl') ? 'krople' : $rawUnit;
        }

        $openedOn = null;
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $folded, $m) === 1) {
            $openedOn = $m[1];
        }

        $productMention = $ean !== null ? null : $this->extractSupplyProductMention($text);
        $matchedRecords = [];
        $ambiguities = [];

        if ($ean !== null) {
            if (! EanNumber::isValidBarcode($ean)) {
                $ambiguities[] = [
                    'field' => 'ean',
                    'code' => 'invalid_ean',
                    'message' => 'Podany kod kreskowy ma nieprawidłową cyfrę kontrolną.',
                ];
            } else {
                foreach ($this->structuredSpecs->findByEan($ean) as $spec) {
                    $entry = $this->catalog->find($spec->area, $spec->id);
                    if ($entry !== null) {
                        $matchedRecords[] = [
                            'area' => $entry->area->value,
                            'id' => $entry->id,
                            'name' => $entry->name,
                            'mention' => $ean,
                            'confidence' => 1.0,
                        ];
                    }
                }
            }
        } elseif ($productMention !== null) {
            $this->appendRecordMatches($productMention, [Area::Care, Area::Equipment], $matchedRecords, $ambiguities);
        } else {
            $ambiguities[] = [
                'field' => 'product_mention',
                'code' => 'missing_product',
                'message' => 'Podaj nazwę produktu lub zeskanuj kod kreskowy EAN.',
            ];
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_SUPPLY,
            query: [
                'intent' => self::INTENT_SUPPLY,
                'action' => $action,
                'ean' => $ean,
                'product_mention' => $productMention,
                'package_amount' => $packageAmount,
                'unit' => $unit,
                'opened_on' => $openedOn,
            ],
            matchedRecords: $matchedRecords,
            ambiguities: $ambiguities,
        );
    }

    private function extractSupplyProductMention(string $text): ?string
    {
        $cleaned = preg_replace('/[?!.,;]+/u', ' ', $text) ?? $text;
        $cleaned = preg_replace('/\b\d+(?:[.,]\d+)?\s*(?:ml|g|szt\.?|kropl\p{L}*)\b/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b\d{4}-\d{2}-\d{2}\b/u', ' ', $cleaned) ?? $cleaned;

        $stopWords = [
            'kiedy', 'czy', 'ile', 'skonczy', 'konczy', 'zostalo', 'mi', 'sie', 'dodaj', 'do',
            'zapasow', 'zapasu', 'zapas', 'sprawdz', 'zastosowalem', 'zastosowalam', 'otworzylem',
            'otworzylam', 'nowe', 'opakowanie', 'uzupelnij', 'dokup', 'kup', 'zamow', 'kod',
            'ean', 'moj', 'mojego', 'moim', 'uzdatniacz', 'uzdatniacza', 'nawoz', 'nawozu',
            'pokarm', 'pokarmu', 'karma', 'karmy', 'preparat', 'preparatu', 'test', 'testu',
            'butelka', 'butelki', 'szafce', 'szafki',
        ];
        $stopSet = array_flip($stopWords);

        $parts = preg_split('/\s+/u', trim($cleaned)) ?: [];
        $kept = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (isset($stopSet[Catalog::fold($part)])) {
                continue;
            }
            $kept[] = $part;
        }

        $mention = trim(implode(' ', $kept));

        return $mention !== '' ? $mention : null;
    }

    private function isCompatibility(string $folded): bool
    {
        return preg_match('/\b((?:mog[ae]|moze)\s+(?:byc|zyc)\s+razem|pasuj[ae]\s+do|zgodnosc|razem\s+z|w\s+jednym\s+akwarium|do\s+jednego\s+akwarium|dogadaj[ae]\s+sie)/', $folded) === 1;
    }

    private function parseCompatibility(string $text, string $folded): ParsedAssistantQuery
    {
        $volumeL = $this->extractVolumeLiters($folded);
        $phRaw = $this->extractPhValueOrRange($folded);
        $ph = is_array($phRaw) ? $phRaw[0] : $phRaw;
        $tempRaw = $this->extractTempValueOrRange($folded);
        $tempC = is_array($tempRaw) ? $tempRaw[0] : $tempRaw;
        $useActiveTank = preg_match('/\b(w\s+moim\s+(?:akwarium|zbiorniku)|do\s+mojego\s+(?:akwarium|zbiornika)|z\s+moja\s+obsada)\b/', $folded) === 1;

        $mentions = $this->extractSpeciesMentions($text);
        $matchedRecords = [];
        $ambiguities = [];

        foreach ($mentions as $mention) {
            $this->appendRecordMatches($mention, [Area::Fauna, Area::Flora], $matchedRecords, $ambiguities);
        }

        if ($mentions === []) {
            $ambiguities[] = [
                'field' => 'species_mentions',
                'code' => 'missing_species',
                'message' => 'Podaj nazwy gatunków do porównania zgodności.',
            ];
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_COMPATIBILITY,
            query: [
                'intent' => self::INTENT_COMPATIBILITY,
                'species_mentions' => $mentions,
                'volume_l' => $volumeL,
                'ph' => $ph,
                'temp_c' => $tempC,
                'use_active_tank' => $useActiveTank,
            ],
            matchedRecords: $matchedRecords,
            ambiguities: $ambiguities,
        );
    }

    /** @return list<string> */
    private function extractSpeciesMentions(string $text): array
    {
        $cleaned = mb_strtolower($text, 'UTF-8');
        $cleaned = preg_replace('/[?!.;]+/u', ' ', $cleaned) ?? $cleaned;

        // Usuwamy wyodrębnione wcześniej parametry zbiornika.
        $cleaned = preg_replace('/\bw\s+(?:akwarium\s+|zbiorniku\s+)?\d+\s*(?:l|litr\p{L}*)\b/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b\d+\s*(?:l|litr\p{L}*)\b/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b(?:przy\s+)?ph\s*(?:=|ok\.?)?\s*\d+(?:[.,]\d+)?/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b(?:temp\p{L}*\s*)?\d+(?:[.,]\d+)?\s*(?:°\s*c|st\.?\s*c?|stopn\p{L}*)/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b(?:w\s+moim|do\s+mojego)\s+(?:akwarium|zbiorniku)\b/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\bw\s+jednym\s+akwarium\b/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\bdo\s+jednego\s+akwarium\b/iu', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/^(?:czy|sprawd[zź]\s+zgodno[sś][cć]|zgodno[sś][cć])\s+/iu', '', trim($cleaned)) ?? $cleaned;

        $segments = preg_split(
            '/\s+(?:(?:mog[aąeę]|mo[zż]e)\s+(?:by[cć]|[zż]y[cć])\s+razem\s+z|pasuj[eą]\s+do|razem\s+z|oraz|i|z)\s+|\s*,\s*/iu',
            trim($cleaned),
        ) ?: [];

        $mentions = [];
        foreach ($segments as $segment) {
            $candidate = trim(preg_replace('/\s+/u', ' ', $segment) ?? '');
            $candidate = preg_replace('/\b(?:(?:mog[aąeę]|mo[zż]e)\s+(?:by[cć]|[zż]y[cć])|razem|pasuj[eą]|w\s+akwarium|w\s+zbiorniku)\b/iu', '', $candidate) ?? $candidate;
            $candidate = trim(preg_replace('/\s+/u', ' ', $candidate) ?? '');
            if ($candidate !== '' && mb_strlen($candidate, 'UTF-8') >= 2) {
                $mentions[] = $candidate;
            }
        }

        return array_slice(array_values(array_unique($mentions)), 0, 8);
    }

    private function isStockingAdvice(string $folded): bool
    {
        return preg_match('/\b(dobierz|dobor|obsad|jakie\s+(?:ryb|roslin|krewet|slimak|gatunk)|jaka\s+(?:ryb|roslin|obsad)|co\s+(?:moge\s+)?wpuscic|moge\s+wpuscic|polec\s+(?:ryb|roslin|gatunk))/', $folded) === 1;
    }

    private function parseStockingAdvice(string $folded): ParsedAssistantQuery
    {
        $area = match (true) {
            preg_match('/\b(roslin|flor|trawnik|mch|pierwszy\s+plan|drugi\s+plan)/', $folded) === 1 => 'flora',
            preg_match('/\b(filtr|grzalk|oswietleni|lamp|sprzet)/', $folded) === 1 => 'equipment',
            preg_match('/\b(nawoz|pokarm|uzdatniacz|preparat|pielegnacj)/', $folded) === 1 => 'care',
            preg_match('/\b(ryb|krewet|slimak|faun|gatunk|obsad|wpuscic)/', $folded) === 1 => 'fauna',
            default => null,
        };

        $volumeL = $this->extractVolumeLiters($folded);
        $ph = $this->extractPhValueOrRange($folded);
        $tempC = $this->extractTempValueOrRange($folded);

        $tankType = match (true) {
            preg_match('/\b(malawi|tanganik|twardowodn)/', $folded) === 1 => 'Biotop Twardowodny (Malawi/Tanganika)',
            preg_match('/\b(krewetkarium|nano)\b/', $folded) === 1 => 'Nano / Krewetkarium',
            preg_match('/\broslinn(e|ego|ym)\b/', $folded) === 1 => 'Roślinne',
            preg_match('/\b(towarzysk|ogoln)/', $folded) === 1 => 'Ogólne / Towarzyskie',
            preg_match('/\bspecjalistyczn/', $folded) === 1 => 'Specjalistyczne',
            default => null,
        };

        $excludeMentions = [];
        if (preg_match_all('/\b(?:bez|nie\s+chce|wyklucz|oprocz)\s+(co2|[a-z0-9]+)/', $folded, $matches) > 0) {
            foreach ($matches[1] as $rawExclude) {
                $item = trim($rawExclude);
                if ($item !== '' && ! in_array($item, $excludeMentions, true)) {
                    $excludeMentions[] = $item;
                }
            }
        }

        $ambiguities = [];
        if ($volumeL === null) {
            $ambiguities[] = [
                'field' => 'volume_l',
                'code' => 'missing_volume',
                'message' => 'Wybierz wielkość akwarium lub wskaż swój zbiornik, aby dobrać obsadę.',
                'options' => ['< 40 l', '40-100 l', '101-250 l', '251-500 l', '> 500 l'],
            ];
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_STOCKING_ADVICE,
            query: [
                'intent' => self::INTENT_STOCKING_ADVICE,
                'volume_l' => $volumeL,
                'ph' => $ph,
                'temp_c' => $tempC,
                'area' => $area,
                'tank_type' => $tankType,
                'exclude_mentions' => $excludeMentions,
            ],
            matchedRecords: [],
            ambiguities: $ambiguities,
        );
    }

    /**
     * @param  list<array{param: string, value: int|float}>  $readings
     */
    private function isMeasurement(string $folded, array $readings): bool
    {
        if ($readings !== []) {
            return true;
        }

        return preg_match('/\b(zmierzyl|pomiar|wyszlo|zapisz\s+(?:pomiar|wynik|ph|kh|gh|no3|no2|po4|nh4|temp))/', $folded) === 1;
    }

    /**
     * @param  list<array{param: string, value: int|float}>  $readings
     */
    private function parseMeasurement(string $text, string $folded, array $readings): ParsedAssistantQuery
    {
        $method = match (true) {
            preg_match('/\bpask/', $folded) === 1 => 'strip',
            preg_match('/\bkropel/', $folded) === 1 => 'drop',
            preg_match('/\b(miernik|phmetr|elektronicz|tds)/', $folded) === 1 => 'meter',
            preg_match('/\b(sond|czujnik|sensor)/', $folded) === 1 => 'sensor',
            default => null,
        };

        $tankMention = $this->extractTankMention($text);
        $ambiguities = [];

        if (count($readings) > 1) {
            $query = [
                'intent' => self::INTENT_MEASUREMENT,
                'readings' => $readings,
                'method' => $method,
                'tank_mention' => $tankMention,
            ];
        } elseif (count($readings) === 1) {
            $query = [
                'intent' => self::INTENT_MEASUREMENT,
                'param' => $readings[0]['param'],
                'value' => $readings[0]['value'],
                'method' => $method,
                'tank_mention' => $tankMention,
            ];
        } else {
            $param = $this->detectMentionedMeasurementParam($folded);
            $query = [
                'intent' => self::INTENT_MEASUREMENT,
                'param' => $param,
                'value' => null,
                'method' => $method,
                'tank_mention' => $tankMention,
            ];
            $ambiguities[] = [
                'field' => 'value',
                'code' => 'missing_measurement_value',
                'message' => 'Podaj wartość liczbową pomiaru do zapisania.',
            ];
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_MEASUREMENT,
            query: $query,
            matchedRecords: [],
            ambiguities: $ambiguities,
        );
    }

    /** @return list<array{param: string, value: int|float}> */
    private function extractMeasurementReadings(string $folded): array
    {
        $patterns = [
            'ph' => '/\bph\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'kh' => '/\bkh\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'gh' => '/\bgh\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'no3' => '/\b(?:no3|azotany)\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'po4' => '/\b(?:po4|fosforany)\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'no2' => '/\b(?:no2|azotyny)\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'nh4' => '/\b(?:nh4|nh3|amoniak)\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'ec_us_cm' => '/\b(?:ec|przewodnosc)\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
            'temp_c' => '/\b(?:temp(?:eratura)?)\s*(?:=|wynosi|wyszlo|to|:)?\s*(\d+(?:[.,]\d+)?)\b/',
        ];

        $found = [];
        foreach ($patterns as $param => $regex) {
            if (preg_match($regex, $folded, $m, PREG_OFFSET_CAPTURE) === 1) {
                $value = $this->toNumber((string) $m[1][0]);
                if ($param === 'ph' && ($value < 0 || $value > 14)) {
                    continue;
                }
                if ($param === 'temp_c' && ($value < 0 || $value > 50)) {
                    continue;
                }
                $found[] = [
                    'offset' => (int) $m[0][1],
                    'param' => $param,
                    'value' => $value,
                ];
            }
        }

        usort($found, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return array_map(
            static fn (array $item): array => [
                'param' => $item['param'],
                'value' => $item['value'],
            ],
            $found,
        );
    }

    private function detectMentionedMeasurementParam(string $folded): ?string
    {
        return match (true) {
            preg_match('/\bph\b/', $folded) === 1 => 'ph',
            preg_match('/\bkh\b/', $folded) === 1 => 'kh',
            preg_match('/\bgh\b/', $folded) === 1 => 'gh',
            preg_match('/\b(no3|azotany)\b/', $folded) === 1 => 'no3',
            preg_match('/\b(po4|fosforany)\b/', $folded) === 1 => 'po4',
            preg_match('/\b(no2|azotyny)\b/', $folded) === 1 => 'no2',
            preg_match('/\b(nh4|nh3|amoniak)\b/', $folded) === 1 => 'nh4',
            preg_match('/\b(ec|przewodnosc)\b/', $folded) === 1 => 'ec_us_cm',
            preg_match('/\btemp/', $folded) === 1 => 'temp_c',
            default => null,
        };
    }

    private function extractTankMention(string $text): ?string
    {
        if (preg_match('/\bw\s+(?:zbiorniku\s+|akwarium\s+)?([a-ząćęłńóśźż0-9][a-ząćęłńóśźż0-9 -]{1,40})/iu', $text, $m) !== 1) {
            return null;
        }

        $candidate = trim(preg_replace('/[?!.,;]+$/u', '', $m[1]) ?? '');
        $foldedCandidate = Catalog::fold($candidate);
        if (
            $candidate === ''
            || preg_match('/^\d+\s*(?:l|litr)/', $foldedCandidate) === 1
            || in_array($foldedCandidate, ['wodzie', 'kranie', 'tescie', 'testach', 'akwarium', 'zbiorniku'], true)
        ) {
            return null;
        }

        return mb_strtolower($candidate, 'UTF-8');
    }

    private function tryParseSearch(string $text, string $folded): ?ParsedAssistantQuery
    {
        $ean = $this->extractEan($folded);
        $explicitSearch = preg_match('/\b(szukam|znajdz|wyszukaj|pokaz|gdzie\s+kupic|czy\s+macie|katalog)/', $folded) === 1;
        $productKeyword = preg_match('/\b(grzalk|filtr|lamp|oswietleni|pokarm|nawoz|uzdatniacz|podloz|korzen|kamien|skal|testy\s+wody)/', $folded) === 1;

        $cleanedQuery = trim(preg_replace('/^(?:szukam|znajd[zź]|wyszukaj|poka[zż]|gdzie\s+kupi[cć]|czy\s+macie)\s+/iu', '', $text) ?? $text);
        $cleanedQuery = trim(preg_replace('/[?!.]+$/u', '', $cleanedQuery) ?? $cleanedQuery);

        $area = match (true) {
            preg_match('/\b(grzalk|filtr|lamp|oswietleni|sprzet)/', $folded) === 1 => 'equipment',
            preg_match('/\b(pokarm|nawoz|uzdatniacz|preparat|testy\s+wody)/', $folded) === 1 => 'care',
            preg_match('/\b(korzen|kamien|skal|podloz|dekoracj)/', $folded) === 1 => 'decorations',
            preg_match('/\b(roslin|flor)/', $folded) === 1 => 'flora',
            preg_match('/\b(ryb|krewet|slimak|faun)/', $folded) === 1 => 'fauna',
            default => null,
        };

        $matchedRecords = [];
        $ambiguities = [];

        if ($ean !== null) {
            if (! EanNumber::isValidBarcode($ean)) {
                $ambiguities[] = [
                    'field' => 'ean',
                    'code' => 'invalid_ean',
                    'message' => 'Podany kod kreskowy ma nieprawidłową cyfrę kontrolną.',
                ];
            } else {
                foreach ($this->structuredSpecs->findByEan($ean) as $spec) {
                    $entry = $this->catalog->find($spec->area, $spec->id);
                    if ($entry !== null) {
                        $matchedRecords[] = [
                            'area' => $entry->area->value,
                            'id' => $entry->id,
                            'name' => $entry->name,
                            'mention' => $ean,
                            'confidence' => 1.0,
                        ];
                    }
                }
            }

            return new ParsedAssistantQuery(
                intent: self::INTENT_SEARCH,
                query: [
                    'intent' => self::INTENT_SEARCH,
                    'query' => $ean,
                    'area' => $area,
                    'ean' => $ean,
                ],
                matchedRecords: $matchedRecords,
                ambiguities: $ambiguities,
            );
        }

        $searchAreas = $area !== null ? [Area::from($area)] : [Area::Fauna, Area::Flora, Area::Equipment, Area::Care];
        if ($cleanedQuery !== '') {
            $this->appendRecordMatches($cleanedQuery, $searchAreas, $matchedRecords, $ambiguities, requireHighConfidence: ! $explicitSearch && ! $productKeyword);
        }

        if (! $explicitSearch && ! $productKeyword && $matchedRecords === []) {
            return null;
        }

        return new ParsedAssistantQuery(
            intent: self::INTENT_SEARCH,
            query: [
                'intent' => self::INTENT_SEARCH,
                'query' => $cleanedQuery !== '' ? $cleanedQuery : $text,
                'area' => $area,
                'ean' => null,
            ],
            matchedRecords: $matchedRecords,
            ambiguities: $ambiguities,
        );
    }

    /**
     * @param  list<Area>  $areas
     * @param  list<array{area: string, id: string, name: string, mention: string, confidence: float}>  $matchedRecords
     * @param  list<array{field: string, code: string, message: string, options?: list<string>}>  $ambiguities
     */
    private function appendRecordMatches(
        string $mention,
        array $areas,
        array &$matchedRecords,
        array &$ambiguities,
        bool $requireHighConfidence = false,
    ): void {
        $matches = $this->synonyms->matchEntries($mention, $areas, limit: 5);
        if ($requireHighConfidence) {
            $matches = array_values(array_filter(
                $matches,
                static fn (array $item): bool => $item['confidence'] >= 0.85,
            ));
        }

        if ($matches === []) {
            if (! $requireHighConfidence) {
                $ambiguities[] = [
                    'field' => 'matched_records',
                    'code' => 'unresolved_mention',
                    'message' => "Nie znaleziono rekordu w bazie wiedzy dla frazy „{$mention}”.",
                ];
            }

            return;
        }

        $topConfidence = $matches[0]['confidence'];
        $tiedTop = array_values(array_filter(
            $matches,
            static fn (array $item): bool => abs($item['confidence'] - $topConfidence) < 0.001,
        ));

        if (count($tiedTop) === 1 && $topConfidence >= 0.85) {
            $best = $tiedTop[0];
            $matchedRecords[] = [
                'area' => $best['entry']->area->value,
                'id' => $best['entry']->id,
                'name' => $best['entry']->name,
                'mention' => $mention,
                'confidence' => $best['confidence'],
            ];

            return;
        }

        foreach ($tiedTop as $candidate) {
            $matchedRecords[] = [
                'area' => $candidate['entry']->area->value,
                'id' => $candidate['entry']->id,
                'name' => $candidate['entry']->name,
                'mention' => $mention,
                'confidence' => $candidate['confidence'],
            ];
        }

        if (count($tiedTop) > 1) {
            $ambiguities[] = [
                'field' => 'matched_records',
                'code' => 'ambiguous_record',
                'message' => "Fraza „{$mention}” pasuje do kilku rekordów bazy wiedzy. Wybierz właściwy.",
                'options' => array_map(static fn (array $item): string => $item['entry']->name, $tiedTop),
            ];
        }
    }

    private function extractVolumeLiters(string $folded, int|float|null $excludeLiters = null): ?int
    {
        if (preg_match_all('/\b(\d{1,5})\s*(?:l|litr[a-z]*)\b/', $folded, $matches) === 0) {
            return null;
        }

        foreach ($matches[1] as $raw) {
            $value = (int) $raw;
            if ($value < 1 || $value > 50000) {
                continue;
            }
            if ($excludeLiters !== null && (float) $value === (float) $excludeLiters && count($matches[1]) > 1) {
                continue;
            }

            return $value;
        }

        return null;
    }

    /** @return int|float|array{0: int|float, 1: int|float}|null */
    private function extractPhValueOrRange(string $folded): int|float|array|null
    {
        if (preg_match('/\bph\s*(?:od\s*)?(\d+(?:[.,]\d+)?)\s*(?:do|-)\s*(\d+(?:[.,]\d+)?)\b/', $folded, $m) === 1) {
            $lo = $this->toNumber($m[1]);
            $hi = $this->toNumber($m[2]);
            if ($lo >= 0 && $hi <= 14 && $lo <= $hi) {
                return [$lo, $hi];
            }
        }

        $single = $this->extractSingleParam($folded, 'ph');
        if ($single !== null && $single >= 0 && $single <= 14) {
            return $single;
        }

        return null;
    }

    /** @return int|float|array{0: int|float, 1: int|float}|null */
    private function extractTempValueOrRange(string $folded): int|float|array|null
    {
        if (preg_match('/(?:temp[a-z]*\s+)?(?:od\s+)?(\d+(?:[.,]\d+)?)\s*(?:do|-)\s*(\d+(?:[.,]\d+)?)\s*(?:°\s*c|st\.?\s*c?|stopn[a-z]*|c\b)/', $folded, $m) === 1) {
            $lo = $this->toNumber($m[1]);
            $hi = $this->toNumber($m[2]);
            if ($lo >= 5 && $hi <= 45 && $lo <= $hi) {
                return [$lo, $hi];
            }
        }

        if (preg_match('/\btemp[a-z]*\s*(?:=|ok\.?)?\s*(\d+(?:[.,]\d+)?)\b/', $folded, $m) === 1) {
            $value = $this->toNumber($m[1]);
            if ($value >= 5 && $value <= 45) {
                return $value;
            }
        }

        if (preg_match('/\b(\d+(?:[.,]\d+)?)\s*(?:°\s*c|stopn[a-z]*)\b/', $folded, $m) === 1) {
            $value = $this->toNumber($m[1]);
            if ($value >= 5 && $value <= 45) {
                return $value;
            }
        }

        return null;
    }

    private function extractSingleParam(string $folded, string $param): int|float|null
    {
        if (preg_match('/\b'.preg_quote($param, '/').'\s*(?:=|ok\.?|to|:)?\s*(\d+(?:[.,]\d+)?)\b/', $folded, $m) === 1) {
            return $this->toNumber($m[1]);
        }

        return null;
    }

    private function extractEan(string $folded): ?string
    {
        if (preg_match('/\b(\d{13}|\d{12}|\d{8})\b/', $folded, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function toNumber(string $raw): int|float
    {
        $normalized = str_replace(',', '.', trim($raw));
        $float = (float) $normalized;

        return floor($float) === $float && ! str_contains($normalized, '.')
            ? (int) $normalized
            : $float;
    }

    private function unknownResult(): ParsedAssistantQuery
    {
        return new ParsedAssistantQuery(
            intent: self::INTENT_UNKNOWN,
            query: ['intent' => self::INTENT_UNKNOWN],
            matchedRecords: [],
            ambiguities: [[
                'field' => 'intent',
                'code' => 'unclear_intent',
                'message' => 'Nie udało się rozpoznać intencji. Doprecyzuj pytanie, wybierając np. dobór obsady, zgodność gatunków, zapis pomiaru, zapasy, przypomnienie, kalkulator lub wyszukiwanie w katalogu.',
                'options' => [
                    'Dobierz obsadę',
                    'Sprawdź zgodność',
                    'Zapisz pomiar',
                    'Zapasy',
                    'Przypomnienie',
                    'Kalkulator',
                    'Szukaj w katalogu',
                ],
            ]],
        );
    }
}
