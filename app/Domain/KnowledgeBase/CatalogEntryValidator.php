<?php

namespace App\Domain\KnowledgeBase;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\SaveCatalogEntryData;
use App\Domain\KnowledgeBase\Models\Area;
use Illuminate\Validation\ValidationException;

/** Walidacja i normalizacja rekordów katalogu spójna z regułami importu TSV i słownikami silnika doboru. */
final class CatalogEntryValidator
{
    /** @var list<string> */
    public const FAUNA_TYPES = ['Ryba', 'Skorupiak', 'Ślimak'];

    /** @var list<string> */
    public const FISH_SIZES = [
        'Nano (do 3 cm)',
        'Mała (3-5 cm)',
        'Średnia (5-10 cm)',
        'Duża (10-15 cm)',
        'B. duża (>15 cm)',
    ];

    /** @var list<string> */
    public const TEMPERATURES = [
        'Zimnolubne (poniżej 18)',
        'Grzałka sporadycznie (18-21,5)',
        'Grzałka często (22-25,5)',
        'Grzałka b. często (26-30)',
    ];

    /** @var list<string> */
    public const PH_BANDS = [
        'Woda kwaśna (poniżej 6.8)',
        'Woda obojętna (6.8 - 7.5)',
        'Woda zasadowa (powyżej 7.5)',
    ];

    /** @var list<string> */
    public const TEMPERAMENTS = [
        'Spokojny',
        'Umiarkowany',
        'Agresywny/Terytorialny',
    ];

    /** @var list<string> */
    public const ZONES = ['Dolna', 'Środkowa', 'Górna'];

    /** @var list<string> */
    public const TANK_SIZES = [
        'Nano (< 40L)',
        'Małe (40L - 100L)',
        'Średnie (101L - 250L)',
        'Duże (251L - 500L)',
        'Bardzo duże (> 500L)',
        'Wszystkie',
    ];

    /** @var list<string> */
    public const TANK_TYPES = [
        'Nano / Krewetkarium',
        'Ogólne / Towarzyskie',
        'Roślinne',
        'Biotop Twardowodny (Malawi/Tanganika)',
        'Specjalistyczne',
        'Wszystkie',
    ];

    /** @var list<string> */
    public const CO2_NEEDS = ['Zbędny', 'Wskazany', 'Niezbędny'];

    /**
     * @param  list<string>  $values
     * @return array<string, string>
     */
    public static function options(array $values): array
    {
        return array_combine($values, $values);
    }

