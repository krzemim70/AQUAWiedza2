<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\CsvReader;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Data\SpecImportReport;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\KnowledgeBase\RecordSpecValidator;
use App\Domain\KnowledgeBase\TextNormalizer;
use App\Domain\Shops\EanNumber;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Importuje dane uzupełniające z plików `gatunki-zakresy.csv` i `produkty.csv` jako szkice (`draft`)
 * do ręcznej weryfikacji przez redakcję. Nie nadpisuje istniejących wpisów redakcji ani nie weryfikuje szkiców.
 *
 * @phpstan-type ImportState array{created: int, unchanged: int, skipped: int, skippedRows: list<array{file: string, row: int, reason: string}>, warningItems: list<array{file: string, row: int, message: string}>, skippedColumns: array<string, int>, seenRecordIds: array<int, SaveRecordSpecData>}
 */
class ImportSpecsFromCsv
{
    private const FAUNA_FILE = 'gatunki-zakresy.csv';

    private const PRODUCTS_FILE = 'produkty.csv';

    /** @var list<string> */
    private const MANUFACTURER_DOMAINS = ['tetra.net', 'sera.de', 'seachem.com'];

    public function __construct(
        private SaveRecordSpec $saveRecordSpec,
        private RecordSpecValidator $validator,
    ) {}

    public function handle(User $actor, string $dir, bool $dryRun = false): SpecImportReport
    {
        Gate::forUser($actor)->authorize('create', RecordSpec::class);

        if (! is_dir($dir)) {
            throw new RuntimeException("Nie znaleziono katalogu z plikami CSV: {$dir}");
        }

        $faunaPath = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.self::FAUNA_FILE;
        $productsPath = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.self::PRODUCTS_FILE;

        if (! is_file($faunaPath)) {
            throw new RuntimeException("Brak wymaganego pliku: {$faunaPath}");
        }
        if (! is_file($productsPath)) {
            throw new RuntimeException("Brak wymaganego pliku: {$productsPath}");
        }

        /** @var ImportState $state */
        $state = [
            'created' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'skippedRows' => [],
            'warningItems' => [],
            'skippedColumns' => [],
            'seenRecordIds' => [],
        ];

        $this->importFauna($actor, $faunaPath, $dryRun, $state);
        $this->importProducts($actor, $productsPath, $dryRun, $state);

        return new SpecImportReport(
            created: $state['created'],
            unchanged: $state['unchanged'],
            skipped: $state['skipped'],
            warnings: count($state['warningItems']),
            skippedRows: $state['skippedRows'],
            warningItems: $state['warningItems'],
            skippedColumns: $state['skippedColumns'],
        );
    }

