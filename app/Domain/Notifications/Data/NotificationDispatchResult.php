<?php

namespace App\Domain\Notifications\Data;

use Carbon\CarbonImmutable;

final readonly class NotificationDispatchResult
{
    public const SENT = 'sent';

    public const DELAYED = 'delayed';

    public const SKIPPED = 'skipped';

    public function __construct(
        public string $status,
        public ?string $reason = null,
        public ?CarbonImmutable $delayUntil = null,
    ) {}

    public static function sent(): self
    {
        return new self(self::SENT);
    }

    public static function delayed(CarbonImmutable $until): self
    {
        return new self(self::DELAYED, 'quiet_hours', $until);
    }

    public static function skipped(string $reason): self
    {
        return new self(self::SKIPPED, $reason);
    }

    public function isDispatched(): bool
    {
        return $this->status === self::SENT || $this->status === self::DELAYED;
    }

    public function isDelayed(): bool
    {
        return $this->status === self::DELAYED;
    }

    public function isSkipped(): bool
    {
        return $this->status === self::SKIPPED;
    }
}
