<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Contracts\Compatibility;
use App\Domain\Advisor\Engine\Compatibility\CheckRow;
use App\Domain\Advisor\Engine\Compatibility\CompatibilityReport;
use App\Domain\Advisor\Engine\Compatibility\Finding;
use App\Domain\Advisor\Engine\Compatibility\Severity;
use App\Domain\Advisor\Engine\Compatibility\StockLine;
use App\Domain\Advisor\Engine\Compatibility\TankContext;
use App\Domain\Advisor\Engine\Evidence;
use App\Domain\Advisor\Engine\GuideArea;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Aquarium\Actions\CheckLivestockFit;
use App\Domain\Aquarium\Data\LivestockData;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Deleguje kontrolę zgodności obsady i pasm zbiornika do silnika Advisor / CheckLivestockFit z dowodami Evidence. */
class AdvisorApiController
{
    public function check(
        Request $request,
        Compatibility $compatibility,
        CheckLivestockFit $checkLivestockFit,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        $decision = $resolveAccess->handle($user, Feature::CompatibilityCheck);
        if (! $decision->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::CompatibilityCheck);
        }

        /** @var array{tank_id?: int|null, species?: list<mixed>|null, items?: list<mixed>|null, size_band?: string|null, volume_liters?: int|null, tank_type?: string|null, temp_band?: string|null, ph_band?: string|null, co2_dosing?: bool|null, candidate?: mixed} $validated */
        $validated = $request->validate([
            'tank_id' => ['nullable', 'integer', 'min:1'],
            'species' => ['nullable', 'array', 'max:30'],
            'items' => ['nullable', 'array', 'max:30'],
            'size_band' => ['nullable', 'string', Rule::in(array_map(static fn (TankBand $b): string => $b->value, TankBand::cases()))],
            'volume_liters' => ['nullable', 'integer', 'min:1', 'max:50000'],
            'tank_type' => ['nullable', 'string', 'max:120'],
            'temp_band' => ['nullable', 'string', Rule::in(array_map(static fn (TemperatureBand $b): string => $b->value, TemperatureBand::cases()))],
            'ph_band' => ['nullable', 'string', Rule::in(array_map(static fn (PhBand $b): string => $b->value, PhBand::cases()))],
            'co2_dosing' => ['nullable', 'boolean'],
            'candidate' => ['nullable'],
        ]);

        if (isset($validated['tank_id'])) {
            $candidate = $this->parseLivestockCandidate($validated['candidate'] ?? null);
            try {
                $report = $checkLivestockFit->handle($user, (int) $validated['tank_id'], $candidate);
            } catch (AuthorizationException $e) {
                return MobileAquariumPayload::denyAccess(
                    $request,
                    $resolveAccess,
                    $user,
                    Feature::CompatibilityCheck,
                    fallbackMessage: $e->getMessage(),
                );
            }

            return new JsonResponse(['data' => $this->formatReport($report)]);
        }

        $rawItems = $validated['items'] ?? $validated['species'] ?? [];
        if ($rawItems === []) {
            throw ValidationException::withMessages([
                'species' => 'Podaj listę gatunków (`species` lub `items`) albo identyfikator zbiornika (`tank_id`).',
            ]);
        }

        $stock = $this->parseStockLines($rawItems);
        $candidateLine = $this->parseCandidateLine($validated['candidate'] ?? null);

        $sizeBand = match (true) {
            isset($validated['size_band']) && $validated['size_band'] !== '' => TankBand::from($validated['size_band']),
            isset($validated['volume_liters']) => TankBand::forLiters((int) $validated['volume_liters']),
            default => null,
        };
        $tempBand = isset($validated['temp_band']) && $validated['temp_band'] !== ''
            ? TemperatureBand::from($validated['temp_band'])
            : null;
        $phBand = isset($validated['ph_band']) && $validated['ph_band'] !== ''
            ? PhBand::from($validated['ph_band'])
            : null;
        $tankType = isset($validated['tank_type']) && trim($validated['tank_type']) !== ''
            ? trim($validated['tank_type'])
            : null;

        $context = new TankContext(
            size: $sizeBand,
            type: $tankType,
            temperature: $tempBand,
            ph: $phBand,
            co2Dosing: (bool) ($validated['co2_dosing'] ?? false),
        );

