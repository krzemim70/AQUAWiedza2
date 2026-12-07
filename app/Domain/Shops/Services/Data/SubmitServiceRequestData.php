<?php

namespace App\Domain\Shops\Services\Data;

final readonly class SubmitServiceRequestData
{
    public function __construct(
        public int $serviceOfferId,
        public string $contactName,
        public ?string $contactEmail,
        public ?string $contactPhone,
        public string $city,
        public ?string $contactAddress = null,
        public ?string $preferredDate = null,
        public ?string $preferredTimeNote = null,
        public ?int $tankVolumeL = null,
        public ?string $description = null,
        public bool $dataConsent = false,
    ) {}
}
