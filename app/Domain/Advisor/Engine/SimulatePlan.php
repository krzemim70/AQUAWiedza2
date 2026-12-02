<?php

namespace App\Domain\Advisor\Engine;

final class SimulatePlan
{
    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>|null  $facts
     * @return list<array<string, mixed>>
     */
    public function handle(array $plan, string $period, ?array $facts): array
    {
        if ($facts === null) {
            return [];
        }

        $subjects = ['tank' => ['maturation' => null]];
        foreach ($plan['items'] ?? [] as $item) {
            $features = match ($item['area']) {
                'flora' => ['growth' => 'cm', 'zone' => null],
                'fauna' => ['population' => 'szt.', 'zone' => null, 'schooling' => null],
                default => [],
            };
            if ($features !== [] && $item['qty'] > 0) {
                $subjects[$item['area'].':'.$item['id']] = $features;
            }
        }

        $bySubject = [];
        foreach ($facts as $fact) {
            if (($plan['batchId'] ?? null) === $fact['batchId'] && $fact['period'] === $period) {
                $bySubject[$fact['subject']][$fact['feature']][] = $fact;
            }
        }

        $rows = [];
        foreach ($subjects as $subject => $features) {
            foreach ($features as $feature => $unit) {
                $rows[] = [
                    'subject' => $subject,
                    'feature' => $feature,
                    'unit' => $unit,
                    ...$this->evaluate($plan, $subject, $feature, $bySubject[$subject][$feature] ?? []),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $facts
     * @return array<string, mixed>
     */
    private function evaluate(array $plan, string $subject, string $feature, array $facts): array
    {
        if ($facts === []) {
            return $this->missing('noFact');
        }

        $initial = $plan['initial'][$subject] ?? [];
        $conditions = $plan['conditions'] ?? [];
        if (in_array($feature, ['growth', 'maturation'], true)
            && (! is_string($initial['stage'] ?? null) || mb_trim($initial['stage'], "\0\t\n\v\f\r \u{00A0}") === '')) {
            return $this->missing('initial');
        }
        if ($feature === 'growth' && (! $this->number($initial['size_cm'] ?? null) || $initial['size_cm'] <= 0)) {
            return $this->missing('initial');
        }

        if ($feature === 'population') {
            $count = $initial['count'] ?? null;
            if (! $this->number($count) || $count < 0 || $count >= 2 ** 53 || floor($count) !== (float) $count) {
                return $this->missing('initial');
            }
        }

        if ($feature === 'maturation') {
            foreach (['ammonia_mg_l', 'nitrite_mg_l'] as $key) {
                $measurement = $plan['observations'][$key] ?? null;
                if (! $this->number($measurement) || $measurement < 0) {
                    return $this->missing('conditions');
                }
                $conditions[$key] = $measurement;
            }
        }

        $matching = [];
        $conflicts = [];
        $initialMatches = false;
        foreach ($facts as $fact) {
            if (! $this->matches($initial, $fact['initial'])) {
                continue;
            }

            $initialMatches = true;
            if (! $this->matches($conditions, $fact['conditions'])) {
                continue;
            }

            if (($fact['conflicts'] ?? []) !== []) {
                foreach ($fact['conflicts'] as $conflict) {
                    $conflicts[$fact['id'].':'.$conflict['column']] = [
                        'factId' => $fact['id'],
                        'source' => $conflict['column'],
                        'quote' => $conflict['excerpt'],
                        'bandRange' => $conflict['bandRange'],
                    ];
                }

                continue;
            }
            $matching[] = $fact;
        }

        if ($conflicts !== []) {
            return $this->missing('conflict', array_values($conflicts));
        }
        if ($matching === []) {
            return $this->missing($initialMatches ? 'conditions' : 'initial');
        }

        $value = $matching[0]['value'];
        $evidence = array_map(static fn (array $fact): array => [
            'factId' => $fact['id'],
            'source' => $fact['source'],
            'quote' => $fact['quote'],
        ], $matching);
        foreach ($matching as $fact) {
            if (! $this->sameValue($fact['value'], $value)) {
                return $this->missing('conflict', $evidence);
            }
        }

        if ($feature === 'growth' && ! $this->hasScale($plan['scene_layout']['tankGeometry'] ?? [])) {
            return $this->missing('scale', $evidence);
        }

        return ['value' => $value, 'reason' => null, 'evidence' => $evidence];
    }

    /** @param array<string, mixed> $actual
     * @param  array<string, mixed>  $expected
     */
    private function matches(array $actual, array $expected): bool
    {
        foreach ($expected as $key => $constraint) {
            $value = $actual[$key] ?? null;
            if (is_array($constraint)) {
                if (! $this->number($value) || $value < $constraint['min'] || $value > $constraint['max']) {
                    return false;
                }
            } elseif ($this->number($constraint) ? (! $this->number($value) || $value != $constraint) : $value !== $constraint) {
                return false;
            }
        }

        return true;
    }

    private function sameValue(mixed $left, mixed $right): bool
    {
        if (is_array($left) && is_array($right)) {
            return $left['min'] == $right['min'] && $left['max'] == $right['max'];
        }

        return $left === $right;
    }

    /** @param array<string, mixed> $geometry */
    private function hasScale(array $geometry): bool
    {
        if (($geometry['mode'] ?? null) !== 'dimensions') {
            return false;
        }
        $fields = match ($geometry['shape'] ?? null) {
            'cuboid' => ['length', 'width', 'height'],
            'cylinder' => ['diameter', 'height'],
            default => [],
        };
        foreach ($fields as $field) {
            if (! $this->number($geometry[$field] ?? null) || $geometry[$field] <= 0) {
                return false;
            }
        }

        return $fields !== [];
    }

    private function number(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value);
    }

    /** @param list<array<string, mixed>> $evidence
     * @return array{value: null, reason: string, evidence: list<array<string, mixed>>}
     */
    private function missing(string $reason, array $evidence = []): array
    {
        return ['value' => null, 'reason' => $reason, 'evidence' => $evidence];
    }
}