    /** @param ImportState $state */
    private function importFauna(User $actor, string $path, bool $dryRun, array &$state): void
    {
        $parsed = CsvReader::read($path);
        $latinIndex = $this->activeLatinNameIndex(Area::Fauna);

        $rangeMap = [
            'temp_c' => ['temp_min', 'temp_max'],
            'ph' => ['ph_min', 'ph_max'],
            'gh' => ['gh_min', 'gh_max'],
            'kh' => ['kh_min', 'kh_max'],
        ];

        foreach ($parsed['rows'] as $entry) {
            $rowNumber = $entry['row'];
            $row = $entry['data'];

            $latin = $row['nazwa_lac'] ?? '';
            if ($latin === '') {
                $this->skip($state, self::FAUNA_FILE, $rowNumber, 'Brak nazwy łacińskiej (nazwa_lac).');

                continue;
            }

            $matches = $latinIndex[Catalog::fold($latin)] ?? [];
            if ($matches === []) {
                $this->skip($state, self::FAUNA_FILE, $rowNumber, "Nie znaleziono rekordu fauny w aktywnej partii dla: {$latin}.");

                continue;
            }
            if (count($matches) > 1) {
                $this->skip($state, self::FAUNA_FILE, $rowNumber, "Niejednoznaczna nazwa łacińska w aktywnej partii: {$latin}.");

                continue;
            }

            $record = $matches[0];
            $csvKbId = $row['kb_id'] ?? '';
            if ($csvKbId !== '' && (string) $record->id !== $csvKbId) {
                $this->warn(
                    $state,
                    self::FAUNA_FILE,
                    $rowNumber,
                    "Niezgodność kb_id dla {$latin} ({$record->legacy_id}): w CSV {$csvKbId}, w bazie {$record->id}.",
                );
            }

            $attributes = [];
            $decimalCommaError = null;
            foreach (['litraz_min', 'wielkosc_cm', 'grupa_min', 'dieta'] as $column) {
                if (($row[$column] ?? '') !== '') {
                    $attributes[$column] = $row[$column];
                    if ($column !== 'dieta' && str_contains($row[$column], ',')) {
                        $decimalCommaError = "Przecinek dziesiętny w kolumnie {$column} (wymagana kropka).";
                    }
                }
            }
            foreach ($rangeMap as $attr => [$minCol, $maxCol]) {
                $rawMin = $row[$minCol] ?? '';
                $rawMax = $row[$maxCol] ?? '';
                if ($rawMin === '' && $rawMax === '') {
                    continue;
                }
                if (str_contains($rawMin, ',')) {
                    $decimalCommaError = "Przecinek dziesiętny w kolumnie {$minCol} (wymagana kropka).";

                    break;
                }
                if (str_contains($rawMax, ',')) {
                    $decimalCommaError = "Przecinek dziesiętny w kolumnie {$maxCol} (wymagana kropka).";

                    break;
                }
                $attributes[$attr] = ['min' => $rawMin, 'max' => $rawMax];
            }

            if ($decimalCommaError !== null) {
                $this->skip($state, self::FAUNA_FILE, $rowNumber, $decimalCommaError);

                continue;
            }

            $urls = self::extractUniqueUrls([$row['zrodla'] ?? '']);
            $sourceRef = $urls === [] ? null : implode(' | ', $urls);
            if ($sourceRef !== null && mb_strlen($sourceRef) > 500) {
                $this->skip($state, self::FAUNA_FILE, $rowNumber, 'Referencja źródła (zrodla) przekracza 500 znaków.');

                continue;
            }

            $dto = new SaveRecordSpecData(
                recordId: $record->id,
                sourceKind: SpecSourceKind::Literature,
                sourceRef: $sourceRef,
                evidenceQuote: RecordSpecValidator::placeholderQuote($sourceRef),
                ean: null,
                attributes: $attributes,
            );

            $this->processSpec($actor, $record, $dto, self::FAUNA_FILE, $rowNumber, $dryRun, $state);
        }
    }

