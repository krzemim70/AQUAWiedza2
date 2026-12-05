<?php

namespace App\Domain\Aquarium\Data;

use App\Domain\Aquarium\CalculatorLimits;
use App\Domain\Aquarium\Calculators\TankVolume;
use App\Domain\KnowledgeBase\Models\Area;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SceneLayout
{
    public const VERSION = 2;

    /**
     * @param  array<string, int>  $quantities
     * @return array<string, mixed>
     */
    public static function validate(mixed $layout, ?int $liters, array $quantities, CalculatorLimits $limits): array
    {
        if (! is_array($layout) || ! in_array($layout['version'] ?? null, [1, self::VERSION], true)) {
            throw ValidationException::withMessages(['scene_layout' => 'Nieobsługiwana wersja układu sceny.']);
        }

        $number = static function (string $attribute, mixed $value, \Closure $fail): void {
            if ((! is_int($value) && ! is_float($value)) || ! is_finite($value)) {
                $fail('Wartość musi być skończoną liczbą.');
            }
        };
        $mode = data_get($layout, 'tankGeometry.mode');
        $shape = data_get($layout, 'tankGeometry.shape');
        $dimensions = $mode === 'dimensions'
            ? ($shape === 'cylinder' ? ['diameter', 'height'] : ['length', 'width', 'height'])
            : [];
        $fields = match ($mode) {
            'dimensions' => [...$dimensions, 'deduct'],
            'liters' => ['liters', 'deduct'],
            default => [],
        };

        $current = $layout['version'] === self::VERSION;
        $rules = [
            'scene_layout' => ['array:version,tankGeometry,camera,light,period,objects'.($current ? ',backdrop,ground' : '')],
            'scene_layout.tankGeometry' => ['required', 'array:'.implode(',', ['mode', 'shape', ...$fields])],
            'scene_layout.tankGeometry.mode' => ['required', 'string', 'in:band,liters,dimensions'],
            'scene_layout.tankGeometry.shape' => ['required', 'string', $mode === 'dimensions' ? 'in:cuboid,cylinder' : 'in:cuboid'],
            'scene_layout.camera' => ['required', 'string', 'in:front,perspective,top'],
            'scene_layout.light' => ['required', 'string', 'in:auto,day,night'],
            'scene_layout.period' => ['required', 'string', 'in:today,threeMonths,year'],
            'scene_layout.objects' => ['present', 'array', 'list', 'max:'.array_sum($quantities)],
            'scene_layout.objects.*' => ['required', 'array:instanceId,area,catalogId,x,z,rotationDeg'],
            'scene_layout.objects.*.instanceId' => ['required', 'string', 'max:64', 'distinct:strict'],
            'scene_layout.objects.*.area' => ['required', 'string', Rule::enum(Area::class)],
            'scene_layout.objects.*.catalogId' => ['required', 'string', 'max:64'],
            'scene_layout.objects.*.x' => ['required', $number, 'numeric', 'between:0,1'],
            'scene_layout.objects.*.z' => ['required', $number, 'numeric', 'between:0,1'],
            'scene_layout.objects.*.rotationDeg' => ['required', $number, 'numeric', 'between:0,360'],
        ];
        if ($current) {
            $rules['scene_layout.backdrop'] = ['required', 'array:kind,sides'];
            $rules['scene_layout.backdrop.kind'] = ['required', 'string', 'in:clear,black,navy,frosted'];
            $rules['scene_layout.backdrop.sides'] = ['present', 'boolean:strict'];
            $rules['scene_layout.ground'] = ['sometimes', 'required', 'string', 'in:sand,gravel'];
        }
        foreach ($dimensions as $dimension) {
            $rules['scene_layout.tankGeometry.'.$dimension] = [...$limits->rules('dimension_cm'), $number];
        }
        if ($mode === 'liters') {
            $rules['scene_layout.tankGeometry.liters'] = [...$limits->rules('volume_l'), $number];
        }
        if ($mode === 'dimensions' || $mode === 'liters') {
            $rules['scene_layout.tankGeometry.deduct'] = ['present', 'nullable', $number, 'numeric', 'between:0,'.$limits->max('volume_l')];
        }
        $validated = Validator::make(['scene_layout' => $layout], $rules)->validate()['scene_layout'];

        $geometry = $validated['tankGeometry'];
        $gross = match ($mode) {
            'band' => null,
            'liters' => (float) $geometry['liters'],
            default => $shape === 'cylinder'
                ? TankVolume::cylinder($geometry['diameter'], $geometry['height'])
                : TankVolume::cuboid($geometry['length'], $geometry['width'], $geometry['height']),
        };
        $deduct = $geometry['deduct'] ?? 0;
        if ($gross === null ? $liters !== null : ($deduct >= $gross || (int) round($gross - $deduct) !== $liters)) {
            throw ValidationException::withMessages(['scene_layout.tankGeometry' => 'Geometria sceny musi odpowiadać litrażowi planu.']);
        }

        foreach ($validated['objects'] as $index => $object) {
            $key = $object['area'].':'.$object['catalogId'];
            $field = "scene_layout.objects.$index";
            if (($quantities[$key] ?? 0) <= 0) {
                throw ValidationException::withMessages([$field => 'Obiekt musi odpowiadać pozycji planu i mieścić się w jej ilości.']);
            }
            $quantities[$key]--;
            if ($shape === 'cylinder' && ($object['x'] - 0.5) ** 2 + ($object['z'] - 0.5) ** 2 > 0.25) {
                throw ValidationException::withMessages([$field => 'Obiekt musi leżeć wewnątrz okrągłego dna.']);
            }
        }

        if ($current && $validated['backdrop']['kind'] === 'clear') {
            $validated['backdrop']['sides'] = false;
        }

        return $validated;
    }

    /** @param array<string, mixed>|null $layout */
    public static function unsupported(?array $layout): bool
    {
        return $layout !== null && ! in_array($layout['version'] ?? null, [1, self::VERSION], true);
    }
}
