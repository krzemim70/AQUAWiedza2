<?php

namespace App\Domain\KnowledgeBase\Data;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\KnowledgeBase\RecordSpecValidator;
use Carbon\CarbonInterface;

/** Zweryfikowana specyfikacja strukturalna rekordu katalogu dla innych modułów. */
final readonly class StructuredSpec
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public Area $area,
        public string $id,
        public SpecSourceKind $sourceKind,
        public ?string $sourceRef,
        public string $evidenceQuote,
        public ?string $ean,
        public array $attributes,
        public ?CarbonInterface $verifiedAt,
    ) {}

    /**
     * Zakres parametru dla fauny (ph, temp_c, kh, gh, no3, po4) albo null przy braku danych.
     *
     * @return array{min: float, max: float}|null
     */
    public function range(string $parameter): ?array
    {
        if ($this->area !== Area::Fauna) {
            return null;
        }
        $range = $this->attributes[$parameter] ?? null;

        return is_array($range) && isset($range['min'], $range['max'])
            ? ['min' => (float) $range['min'], 'max' => (float) $range['max']]
            : null;
    }

    public function minLiters(): ?float
    {
        if ($this->area !== Area::Fauna) {
            return null;
        }
        $value = $this->attributes['litraz_min'] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    public function adultSizeCm(): ?float
    {
        if ($this->area !== Area::Fauna) {
            return null;
        }
        $value = $this->attributes['wielkosc_cm'] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    public function minGroup(): ?int
    {
        if ($this->area !== Area::Fauna) {
            return null;
        }
        $value = $this->attributes['grupa_min'] ?? null;

        return is_int($value) ? $value : null;
    }

    public function diet(): ?string
    {
        if ($this->area !== Area::Fauna) {
            return null;
        }
        $value = $this->attributes['dieta'] ?? null;

        return is_string($value) && array_key_exists($value, RecordSpecValidator::FAUNA_DIETS) ? $value : null;
    }

    public function dietLabel(): ?string
    {
        $diet = $this->diet();

        return $diet === null ? null : (RecordSpecValidator::FAUNA_DIETS[$diet] ?? null);
    }

    /**
     * Przeciwwskazania preparatu z cytatami (każde: target + quote).
     *
     * @return list<array{target: string, quote: string}>
     */
    public function contraindications(): array
    {
        if ($this->area !== Area::Care) {
            return [];
        }
        $items = $this->attributes['contraindications'] ?? null;
        if (! is_array($items)) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['target'] ?? null) && is_string($item['quote'] ?? null)) {
                $result[] = ['target' => $item['target'], 'quote' => $item['quote']];
            }
        }

        return $result;
    }

    /**
     * Warianty opakowań preparatu z kodami EAN.
     *
     * @return list<array{ean: string, package_amount: float, unit: string, label: string}>
     */
    public function packages(): array
    {
        if ($this->area !== Area::Care) {
            return [];
        }
        $items = $this->attributes['packages'] ?? null;
        if (! is_array($items)) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (
                is_array($item)
                && is_string($item['ean'] ?? null)
                && (is_int($item['package_amount'] ?? null) || is_float($item['package_amount'] ?? null))
                && is_string($item['unit'] ?? null)
                && is_string($item['label'] ?? null)
            ) {
                $result[] = [
                    'ean' => $item['ean'],
                    'package_amount' => (float) $item['package_amount'],
                    'unit' => $item['unit'],
                    'label' => $item['label'],
                ];
            }
        }

        return $result;
    }
}
