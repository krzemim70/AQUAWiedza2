<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Aquarium\Actions\CalculateDosage;
use App\Domain\Aquarium\Actions\CalculateRedfield;
use App\Domain\Aquarium\Actions\CalculateStocking;
use App\Domain\Aquarium\Actions\CalculateTankVolume;
use App\Domain\Aquarium\Actions\EstimateCo2;
use App\Domain\Aquarium\Data\CalculatorResult;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Deleguje obliczenia do istniejących kalkulatorów Aquarium i zwraca wynik wraz z jawną nazwą wzoru. */
class CalculatorApiController
{
    public function calculate(
        Request $request,
        string $name,
        ResolveAccess $resolveAccess,
        CalculateTankVolume $tankVolume,
        CalculateStocking $stocking,
        CalculateDosage $dosage,
        EstimateCo2 $estimateCo2,
        CalculateRedfield $redfield,
    ): JsonResponse {
        $user = MobileApiContext::optionalUser($request);
        $input = $request->all();

        try {
            return match ($name) {
                'volume' => $this->formatCalculatorResult(
                    'volume',
                    ($input['shape'] ?? 'cuboid') === 'cylinder'
                        ? 'Objętość walca (π × (średnica ÷ 2)² × wysokość ÷ 1000)'
                        : 'Objętość prostopadłościanu (długość × szerokość × wysokość ÷ 1000)',
                    $tankVolume->handle($user, $input),
                ),
                'stocking' => $this->formatCalculatorResult(
                    'stocking',
                    'Wskaźnik obsady (suma długości dorosłych ryb w cm ÷ litraż netto w l)',
                    $stocking->handle($user, $this->normalizeStockingInput($input)),
                ),
                'dosage' => $this->formatCalculatorResult(
                    'dosage',
                    'Proporcja dawkowania z etykiety (dawka × litraż ÷ litry z etykiety)',
                    $dosage->handle($user, $this->normalizeDosageInput($input)),
                ),
                'co2' => $this->formatCalculatorResult(
                    'co2',
                    'Przybliżenie CO2 ze wzoru węglanowego KH/pH (współczynnik × KH × 10^(7 - pH))',
                    $estimateCo2->handle($user, $input),
                ),
                'redfield' => $this->handleRedfield($request, $redfield, $resolveAccess),
                default => ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanego kalkulatora.'),
            };
        } catch (AuthorizationException $e) {
            if ($user === null) {
                return ApiError::response(
                    $request,
                    401,
                    'unauthenticated',
                    'Ten kalkulator wymaga zalogowania i ważnego tokenu aplikacji mobilnej.',
                );
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                $name === 'redfield' ? Feature::Redfield : Feature::Calculators,
                fallbackMessage: $e->getMessage(),
            );
        }
    }

    private function handleRedfield(
        Request $request,
        CalculateRedfield $redfield,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::optionalUser($request);
        if ($user === null) {
            return ApiError::response(
                $request,
                401,
                'unauthenticated',
                'Kalkulator Redfielda wymaga zalogowania i ważnego tokenu aplikacji mobilnej.',
            );
        }

        $rawNo3 = $request->input('no3', '');
        $rawPo4 = $request->input('po4', '');
        $no3 = is_scalar($rawNo3) ? (string) $rawNo3 : '';
        $po4 = is_scalar($rawPo4) ? (string) $rawPo4 : '';

        try {
            $result = $redfield->handle($user, $no3, $po4);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Redfield,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => [
                'calculator' => 'redfield',
                'formula_name' => 'Stosunek molowy Redfielda N:P ((NO3 ÷ 62,004) ÷ (PO4 ÷ 94,97))',
                'status' => 'ok',
                'value' => $result->molarRatio,
                'unit' => 'N:P',
                'molar_ratio' => $result->molarRatio,
                'mass_ratio' => $result->massRatio,
                'zone' => $result->zone->value,
                'zone_label' => $result->zone->label(),
                'signal' => $result->zone->signal(),
                'message' => $result->message,
                'steps' => [
                    'Stosunek molowy N:P = (NO3 ÷ 62,004) ÷ (PO4 ÷ 94,97) = '.CalculatorResult::fmt($result->molarRatio, 2),
                    'Stosunek masowy NO3:PO4 = '.CalculatorResult::fmt($result->massRatio, 2),
                ],
                'notes' => [
                    'Kalkulator przelicza wyłącznie stosunek wpisanych wartości NO3 i PO4 według mas molowych.',
                ],
            ],
        ]);
    }

    private function formatCalculatorResult(string $calculator, string $formulaName, CalculatorResult $result): JsonResponse
    {
        $details = [];
        foreach ($result->details as $key => $value) {
            if ($value instanceof TankBand) {
                $details[$key] = $value->value;
                $details[$key.'_label'] = $value->label();
            } else {
                $details[$key] = $value;
            }
        }

        return new JsonResponse([
            'data' => [
                'calculator' => $calculator,
                'formula_name' => $formulaName,
                'status' => $result->value === null ? 'brak danych' : 'ok',
                'value' => $result->value,
                'unit' => $result->unit,
                'steps' => $result->steps,
                'notes' => $result->notes,
                'details' => $details,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeStockingInput(array $input): array
    {
        if (! isset($input['volume']) && isset($input['volume_liters'])) {
            $input['volume'] = $input['volume_liters'];
        }

        foreach (['items', 'species', 'quantity', 'length'] as $key) {
            if (isset($input[$key]) && (! is_array($input[$key]) || count($input[$key]) > 30)) {
                throw ValidationException::withMessages([$key => 'Podaj tablicę o najwyżej 30 pozycjach.']);
            }
        }

        if (isset($input['items']) && is_array($input['items'])) {
            $species = [];
            $quantity = [];
            $length = [];
            foreach (array_values($input['items']) as $i => $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages(["items.$i" => 'Każda pozycja musi być obiektem.']);
                }
                foreach (['species', 'catalog_id', 'quantity', 'length', 'length_cm'] as $field) {
                    if (isset($row[$field]) && ! is_scalar($row[$field])) {
                        throw ValidationException::withMessages(["items.$i.$field" => 'Wartość musi być tekstem lub liczbą.']);
                    }
                }
                $species[$i] = $row['species'] ?? ($row['catalog_id'] ?? '');
                $quantity[$i] = $row['quantity'] ?? '';
                $length[$i] = $row['length'] ?? ($row['length_cm'] ?? '');
            }
            $input['species'] = $species;
            $input['quantity'] = $quantity;
            $input['length'] = $length;
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeDosageInput(array $input): array
    {
        if (! isset($input['dose']) && isset($input['dose_amount'])) {
            $input['dose'] = $input['dose_amount'];
        }
        if (! isset($input['label_volume']) && isset($input['dose_per_liters'])) {
            $input['label_volume'] = $input['dose_per_liters'];
        }
        if (! isset($input['volume']) && isset($input['volume_l'])) {
            $input['volume'] = $input['volume_l'];
        }

        return $input;
    }
}