    /**
     * @return array{
     *     legacy_id: string,
     *     name_pl: ?string,
     *     name_latin: ?string,
     *     product_name: ?string,
     *     fields: array<string, string>,
     *     tokens: array<string, list<string>>,
     *     search_text: string,
     *     label: string,
     *     description_body: ?string,
     *     description_source_ref: ?string
     * }
     */
    public function validateAndNormalize(SaveCatalogEntryData $data): array
    {
        $area = $data->area;
        $errors = [];

        $legacyId = trim($data->legacyId);
        $prefix = $area->prefix();
        if ($legacyId === '') {
            $errors['legacy_id'][] = 'Podaj identyfikator rekordu.';
        } elseif (preg_match('/^'.preg_quote($prefix, '/').'[0-9]{1,62}$/D', $legacyId) !== 1) {
            $errors['legacy_id'][] = "Identyfikator rekordu dla obszaru {$area->label()} musi zaczynać się od {$prefix} i zawierać wyłącznie cyfry (np. {$prefix}0001).";
        }

        $namePl = self::clean($data->namePl);
        $nameLatin = self::clean($data->nameLatin);
        $productName = self::clean($data->productName);

        $nameColumns = $area->nameColumns();
        if ($nameColumns['name_pl'] !== null) {
            if ($namePl === null) {
                $errors['name_pl'][] = 'Podaj nazwę polską rekordu.';
            } elseif (mb_strlen($namePl) > 255) {
                $errors['name_pl'][] = 'Nazwa polska może mieć maksymalnie 255 znaków.';
            }

            if ($nameLatin !== null && mb_strlen($nameLatin) > 255) {
                $errors['name_latin'][] = 'Nazwa łacińska może mieć maksymalnie 255 znaków.';
            }
            $productName = null;
        } else {
            if ($productName === null) {
                $errors['product_name'][] = 'Podaj nazwę produktu.';
            } elseif (mb_strlen($productName) > 255) {
                $errors['product_name'][] = 'Nazwa produktu może mieć maksymalnie 255 znaków.';
            }
            $namePl = null;
            $nameLatin = null;
        }

        $allowedHeaders = $area->headers();
        $freeText = $area->freeTextColumns();
        $row = [];
        foreach ($allowedHeaders as $header) {
            if ($header === 'id') {
                $row['id'] = $legacyId;

                continue;
            }
            if ($header === $nameColumns['name_pl']) {
                $row[$header] = $namePl ?? '';

                continue;
            }
            if ($header === $nameColumns['name_latin']) {
                $row[$header] = $nameLatin ?? '';

                continue;
            }
            if ($header === $nameColumns['product_name']) {
                $row[$header] = $productName ?? '';

                continue;
            }

            $raw = $data->fields[$header] ?? null;
            if (is_array($raw)) {
                $parts = [];
                foreach ($raw as $item) {
                    $cleaned = self::clean($item);
                    if ($cleaned !== null && ! in_array($cleaned, $parts, true)) {
                        $parts[] = $cleaned;
                    }
                }
                $value = implode(';', $parts);
            } else {
                $value = self::clean($raw) ?? '';
            }

            $maxLen = in_array($header, $freeText, true) ? 10000 : 500;
            if (mb_strlen($value) > $maxLen) {
                $errors["fields.{$header}"][] = "Pole {$header} może mieć maksymalnie {$maxLen} znaków.";
            }

            $row[$header] = $value;
        }

        $this->validateAreaBands($area, $row, $errors);

        $descriptionBody = self::clean($data->descriptionBody);
        if ($descriptionBody !== null && mb_strlen($descriptionBody) > 65000) {
            $errors['description_body'][] = 'Opis może mieć maksymalnie 65000 znaków.';
        }

        $descriptionSourceRef = self::clean($data->descriptionSourceRef);
        if ($descriptionSourceRef !== null && mb_strlen($descriptionSourceRef) > 500) {
            $errors['description_source_ref'][] = 'Źródło opisu może mieć maksymalnie 500 znaków.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $skip = [...array_filter($nameColumns), ...$freeText, 'id'];
        $tokens = [];
        foreach ($row as $header => $value) {
            if (! in_array($header, $skip, true)) {
                $tokens[$header] = array_values(array_filter(
                    array_map('trim', explode(';', $value)),
                    static fn (string $token): bool => $token !== '',
                ));
            }
        }

        $searchParts = [];
        foreach ($area->searchColumns() as $column) {
            $searchParts[] = $row[$column] ?? '';
        }
        $searchText = Catalog::fold(implode(' ', $searchParts));
        $label = $namePl ?? $productName ?? (string) $nameLatin;

        return [
            'legacy_id' => $legacyId,
            'name_pl' => $namePl,
            'name_latin' => $nameLatin,
            'product_name' => $productName,
            'fields' => $row,
            'tokens' => $tokens,
            'search_text' => $searchText,
            'label' => $label,
            'description_body' => $descriptionBody,
            'description_source_ref' => $descriptionSourceRef,
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, list<string>>  $errors
     */
    private function validateAreaBands(Area $area, array $row, array &$errors): void
    {
        if ($area === Area::Fauna) {
            self::checkSingle($row, 'Typ', self::FAUNA_TYPES, 'Wybierz poprawny typ organizmu (Ryba, Skorupiak lub Ślimak).', $errors);
            self::checkSingle($row, 'Wielkość', self::FISH_SIZES, 'Wybierz pasmo wielkości ryby z listy katalogu.', $errors);
            self::checkSingle($row, 'Temperatura', self::TEMPERATURES, 'Wybierz pasmo temperatury z listy katalogu.', $errors);
            self::checkMulti($row, 'pH', self::PH_BANDS, 'Wybierz pasma pH z listy katalogu.', $errors);
            self::checkSingle($row, 'Temperament', self::TEMPERAMENTS, 'Wybierz temperament z listy katalogu.', $errors);
            self::checkSingle($row, 'Strefa', self::ZONES, 'Wybierz strefę pływania z listy katalogu.', $errors);
            self::checkMulti($row, 'WielkośćAkwarium', self::TANK_SIZES, 'Wybierz pasma wielkości akwarium z listy katalogu.', $errors);
            self::checkMulti($row, 'TypAkwarium', self::TANK_TYPES, 'Wybierz typy akwarium z listy katalogu.', $errors);

            return;
        }

        if ($area === Area::Flora) {
            self::checkSingle($row, 'CO2', self::CO2_NEEDS, 'Wybierz zapotrzebowanie na CO2 z listy katalogu.', $errors);
            self::checkMulti($row, 'WielkośćAkwarium', self::TANK_SIZES, 'Wybierz pasma wielkości akwarium z listy katalogu.', $errors);
            self::checkMulti($row, 'TypAkwarium', self::TANK_TYPES, 'Wybierz typy akwarium z listy katalogu.', $errors);

            return;
        }

        if ($area === Area::Equipment) {
            self::checkMulti($row, 'WielkośćAkwarium', self::TANK_SIZES, 'Wybierz pasma wielkości akwarium z listy katalogu.', $errors);
            self::checkMulti($row, 'TypAkwarium', self::TANK_TYPES, 'Wybierz typy akwarium z listy katalogu.', $errors);

            return;
        }

        if ($area === Area::Decorations) {
            $kind = $row['rodzaj'] ?? '';
            if ($kind === '' || ! in_array($kind, Area::DECORATION_KINDS, true)) {
                $errors['fields.rodzaj'][] = 'Wybierz poprawny rodzaj dekoracji.';
            }
        }
    }

    /**
     * @param  array<string, string>  $row
     * @param  list<string>  $allowed
     * @param  array<string, list<string>>  $errors
     */
    private static function checkSingle(array $row, string $header, array $allowed, string $message, array &$errors): void
    {
        $value = $row[$header] ?? '';
        if ($value !== '' && ! in_array($value, $allowed, true)) {
            $errors["fields.{$header}"][] = $message;
        }
    }

    /**
     * @param  array<string, string>  $row
     * @param  list<string>  $allowed
     * @param  array<string, list<string>>  $errors
     */
    private static function checkMulti(array $row, string $header, array $allowed, string $message, array &$errors): void
    {
        $value = $row[$header] ?? '';
        if ($value === '') {
            return;
        }

        foreach (array_map('trim', explode(';', $value)) as $token) {
            if ($token !== '' && ! in_array($token, $allowed, true)) {
                $errors["fields.{$header}"][] = $message;

                return;
            }
        }
    }

    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $normalized = trim(TextNormalizer::normalize($value));

        return $normalized === '' ? null : $normalized;
    }
}
