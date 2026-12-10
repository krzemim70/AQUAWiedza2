<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\CsvReader;
use App\Domain\KnowledgeBase\Data\SpecImportReport;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\TextNormalizer;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Importuje metadane zdjęć gatunków z pliku CSV jako niezweryfikowane (`verified=false`, `is_test=false`),
 * bez pobierania plików. Wymaga podania autora, licencji oraz URL licencji.
 */
class ImportPhotoMetadataFromCsv
{
    public function __construct(private SavePhoto $savePhoto) {}

    public function handle(User $actor, string $filePath, bool $dryRun = false): SpecImportReport
    {
        Gate::forUser($actor)->authorize('manage-knowledge');

        if (! is_file($filePath)) {
            throw new RuntimeException("Nie znaleziono pliku CSV ze zdjęciami: {$filePath}");
        }

        $fileName = basename($filePath);
        $parsed = CsvReader::read($filePath);

        $faunaIndex = $this->activeLatinNameIndex(Area::Fauna);
        $floraIndex = $this->activeLatinNameIndex(Area::Flora);

        /** @var array<string, true> $existingPairs */
        $existingPairs = [];
        foreach (Photo::query()->whereNotNull('url')->get(['record_id', 'url']) as $photo) {
            $existingPairs[$photo->record_id.'|'.$photo->url] = true;
        }

        $created = 0;
        $unchanged = 0;
        $skipped = 0;
        /** @var list<array{file: string, row: int, reason: string}> $skippedRows */
        $skippedRows = [];
        /** @var list<array{file: string, row: int, message: string}> $warningItems */
        $warningItems = [];

        foreach ($parsed['rows'] as $entry) {
            $rowNumber = $entry['row'];
            $row = $entry['data'];

            $type = mb_strtolower($row['typ'] ?? '');
            $index = match ($type) {
                Area::Fauna->value => $faunaIndex,
                Area::Flora->value => $floraIndex,
                default => null,
            };

            if ($index === null) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => "Nieobsługiwany typ obszaru: {$type}."];

                continue;
            }

            $latin = $row['nazwa_lac'] ?? '';
            if ($latin === '') {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Brak nazwy łacińskiej (nazwa_lac).'];

                continue;
            }

            $matches = $index[Catalog::fold($latin)] ?? [];
            if ($matches === []) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => "Nie znaleziono rekordu {$type} w aktywnej partii dla: {$latin}."];

                continue;
            }
            if (count($matches) > 1) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => "Niejednoznaczna nazwa łacińska w aktywnej partii: {$latin}."];

                continue;
            }

            $record = $matches[0];
            $csvKbId = $row['kb_id'] ?? '';
            if ($csvKbId !== '' && (string) $record->id !== $csvKbId) {
                $warningItems[] = [
                    'file' => $fileName,
                    'row' => $rowNumber,
                    'message' => "Niezgodność kb_id dla {$latin} ({$record->legacy_id}): w CSV {$csvKbId}, w bazie {$record->id}.",
                ];
            }

            $url = $row['url_pliku'] ?? '';
            if ($url === '') {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Brak adresu pliku zdjęcia (url_pliku).'];

                continue;
            }
            if (mb_strlen($url) > 512) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Adres url_pliku przekracza 512 znaków.'];

                continue;
            }

            $author = trim((string) preg_replace('/\R+/u', ' ', $row['autor'] ?? ''));
            if ($author === '') {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Brak autora zdjęcia (autor).'];

                continue;
            }
            if (mb_strlen($author) > 255) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Pole autora przekracza 255 znaków.'];

                continue;
            }

            $licenceName = $row['licencja'] ?? '';
            $licenceUrl = $row['url_licencji'] ?? '';
            if ($licenceName === '') {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Brak licencji zdjęcia (licencja).'];

                continue;
            }
            if ($licenceUrl === '') {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Brak adresu URL licencji (url_licencji).'];

                continue;
            }

            $licence = "{$licenceName} ({$licenceUrl})";
            if (mb_strlen($licence) > 255) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Pole licencji z adresem URL przekracza 255 znaków.'];

                continue;
            }

            $sourceUrl = $row['url_strony_commons'] ?? '';
            if ($sourceUrl !== '' && mb_strlen($sourceUrl) > 512) {
                $skipped++;
                $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => 'Adres strony źródłowej (url_strony_commons) przekracza 512 znaków.'];

                continue;
            }

            $notes = $row['uwagi'] ?? '';
            if ($notes !== '' && str_contains(Catalog::fold($notes), 'wybor automatyczny')) {
                $warningItems[] = [
                    'file' => $fileName,
                    'row' => $rowNumber,
                    'message' => "Wybór automatyczny dla {$record->legacy_id} ({$latin}): zweryfikuj zdjęcie wizualnie.",
                ];
            }

            $pairKey = $record->id.'|'.$url;
            if (isset($existingPairs[$pairKey])) {
                $unchanged++;

                continue;
            }

            if (! $dryRun) {
                try {
                    $this->savePhoto->handle($actor, $record, [
                        'url' => $url,
                        'source_url' => $sourceUrl !== '' ? $sourceUrl : null,
                        'author' => $author,
                        'licence' => $licence,
                        'verified' => false,
                        'is_test' => false,
                    ]);
                } catch (ValidationException $e) {
                    $skipped++;
                    $skippedRows[] = ['file' => $fileName, 'row' => $rowNumber, 'reason' => self::formatValidationErrors($e)];

                    continue;
                }
            }

            $existingPairs[$pairKey] = true;
            $created++;
        }

        return new SpecImportReport(
            created: $created,
            unchanged: $unchanged,
            skipped: $skipped,
            warnings: count($warningItems),
            skippedRows: $skippedRows,
            warningItems: $warningItems,
        );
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
}