    /** @param ImportState $state */
    private function importProducts(User $actor, string $path, bool $dryRun, array &$state): void
    {
        $parsed = CsvReader::read($path);

        /** @var array<string, list<array{row: int, data: array<string, string>}>> $groups */
        $groups = [];
        foreach ($parsed['rows'] as $entry) {
            $rowNumber = $entry['row'];
            $row = $entry['data'];

            if (($row['kategoria'] ?? '') !== '') {
                $state['skippedColumns']['kategoria'] = ($state['skippedColumns']['kategoria'] ?? 0) + 1;
            }

            $kbId = $row['kb_id'] ?? '';
            if ($kbId === '') {
                $this->skip($state, self::PRODUCTS_FILE, $rowNumber, 'Produkt spoza bazy wiedzy (brak kb_id).');

                continue;
            }

            $groups[$kbId][] = $entry;
        }

        if ($groups === []) {
            return;
        }

        /** @var array<string, Record> $careRecords */
        $careRecords = Record::query()
            ->where('area', Area::Care->value)
            ->whereIn('legacy_id', array_keys($groups))
            ->get()
            ->keyBy('legacy_id')
            ->all();

        foreach ($groups as $kbId => $entries) {
            $firstRowNumber = $entries[0]['row'];
            $record = $careRecords[$kbId] ?? null;
            if ($record === null) {
                $this->skip($state, self::PRODUCTS_FILE, $firstRowNumber, "Nie znaleziono rekordu pielęgnacji o kb_id: {$kbId}.");

                continue;
            }

            if ($this->hasConflictingDosage($entries)) {
                $this->skip($state, self::PRODUCTS_FILE, $firstRowNumber, 'Sprzeczne dawki między wariantami.');

                continue;
            }

            $rawDose = $entries[0]['data']['dawka'] ?? '';
            $rawPerLiters = $entries[0]['data']['na_litry'] ?? '';
            $rawInterval = $entries[0]['data']['interwal_dni'] ?? '';

            if (str_contains($rawPerLiters, ',')) {
                $this->skip($state, self::PRODUCTS_FILE, $firstRowNumber, 'Przecinek dziesiętny w kolumnie na_litry (wymagana kropka).');

                continue;
            }
            if (str_contains($rawInterval, ',')) {
                $this->skip($state, self::PRODUCTS_FILE, $firstRowNumber, 'Przecinek dziesiętny w kolumnie interwal_dni (wymagana kropka).');

                continue;
            }

            $attributes = [];
            $doseFailedToParse = false;
            if ($rawDose !== '') {
                if (preg_match('/^\d+,\d+\s+/', $rawDose) === 1) {
                    $this->skip($state, self::PRODUCTS_FILE, $firstRowNumber, 'Przecinek dziesiętny w kolumnie dawka (wymagana kropka).');

                    continue;
                }

                $parsedDose = self::parseDose($rawDose);
                if ($parsedDose !== null) {
                    $attributes['dose_amount'] = $parsedDose['amount'];
                    $attributes['unit'] = $parsedDose['unit'];
                } else {
                    $doseFailedToParse = true;
                    $this->warn(
                        $state,
                        self::PRODUCTS_FILE,
                        $firstRowNumber,
                        "Nie udało się rozebrać dawki „{$rawDose}” dla {$kbId}; pominięto dawkę.",
                    );
                }
            }

            if ($rawPerLiters !== '' && ! $doseFailedToParse) {
                $attributes['dose_per_liters'] = $rawPerLiters;
            }

            if ($rawInterval !== '') {
                $attributes['interval_days'] = $rawInterval;
            }

            $packages = [];
            $primaryEan = null;
            $validRowCount = 0;
            $rawSources = [];

            foreach ($entries as $entry) {
                $rowNumber = $entry['row'];
                $row = $entry['data'];
                $rawUnit = $row['jednostka'] ?? '';
                $rawAmount = $row['ilosc'] ?? '';
                $label = $row['wariant'] ?? '';
                $ean = $row['ean'] ?? '';

                $mappedUnit = self::mapCsvUnit($rawUnit);
                if ($mappedUnit === null) {
                    $this->skip($state, self::PRODUCTS_FILE, $rowNumber, "Nieznana jednostka wariantu: {$rawUnit}.");

                    continue;
                }

                if (str_contains($rawAmount, ',')) {
                    $this->skip($state, self::PRODUCTS_FILE, $rowNumber, 'Przecinek dziesiętny w kolumnie ilosc (wymagana kropka).');

                    continue;
                }

                $validRowCount++;
                $rawSources[] = $row['zrodla'] ?? '';

                if ($ean === '') {
                    $this->warn(
                        $state,
                        self::PRODUCTS_FILE,
                        $rowNumber,
                        "Wariant „{$label}” dla {$kbId} nie ma kodu EAN; pominięto na liście packages.",
                    );

                    continue;
                }

                if (! EanNumber::isValidBarcode($ean)) {
                    $this->warn(
                        $state,
                        self::PRODUCTS_FILE,
                        $rowNumber,
                        "Kod EAN {$ean} dla {$kbId} ({$label}) ma nieprawidłową cyfrę kontrolną lub format.",
                    );
                }

                if ($primaryEan === null) {
                    $primaryEan = $ean;
                }

                $packages[] = [
                    'ean' => $ean,
                    'package_amount' => $rawAmount,
                    'unit' => $mappedUnit,
                    'label' => $label,
                ];
            }

            if ($validRowCount === 0) {
                continue;
            }

            if ($packages !== []) {
                $attributes['packages'] = $packages;
            }

            $urls = self::extractUniqueUrls($rawSources);
            [$sourceRef, $truncated] = self::joinUrlsUpToLimit($urls, 500);
            if ($truncated) {
                $this->warn(
                    $state,
                    self::PRODUCTS_FILE,
                    $firstRowNumber,
                    "Lista źródeł dla {$kbId} przekracza 500 znaków; skrócono do pierwszych mieszczących się adresów.",
                );
            }

            if ($urls !== [] && ! self::allManufacturerUrls($urls)) {
                $this->warn(
                    $state,
                    self::PRODUCTS_FILE,
                    $firstRowNumber,
                    "Źródła dla {$kbId} obejmują karty sklepów; zweryfikuj dawkę z etykietą producenta.",
                );
            }

            $dto = new SaveRecordSpecData(
                recordId: $record->id,
                sourceKind: SpecSourceKind::ManufacturerLabel,
                sourceRef: $sourceRef,
                evidenceQuote: RecordSpecValidator::placeholderQuote($sourceRef),
                ean: $primaryEan,
                attributes: $attributes,
            );

            $this->processSpec($actor, $record, $dto, self::PRODUCTS_FILE, $firstRowNumber, $dryRun, $state);
        }
    }

