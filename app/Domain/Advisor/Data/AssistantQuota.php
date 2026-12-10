<?php

namespace App\Domain\Advisor\Data;

/** Bieżący stan dziennego limitu pytań Asystenta dla konta użytkownika. */
final readonly class AssistantQuota
{
    public function __construct(
        public int $used,
        public ?int $limit,
        public ?int $remaining,
        public bool $canQuery,
        public ?string $message = null,
    ) {}
}
