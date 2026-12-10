<?php

namespace App\Livewire\Aquarium;

use App\Domain\Advisor\Engine\FishBand;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\CreateTank;
use App\Domain\Aquarium\Actions\DeleteTank;
use App\Domain\Aquarium\Actions\UpdateTank;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Tworzenie (bez id) i edycja zbiornika; walidacja i limit w akcjach domeny. */
class TankForm extends Component
{
    public const DEFAULT_NAME = 'Moje akwarium';

    #[Locked]
    public ?int $tankId = null;

    #[Locked]
    public bool $primarySubmit = true;

    public string $name = self::DEFAULT_NAME;

    public string $type = '';

    public string $volume_liters = '';

    public string $size_band = '';

    public string $fish_size_band = '';

    public string $temp_band = '';

    public string $ph_band = '';

    public string $notes = '';

    public bool $saved = false;

    /** @param  array<string, mixed>  $prefill */
    public function mount(?int $tankId = null, array $prefill = [], bool $primarySubmit = true): void
    {
        $this->tankId = $tankId;
        $this->primarySubmit = $primarySubmit;

        if ($tankId !== null) {
            $tank = app(Access::class)->tank(auth()->user(), $tankId);
            $this->fill([
                'name' => $tank->name,
                'type' => $tank->type->value,
                'volume_liters' => $tank->volume_liters !== null ? (string) $tank->volume_liters : '',
                'size_band' => $tank->getRawOriginal('size_band') ?? '',
                'fish_size_band' => $tank->getRawOriginal('fish_size_band') ?? '',
                'temp_band' => $tank->getRawOriginal('temp_band') ?? '',
                'ph_band' => $tank->getRawOriginal('ph_band') ?? '',
                'notes' => $tank->notes ?? '',
            ]);

            return;
        }

        $source = $prefill !== [] ? $prefill : request()->query->all();
        $this->applyPrefill($source);
    }

    public function save(CreateTank $create, UpdateTank $update): void
    {
        $this->saved = false;
        $data = new TankData(
            name: $this->name,
            type: $this->type,
            sizeBand: $this->size_band,
            fishSizeBand: $this->fish_size_band,
            tempBand: $this->temp_band,
            phBand: $this->ph_band,
            notes: $this->notes,
            volumeLiters: $this->volume_liters,
            hasVolumeLiters: true,
        );

        try {
            if ($this->tankId === null) {
                $tank = $create->handle(auth()->user(), $data);
                session()->flash('tank_created', true);
                $this->redirectRoute('aquarium.tank', ['tank' => $tank->id], navigate: true);

                return;
            }
            $updated = $update->handle(auth()->user(), $this->tankId, $data);
            $this->size_band = $updated->size_band !== null ? $updated->size_band->value : '';
            $this->volume_liters = $updated->volume_liters !== null ? (string) $updated->volume_liters : '';
            $this->saved = true;
            $this->dispatch('tank-updated');
        } catch (AuthorizationException $e) {
            $this->addError('form', $e->getMessage());
        }
    }

    public function delete(DeleteTank $delete): void
    {
        abort_if($this->tankId === null, 404);
        $delete->handle(auth()->user(), $this->tankId);
        $this->redirectRoute('aquarium.index', navigate: true);
    }

    public function render(): View
    {
        /** @var array{min: int, max: int} $volumeBounds */
        $volumeBounds = app(Settings::class)->get(SettingKey::TankVolume);
        $hasDetailValues = ($this->volume_liters === '' && $this->size_band !== '')
            || $this->fish_size_band !== ''
            || $this->temp_band !== ''
            || $this->ph_band !== ''
            || $this->notes !== '';

        $readOnly = false;
        $readOnlyMessage = '';
        if ($this->tankId !== null) {
            $user = auth()->user();
            $tank = app(Access::class)->tank($user, $this->tankId);
            $updateResponse = Gate::forUser($user)->inspect('update', $tank);
            $readOnly = ! $updateResponse->allowed();
            $readOnlyMessage = $updateResponse->message() ?? '';
        }

        return view('livewire.aquarium.tank-form', [
            'types' => TankType::cases(),
            'sizes' => TankBand::cases(),
            'fishSizes' => FishBand::cases(),
            'temps' => TemperatureBand::cases(),
            'phs' => PhBand::cases(),
            'volumeBounds' => $volumeBounds,
            'hasDetailValues' => $hasDetailValues,
            'readOnly' => $readOnly,
            'readOnlyMessage' => $readOnlyMessage,
        ]);
    }

    /** @param  array<string, mixed>  $source */
    private function applyPrefill(array $source): void
    {
        $name = $this->scalarPrefill($source, 'nazwa', 'name');
        if ($name !== null && trim($name) !== '') {
            $this->name = mb_substr(trim($name), 0, 100);
        }

        $type = $this->scalarPrefill($source, 'typ', 'type');
        if ($type !== null && TankType::tryFrom($type) !== null) {
            $this->type = $type;
        }

        $liters = $this->scalarPrefill($source, 'litry', 'volume_liters');
        if ($liters !== null) {
            $trimmed = trim($liters);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                /** @var array{min: int, max: int} $bounds */
                $bounds = app(Settings::class)->get(SettingKey::TankVolume);
                $numeric = (int) $trimmed;
                if ($numeric >= $bounds['min'] && $numeric <= $bounds['max']) {
                    $this->volume_liters = (string) $numeric;
                }
            }
        }

        $sizeBand = $this->scalarPrefill($source, 'wielkosc', 'size_band');
        if ($sizeBand !== null && TankBand::tryFrom($sizeBand) !== null) {
            $this->size_band = $sizeBand;
        }

        $fishBand = $this->scalarPrefill($source, 'ryby', 'fish_size_band');
        if ($fishBand !== null && FishBand::tryFrom($fishBand) !== null) {
            $this->fish_size_band = $fishBand;
        }

        $tempBand = $this->scalarPrefill($source, 'temperatura', 'temp_band');
        if ($tempBand !== null && TemperatureBand::tryFrom($tempBand) !== null) {
            $this->temp_band = $tempBand;
        }

        $phBand = $this->scalarPrefill($source, 'ph', 'ph_band');
        if ($phBand !== null && PhBand::tryFrom($phBand) !== null) {
            $this->ph_band = $phBand;
        }
    }

    /** @param  array<string, mixed>  $source */
    private function scalarPrefill(array $source, string $primary, string $fallback): ?string
    {
        $value = $source[$primary] ?? $source[$fallback] ?? null;

        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