    /** @param ImportState $state */
    private function processSpec(
        User $actor,
        Record $record,
        SaveRecordSpecData $dto,
        string $file,
        int $rowNumber,
        bool $dryRun,
        array &$state,
    ): void {
        try {
            $normalized = $this->validator->validateAndNormalize(
                $record,
                $dto->sourceKind,
                $dto->sourceRef,
                $dto->evidenceQuote,
                $dto->ean,
                $dto->attributes,
            );
        } catch (ValidationException $e) {
            $this->skip($state, $file, $rowNumber, self::formatValidationErrors($e));

            return;
        }

        $existing = RecordSpec::query()->where('record_id', $record->id)->first();
        if ($existing !== null) {
            if ($this->isIdenticalToExisting($existing, $dto->sourceKind, $normalized)) {
                $state['unchanged']++;
            } else {
                $this->skip($state, $file, $rowNumber, 'Istnieje wpis redakcji, import nie nadpisuje.');
            }

            return;
        }

        if (isset($state['seenRecordIds'][$record->id])) {
            $previous = $state['seenRecordIds'][$record->id];
            $sameInBatch = $previous->sourceKind === $dto->sourceKind
                && $previous->sourceRef === $normalized['source_ref']
                && $previous->evidenceQuote === $normalized['evidence_quote']
                && $previous->ean === $normalized['ean']
                && self::canonicalize($previous->attributes) === self::canonicalize($normalized['attributes']);

            if ($sameInBatch) {
                $state['unchanged']++;
            } else {
                $this->skip($state, $file, $rowNumber, 'Zduplikowany rekord z innymi danymi w paczce CSV.');
            }

            return;
        }

        if (! $dryRun) {
            $this->saveRecordSpec->handle($actor, $dto);
        }

        $state['seenRecordIds'][$record->id] = new SaveRecordSpecData(
            recordId: $record->id,
            sourceKind: $dto->sourceKind,
            sourceRef: $normalized['source_ref'],
            evidenceQuote: $normalized['evidence_quote'],
            ean: $normalized['ean'],
            attributes: $normalized['attributes'],
        );
        $state['created']++;
    }

    /**
     * @param  array{source_ref: ?string, evidence_quote: string, ean: ?string, attributes: array<string, mixed>}  $normalized
     */
    private function isIdenticalToExisting(RecordSpec $existing, SpecSourceKind $sourceKind, array $normalized): bool
    {
        return $existing->source_kind === $sourceKind
            && $existing->source_ref === $normalized['source_ref']
            && $existing->evidence_quote === $normalized['evidence_quote']
            && $existing->ean === $normalized['ean']
            && self::canonicalize($existing->attributes) === self::canonicalize($normalized['attributes']);
    }

