<?php

namespace App\Domain\Advisor\Data;

/** Zbudowana, niezmienna paczka bazy wiedzy offline wraz z metadanymi manifestu. */
final readonly class MobileBundleData
{
    public function __construct(
        public string $version,
        public string $variant,
        public ?int $batchId,
        public string $sha256,
        public int $sizeBytes,
        public string $generatedAt,
        public string $json,
    ) {}

    /** @return array<string, mixed> */
    public function manifest(?string $url = null): array
    {
        $data = [
            'version' => $this->version,
            'variant' => $this->variant,
            'batch_id' => $this->batchId,
            'size_bytes' => $this->sizeBytes,
            'sha256' => $this->sha256,
            'generated_at' => $this->generatedAt,
        ];

        if ($url !== null) {
            $data['url'] = $url;
        }

        return $data;
    }
}
