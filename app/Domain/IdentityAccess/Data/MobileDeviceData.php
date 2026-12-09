<?php

namespace App\Domain\IdentityAccess\Data;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

final readonly class MobileDeviceData
{
    public function __construct(
        public int $id,
        public string $name,
        public ?Carbon $createdAt,
        public ?Carbon $lastUsedAt,
        public bool $isCurrent,
    ) {}

    public static function fromToken(PersonalAccessToken $token, ?int $currentTokenId = null): self
    {
        $id = (int) $token->getKey();

        return new self(
            id: $id,
            name: (string) $token->name,
            createdAt: $token->created_at instanceof DateTimeInterface ? Carbon::instance($token->created_at) : null,
            lastUsedAt: $token->last_used_at instanceof DateTimeInterface ? Carbon::instance($token->last_used_at) : null,
            isCurrent: $currentTokenId !== null && $id === $currentTokenId,
        );
    }

    /** @return array<string, mixed> */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'created_at' => $this->createdAt?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'last_used_at' => $this->lastUsedAt?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'is_current' => $this->isCurrent,
        ];
    }
}
