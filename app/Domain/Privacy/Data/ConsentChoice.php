<?php

namespace App\Domain\Privacy\Data;

/** Zapisany wybór zgody na ciasteczka z wersji ustawień. */
final readonly class ConsentChoice
{
    public function __construct(
        public string $version,
        public bool $personalization,
        public bool $marketing,
        public bool $statistics = false,
    ) {}

    public function toCookieValue(): string
    {
        return json_encode([
            'v' => $this->version,
            'p' => $this->personalization,
            'm' => $this->marketing,
            's' => $this->statistics,
        ], JSON_THROW_ON_ERROR);
    }

    public static function fromCookieValue(?string $raw, string $expectedVersion): ?self
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return null;
        }

        $version = $data['v'] ?? null;
        $personalization = $data['p'] ?? null;
        $marketing = $data['m'] ?? null;
        $statistics = $data['s'] ?? null;

        if (! is_string($version) || $version !== $expectedVersion) {
            return null;
        }

        if (! is_bool($personalization) || ! is_bool($marketing) || ! is_bool($statistics)) {
            return null;
        }

        return new self($version, $personalization, $marketing, $statistics);
    }
}
