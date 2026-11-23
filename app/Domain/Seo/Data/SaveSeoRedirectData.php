<?php

namespace App\Domain\Seo\Data;

use App\Models\User;

final readonly class SaveSeoRedirectData
{
    public function __construct(
        public User $actor,
        public string $sourcePath,
        public string $targetPath,
        public bool $active,
        public ?string $reason = null,
        public ?int $id = null,
    ) {}
}
