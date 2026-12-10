<?php

namespace App\Domain\KnowledgeBase\Data;

/** Raport z importu danych uzupełniających (specyfikacji lub metadanych zdjęć) z plików CSV. */
final readonly class SpecImportReport
{
    /**
     * @param  list<array{file: string, row: int, reason: string}>  $skippedRows
     * @param  list<array{file: string, row: int, message: string}>  $warningItems
     * @param  array<string, int>  $skippedColumns
     */
    public function __construct(
        public int $created,
        public int $unchanged,
        public int $skipped,
        public int $warnings,
        public array $skippedRows = [],
        public array $warningItems = [],
        public array $skippedColumns = [],
    ) {}
}
