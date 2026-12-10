<?php

namespace App\Http;

/** Wybrana okolica użytkownika (miasto lub współrzędne z przeglądarki) wraz z promieniem. */
final readonly class UserLocation
{
    public function __construct(
        public string $source,
        public string $label,
        public ?string $city = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?int $radiusKm = null,
        public bool $unknown = false,
    ) {}

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }

    public function isBrowserCoords(): bool
    {
        return $this->source === 'coords';
    }

    public function chipLabel(): string
    {
        if ($this->radiusKm !== null && $this->hasCoordinates()) {
            return 'Twoja okolica: '.$this->label.', '.$this->radiusKm.' km';
        }

        return 'Twoja okolica: '.$this->label;
    }

    /** @return array{source: string, label: string, city: string|null, lat: float|null, lng: float|null, radius: int|null} */
    public function toSessionArray(): array
    {
        return [
            'source' => $this->source,
            'label' => $this->label,
            'city' => $this->city,
            'lat' => $this->latitude,
            'lng' => $this->longitude,
            'radius' => $this->radiusKm,
        ];
    }
}
