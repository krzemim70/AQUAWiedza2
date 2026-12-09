<?php

namespace App\Domain\Aquarium\Data;

use App\Domain\Advisor\Engine\FishBand;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\Aquarium\Validation;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Validation\Rule;

/** Surowe wejście formularza zbiornika; wartości pasm to kody słowników Doradcy, pusty tekst = brak preferencji. */
final readonly class TankData
{
    public function __construct(
        public string $name,
        public string $type,
        public string $sizeBand = '',
        public ?string $fishSizeBand = null,
        public ?string $tempBand = null,
        public ?string $phBand = null,
        public ?string $notes = null,
        public int|float|string|null $volumeLiters = null,
        public bool $hasVolumeLiters = false,
    ) {}

    /**
     * Walidacja i kolumny do zapisu (puste pasma opcjonalne jako null).
     * Gdy podano litraż, pasmo wielkości wyliczane jest przez TankBand::forLiters().
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        /** @var array{min: int, max: int} $volumeBounds */
        $volumeBounds = app(Settings::class)->get(SettingKey::TankVolume);
        $volumeInput = match (true) {
            $this->volumeLiters === null => null,
            is_string($this->volumeLiters) => trim($this->volumeLiters) === '' ? null : trim($this->volumeLiters),
            default => $this->volumeLiters,
        };
        $hasVolumeValue = $volumeInput !== null;

        $input = [
            'name' => trim($this->name),
            'type' => $this->type,
            'size_band' => $this->sizeBand !== '' ? $this->sizeBand : null,
            'volume_liters' => $volumeInput,
            'fish_size_band' => $this->fishSizeBand ?: null,
            'temp_band' => $this->tempBand ?: null,
            'ph_band' => $this->phBand ?: null,
            'notes' => $this->notes === null || trim($this->notes) === '' ? null : trim($this->notes),
        ];

        $validated = Validation::validate($input, [
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::enum(TankType::class)],
            'volume_liters' => ['nullable', 'integer', 'min:'.$volumeBounds['min'], 'max:'.$volumeBounds['max']],
            'size_band' => [$hasVolumeValue ? 'nullable' : 'required', Rule::enum(TankBand::class)],
            'fish_size_band' => ['nullable', Rule::enum(FishBand::class)],
            'temp_band' => ['nullable', Rule::enum(TemperatureBand::class)],
            'ph_band' => ['nullable', Rule::enum(PhBand::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'name' => 'Nazwa',
            'type' => 'Typ akwarium',
            'volume_liters' => 'Litraż',
            'size_band' => 'Wielkość zbiornika',
            'fish_size_band' => 'Wielkość ryb',
            'temp_band' => 'Temperatura',
            'ph_band' => 'pH',
            'notes' => 'Notatka',
        ]);

        $liters = isset($validated['volume_liters']) ? (int) $validated['volume_liters'] : null;
        $sizeBand = $liters !== null
            ? TankBand::forLiters($liters)->value
            : (string) $validated['size_band'];

        $attributes = [
            'name' => (string) $validated['name'],
            'type' => (string) $validated['type'],
            'size_band' => $sizeBand,
            'fish_size_band' => $validated['fish_size_band'] ?? null,
            'temp_band' => $validated['temp_band'] ?? null,
            'ph_band' => $validated['ph_band'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ];

        if ($this->hasVolumeLiters || $liters !== null) {
            $attributes['volume_liters'] = $liters;
        }

        return $attributes;
    }
}
