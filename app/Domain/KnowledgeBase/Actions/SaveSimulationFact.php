<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SimulationFact;
use App\Domain\KnowledgeBase\Models\SimulationFeature;
use App\Domain\KnowledgeBase\TextNormalizer;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveSimulationFact
{
    /** @param array<string, mixed> $data */
    public function handle(User $actor, array $data, ?SimulationFact $fact = null): SimulationFact
    {
        $gate = Gate::forUser($actor);
        $fact === null ? $gate->authorize('create', SimulationFact::class) : $gate->authorize('update', $fact);

        foreach (['source_ref', 'evidence_quote'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $data[$field] = mb_trim(TextNormalizer::normalize($data[$field]));
            }
        }

        $data = Validator::make($data, [
            'batch_id' => ['required', 'integer'],
            'entry_id' => ['nullable', 'integer'],
            'feature' => ['required', Rule::enum(SimulationFeature::class)],
            'period' => ['required', Rule::in(['today', 'threeMonths', 'year'])],
            'source_ref' => ['required', 'string', 'max:500'],
            'evidence_quote' => ['required', 'string', 'max:2000'],
            'stage' => ['nullable', 'string', 'max:160'],
            'min' => ['nullable', 'numeric'],
            'max' => ['nullable', 'numeric'],
            'conditions' => ['required', 'string', 'max:4000'],
            'initial' => ['required', 'string', 'max:4000'],
            'labels' => ['nullable', 'string', 'max:4000'],
            'revision' => [$fact === null ? 'nullable' : 'required', 'uuid'],
        ], [], [
            'batch_id' => 'partia', 'entry_id' => 'rekord', 'feature' => 'cecha', 'period' => 'okres',
            'source_ref' => 'źródło', 'evidence_quote' => 'cytat', 'stage' => 'wartość opisowa',
            'min' => 'wartość dolna', 'max' => 'wartość górna', 'conditions' => 'warunki', 'initial' => 'stan początkowy',
            'labels' => 'polskie etykiety pól',
        ])->validate();

        $feature = SimulationFeature::from($data['feature']);
        $conditions = $this->constraints($data['conditions'], 'conditions');
        $initial = $this->constraints($data['initial'], 'initial');
        $labels = $this->labels($data['labels'] ?? '{}', $conditions + $initial);
        $details = ['value' => $this->value($feature, $data), 'conditions' => $conditions, 'initial' => $initial];
        if ($labels !== []) {
            $details['labels'] = $labels;
        }

        if ($feature === SimulationFeature::Maturation && (
            ! $this->numericConstraint($conditions['ammonia_mg_l'] ?? null, min: 0)
            || ! $this->numericConstraint($conditions['nitrite_mg_l'] ?? null, min: 0)
        )) {
            throw ValidationException::withMessages(['conditions' => 'Podaj liczbowe kryteria pomiarów ammonia_mg_l i nitrite_mg_l dla opisanego etapu.']);
        }

        if (in_array($feature, [SimulationFeature::Growth, SimulationFeature::Maturation], true)
            && ! is_string($initial['stage'] ?? null)) {
            throw ValidationException::withMessages(['initial' => 'Podaj wyjściowe stadium w polu stage.']);
        }
        if ($feature === SimulationFeature::Growth && ! $this->numericConstraint($initial['size_cm'] ?? null, min: 0, exclusive: true)) {
            throw ValidationException::withMessages(['initial' => 'Podaj dodatnią wysokość początkową w centymetrach w polu size_cm.']);
        }
        if ($feature === SimulationFeature::Population && ! $this->numericConstraint($initial['count'] ?? null, min: 0, whole: true)) {
            throw ValidationException::withMessages(['initial' => 'Podaj początkową liczbę sztuk w polu count.']);
        }

        return DB::transaction(function () use ($actor, $data, $fact, $feature, $details): SimulationFact {
            if ($fact !== null) {
                $fact = SimulationFact::query()->lockForUpdate()->findOrFail($fact->id);
                if ($fact->revision !== $data['revision']) {
                    throw ValidationException::withMessages(['revision' => 'Treść lub akceptacja uległa zmianie. Otwórz formularz ponownie.']);
                }
            }

            $batch = Batch::query()->find((int) $data['batch_id']);
            if ($batch === null || ! in_array($batch->state, [Batch::ACTIVE, Batch::SUPERSEDED], true)) {
                throw ValidationException::withMessages(['batch_id' => 'Wybierz opublikowaną partię.']);
            }

            $entryId = $data['entry_id'] ?? null;
            $entry = $entryId === null ? null : Entry::query()->with('record')->inBatch($batch->id)->find((int) $entryId);
            if (($entryId !== null && $entry === null) || ! $feature->allows($entry?->record->area)) {
                throw ValidationException::withMessages(['entry_id' => 'Wybierz podmiot właściwy dla cechy i partii.']);
            }

            $fact ??= new SimulationFact;
            $fact->fill([
                'batch_id' => $batch->id,
                'entry_id' => $entry?->id,
                'feature' => $feature,
                'period' => $data['period'],
                'source_ref' => $data['source_ref'],
                'evidence_quote' => $data['evidence_quote'],
            ]);
            if ($fact->exists && ! $fact->isDirty() && $this->sameDetails($fact->details, $details)) {
                return $fact;
            }

            $event = $fact->exists ? 'updated' : 'created';
            $fact->fill([
                'details' => $details,
                'status' => RecordSpecStatus::Draft,
                'verified_by' => null,
                'verified_at' => null,
                'revision' => (string) Str::uuid(),
            ])->save();

            activity('catalog_simulation_facts')->performedOn($fact)->causedBy($actor)->event($event)
                ->withProperties(['revision' => $fact->revision])
                ->log('Zapisano szkic faktu symulacji.');

            return $fact;
        });
    }

    /** @param array<string, mixed> $data
     * @return string|array{min: float, max: float}
     */
    private function value(SimulationFeature $feature, array $data): string|array
    {
        if ($feature->unit() === null) {
            $value = mb_trim(TextNormalizer::normalize((string) ($data['stage'] ?? '')));
            if ($value === '') {
                throw ValidationException::withMessages(['stage' => 'Podaj udokumentowaną wartość lub etap.']);
            }

            return $value;
        }

        $min = isset($data['min']) ? (float) $data['min'] : null;
        $max = isset($data['max']) ? (float) $data['max'] : $min;
        if (! $this->numericConstraint(['min' => $min, 'max' => $max], min: 0, exclusive: $feature === SimulationFeature::Growth, whole: $feature === SimulationFeature::Population)) {
            throw ValidationException::withMessages(['min' => 'Podaj poprawną wartość lub przedział dla wybranej cechy.']);
        }

        return ['min' => $min, 'max' => $max];
    }

    /** @return array<string, mixed> */
    private function constraints(string $json, string $field): array
    {
        $object = json_decode($json);
        if (! $object instanceof \stdClass) {
            throw ValidationException::withMessages([$field => 'Wpisz obiekt JSON. Przy braku ograniczeń wpisz {}.']);
        }

        $constraints = [];
        foreach (get_object_vars($object) as $key => $expected) {
            $expected = $expected instanceof \stdClass ? get_object_vars($expected) : $expected;
            if (is_string($expected)) {
                $expected = mb_trim($expected);
            }
            if (! preg_match('/^[a-z][a-z0-9_]*$/D', $key) || ! (
                (is_string($expected) && $expected !== '')
                || is_bool($expected)
                || $this->numericConstraint($expected)
            )) {
                throw ValidationException::withMessages([$field => 'Użyj nazw pól małymi literami oraz wartości tekstowej, logicznej, liczbowej lub przedziału min i max.']);
            }

            $constraints[$key] = $expected;
        }

        ksort($constraints);

        return $constraints;
    }

    /**
     * @param  array<string, mixed>  $constraints
     * @return array<string, string>
     */
    private function labels(string $json, array $constraints): array
    {
        $object = json_decode($json);
        if (! $object instanceof \stdClass) {
            throw ValidationException::withMessages(['labels' => 'Wpisz obiekt JSON z polskimi nazwami pól.']);
        }

        $known = File::json(resource_path('js/creator/simulation-labels.json'));
        $custom = array_diff_key($constraints, $known);
        $labels = [];
        foreach (get_object_vars($object) as $key => $label) {
            if (! array_key_exists($key, $custom) || ! is_string($label) || mb_trim($label) === '' || mb_strlen($label) > 120) {
                throw ValidationException::withMessages(['labels' => 'Podaj polskie etykiety dodatkowych pól, każda do 120 znaków.']);
            }
            $labels[$key] = mb_trim($label);
        }
        $missing = array_diff_key($custom, $labels);
        if ($missing !== []) {
            throw ValidationException::withMessages(['labels' => 'Podaj polskie etykiety pól: '.implode(', ', array_keys($missing)).'.']);
        }
        ksort($labels);

        return $labels;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function sameDetails(array $left, array $right): bool
    {
        return json_encode(Arr::sortRecursive($left), JSON_THROW_ON_ERROR)
            === json_encode(Arr::sortRecursive($right), JSON_THROW_ON_ERROR);
    }

    private function numericConstraint(mixed $value, ?float $min = null, bool $exclusive = false, bool $whole = false): bool
    {
        if (is_array($value)) {
            return count($value) === 2
                && $this->number($value['min'] ?? null, $min, $exclusive, $whole)
                && $this->number($value['max'] ?? null, $min, $exclusive, $whole)
                && $value['min'] <= $value['max'];
        }

        return $this->number($value, $min, $exclusive, $whole);
    }

    private function number(mixed $value, ?float $min, bool $exclusive, bool $whole): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && abs($value) < 2 ** 53
            && ($min === null || ($exclusive ? $value > $min : $value >= $min))
            && (! $whole || floor($value) === (float) $value);
    }
}
