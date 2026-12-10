<?php

namespace App\Domain\Advisor\Data;

/**
 * Wynik deterministycznego parsowania zapytania tekstowego po polsku.
 * Nie zawiera surowej treści pytania i nie podlega zapisowi w bazie ani logach.
 */
final readonly class ParsedAssistantQuery
{
    /**
     * @param  array<string, mixed>  $query
     * @param  list<array{area: string, id: string, name: string, mention: string, confidence: float}>  $matchedRecords
     * @param  list<array{field: string, code: string, message: string, options?: list<string>}>  $ambiguities
     */
    public function __construct(
        public string $intent,
        public array $query,
        public array $matchedRecords = [],
        public array $ambiguities = [],
        public ?string $notice = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'intent' => $this->intent,
            'query' => $this->query,
            'matched_records' => $this->matchedRecords,
            'ambiguities' => $this->ambiguities,
            'notice' => $this->notice,
        ];
    }
}
