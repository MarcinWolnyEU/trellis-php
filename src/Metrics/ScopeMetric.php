<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Contract `MetricValue` construction shared by the complexity and
 * duplication analyses — split from the ports of src/metrics/analyze.ts
 * ({@see Analyze}) and src/metrics/analyze-duplication.ts
 * ({@see AnalyzeDuplication}), which each carried an identical private copy
 * of these helpers. The graph and cycle analyses (`AnalyzeGraph`,
 * `AnalyzeCycles`) keep their own `stateAndValue()`: their values are always
 * measured, so they have no `not-applicable` state, and they spread the
 * state into metric literals they build themselves.
 *
 * State rules (SPEC §3.3): a reason makes a metric `incomplete`, carrying
 * the partial value when one was measured; without a reason a value is
 * `complete` and a missing value `not-applicable`. `value` and `reason` are
 * absent keys, never `null`, when not carried.
 */
final class ScopeMetric
{
    /**
     * Build one contract metric from a computed (nullable) value. Key order
     * follows upstream's construction: `id, unit, state, value?, reason?,
     * numerator?, denominator?, detail?`.
     *
     * @param array<string, mixed> $extra numerator/denominator/detail
     * @return array<string, mixed>
     */
    public static function metric(string $id, string $unit, int|float|null $value, ?string $reason, array $extra = []): array
    {
        return ['id' => $id, 'unit' => $unit] + self::stateAndValue($value, $reason) + $extra;
    }

    /**
     * The reason a scope whose files produced parse diagnostics carries only
     * partial values (SPEC §3.3, §5.1), null when none did.
     *
     * @param array<string, mixed> $scope a scope aggregate with `sourceSet` and `diagnosticFiles`
     */
    public static function diagnosticsReason(array $scope): ?string
    {
        $n = count($scope['diagnosticFiles']);

        return $n === 0
            ? null
            : "{$n} {$scope['sourceSet']} file(s) produced parse diagnostics; values are partial";
    }

    /**
     * One metric's state + optional value under the documented state rules.
     *
     * @return array<string, mixed>
     */
    private static function stateAndValue(int|float|null $value, ?string $reason): array
    {
        if ($reason !== null) {
            return $value === null
                ? ['state' => 'incomplete', 'reason' => $reason]
                : ['state' => 'incomplete', 'value' => $value, 'reason' => $reason];
        }

        return $value === null ? ['state' => 'not-applicable'] : ['state' => 'complete', 'value' => $value];
    }
}
