<?php

namespace App\Domain\Advisor\Engine;

/** Rekord dowolnego z 5 obszarów katalogu dla silników SimilarRecords i ComplementaryRecords. */
final readonly class CatalogRecord
{
    /**
     * @param  array<string, string>  $fields
     * @param  array<string, list<string>>  $values
     */
    public function __construct(
        public CatalogArea $area,
        public string $id,
        public string $name,
        public ?string $latinName,
        public array $fields,
        public array $values = [],
        public ?string $description = null,
    ) {}

    public function raw(string $column): string
    {
        return trim($this->fields[$column] ?? '');
    }

    /** @return list<string> */
    public function tokens(string $column): array
    {
        if (isset($this->values[$column])) {
            return array_values(array_filter(
                array_map('trim', $this->values[$column]),
                static fn (string $v): bool => $v !== '',
            ));
        }

        $raw = $this->raw($column);
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(';', $raw)),
            static fn (string $v): bool => $v !== '',
        ));
    }
}