    /** @return array<string, list<Record>> */
    private function activeLatinNameIndex(Area $area): array
    {
        $entries = Entry::query()
            ->inActiveBatch()
            ->whereHas('record', fn ($q) => $q->where('area', $area->value))
            ->with('record')
            ->get();

        $index = [];
        foreach ($entries as $entry) {
            $latin = trim((string) ($entry->name_latin ?? ''));
            if ($latin === '') {
                continue;
            }
            $key = Catalog::fold(TextNormalizer::normalize($latin));
            if ($key === '') {
                continue;
            }
            $index[$key][] = $entry->record;
        }

        return $index;
    }

    /**
     * @param  list<array{row: int, data: array<string, string>}>  $entries
     */
    private function hasConflictingDosage(array $entries): bool
    {
        foreach (['dawka', 'na_litry', 'interwal_dni'] as $field) {
            $values = [];
            foreach ($entries as $entry) {
                $values[$entry['data'][$field] ?? ''] = true;
            }
            if (count($values) > 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array{amount: string, unit: string}|null */
    private static function parseDose(string $rawDose): ?array
    {
        if (preg_match('/^(\d+(?:\.\d+)?)\s+([^\s(]+)(?:\s*\([^)]*\))?$/u', $rawDose, $matches) !== 1) {
            return null;
        }

        $unit = self::mapCsvUnit($matches[2]);
        if ($unit === null) {
            return null;
        }

        return ['amount' => $matches[1], 'unit' => $unit];
    }

    private static function mapCsvUnit(string $rawUnit): ?string
    {
        return match (mb_strtolower(trim($rawUnit))) {
            'ml' => 'ml',
            'g' => 'g',
            'szt', 'szt.' => 'szt',
            'krople' => 'krople',
            default => null,
        };
    }

    /**
     * @param  list<string>  $rawSources
     * @return list<string>
     */
    private static function extractUniqueUrls(array $rawSources): array
    {
        $urls = [];
        foreach ($rawSources as $source) {
            foreach (explode('|', $source) as $part) {
                $url = trim($part);
                if ($url !== '' && ! in_array($url, $urls, true)) {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    /**
     * @param  list<string>  $urls
     * @return array{0: ?string, 1: bool}
     */
    private static function joinUrlsUpToLimit(array $urls, int $limit): array
    {
        $kept = [];
        $truncated = false;
        foreach ($urls as $url) {
            $candidate = $kept === [] ? $url : implode(' | ', [...$kept, $url]);
            if (mb_strlen($candidate) <= $limit) {
                $kept[] = $url;
            } else {
                $truncated = true;
            }
        }

        return [$kept === [] ? null : implode(' | ', $kept), $truncated];
    }

    /** @param list<string> $urls */
    private static function allManufacturerUrls(array $urls): bool
    {
        foreach ($urls as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            if (! is_string($host) || $host === '') {
                return false;
            }
            $hostLower = strtolower($host);
            $matchesManufacturer = false;
            foreach (self::MANUFACTURER_DOMAINS as $domain) {
                if ($hostLower === $domain || str_ends_with($hostLower, '.'.$domain)) {
                    $matchesManufacturer = true;

                    break;
                }
            }
            if (! $matchesManufacturer) {
                return false;
            }
        }

        return true;
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonicalize(...), $value);
    }

    private static function formatValidationErrors(ValidationException $e): string
    {
        $messages = [];
        foreach ($e->errors() as $fieldMessages) {
            foreach ($fieldMessages as $message) {
                if (! in_array($message, $messages, true)) {
                    $messages[] = $message;
                }
            }
        }

        return implode(' ', $messages);
    }

    /** @param ImportState $state */
    private function skip(array &$state, string $file, int $row, string $reason): void
    {
        $state['skipped']++;
        $state['skippedRows'][] = ['file' => $file, 'row' => $row, 'reason' => $reason];
    }

    /** @param ImportState $state */
    private function warn(array &$state, string $file, int $row, string $message): void
    {
        $state['warningItems'][] = ['file' => $file, 'row' => $row, 'message' => $message];
    }
}