        $report = $compatibility->check($context, $stock, $candidateLine);

        return new JsonResponse(['data' => $this->formatReport($report)]);
    }

    /**
     * @param  list<mixed>  $rawItems
     * @return list<StockLine>
     */
    private function parseStockLines(array $rawItems): array
    {
        $lines = [];
        foreach ($rawItems as $index => $item) {
            $line = $this->parseSingleStockLine($item, "species.{$index}");
            if ($line !== null) {
                $lines[] = $line;
            }
        }

        if ($lines === []) {
            throw ValidationException::withMessages([
                'species' => 'Podaj co najmniej jeden poprawny identyfikator rekordu fauny lub flory.',
            ]);
        }

        return $lines;
    }

    private function parseCandidateLine(mixed $raw): ?StockLine
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return $this->parseSingleStockLine($raw, 'candidate');
    }

    private function parseSingleStockLine(mixed $item, string $field): ?StockLine
    {
        if (is_string($item)) {
            $id = strtoupper(trim($item));
            if ($id === '') {
                return null;
            }
            $this->assertIdLength($id, $field);
            $area = str_starts_with($id, 'FL') ? GuideArea::Flora : GuideArea::Fauna;

            return new StockLine($area, $id);
        }

        if (is_array($item)) {
            $rawId = $item['id'] ?? $item['catalog_id'] ?? null;
            if (! is_string($rawId) || trim($rawId) === '') {
                throw ValidationException::withMessages([$field => 'Każda pozycja musi zawierać identyfikator rekordu (`id`).']);
            }
            $id = strtoupper(trim($rawId));
            $this->assertIdLength($id, $field);
            $rawArea = $item['area'] ?? (str_starts_with($id, 'FL') ? 'flora' : 'fauna');
            if (! is_string($rawArea) || ! in_array($rawArea, ['fauna', 'flora'], true)) {
                throw ValidationException::withMessages([$field => 'Dozwolone obszary w kontroli zgodności to `fauna` i `flora`.']);
            }
            $qty = isset($item['quantity']) && is_numeric($item['quantity']) ? min(1000, max(1, (int) $item['quantity'])) : 1;

            return new StockLine(GuideArea::from($rawArea), $id, $qty);
        }

        throw ValidationException::withMessages([$field => 'Nieprawidłowy format pozycji obsady.']);
    }

    private function assertIdLength(string $id, string $field): void
    {
        if (strlen($id) > 64) {
            throw ValidationException::withMessages([$field => 'Identyfikator rekordu może mieć najwyżej 64 znaki.']);
        }
    }

    private function parseLivestockCandidate(mixed $raw): ?LivestockData
    {
        $line = $this->parseCandidateLine($raw);
        if ($line === null) {
            return null;
        }

        return new LivestockData(
            area: Area::from($line->area->value),
            catalogId: $line->id,
            quantity: $line->quantity,
        );
    }

    /** @return array<string, mixed> */
    private function formatReport(CompatibilityReport $report): array
    {
        $verdict = $report->verdict();

        return [
            'assessed' => $report->assessed,
            'verdict' => $verdict->value,
            'verdict_label' => $verdict->label(),
            'unknown_count' => $report->unknown,
            'counts' => [
                'conflict' => $report->count(Severity::Conflict),
                'warning' => $report->count(Severity::Warning),
                'info' => $report->count(Severity::Info),
            ],
            'findings' => array_map(
                static fn (Finding $finding): array => [
                    'key' => $finding->key(),
                    'check' => $finding->check->value,
                    'severity' => $finding->severity->value,
                    'ids' => $finding->ids,
                    'text' => $finding->text,
                    'evidence' => array_map(
                        static fn (Evidence $evidence): array => MobileAquariumPayload::evidence($evidence),
                        $finding->evidence,
                    ),
                ],
                $report->findings,
            ),
            'rows' => array_map(
                static fn (CheckRow $row): array => [
                    'check' => $row->check->value,
                    'checked' => $row->checked,
                    'no_data' => $row->noData,
                ],
                $report->rows,
            ),
        ];
    }
}
