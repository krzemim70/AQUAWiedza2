<?php

namespace App\Domain\Notifications\Data;

/**
 * Typowane wejście do zmiany ustawień powiadomień użytkownika (web i API v1).
 */
final readonly class NotificationSettingsData
{
    /**
     * @param  array<string, array{email?: bool|null, push?: bool|null}>  $categories
     */
    public function __construct(
        public array $categories = [],
        public bool $hasQuietHoursEnabled = false,
        public bool $quietHoursEnabled = true,
        public bool $hasQuietHoursStart = false,
        public ?string $quietHoursStart = null,
        public bool $hasQuietHoursEnd = false,
        public ?string $quietHoursEnd = null,
        public bool $hasDailyLimit = false,
        public ?int $dailyLimit = null,
        public ?string $ip = null,
    ) {}
}
