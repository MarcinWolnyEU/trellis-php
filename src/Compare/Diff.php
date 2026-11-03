<?php

declare(strict_types=1);

namespace Trellis\Compare;

use stdClass;
use Trellis\Contract\HotspotIdentity;
use Trellis\Support\Json;

/**
 * Port of src/compare/diff.ts — pure metric and finding diffs (SPEC §9,
 * trellis-942c; per-basis split, trellis-bd0c): the value-level half of a
 * report comparison. Shared by the scored-basis report diff
 * ({@see Compare}) and the per-provider evidence diff ({@see Evidence}), so
 * both always classify and order identically.
 *
 * **Finding matching is conservative (SPEC §9).** Modern native hotspots
 * pair only on unique compatible scoped identities; explicit ambiguity never
 * falls back to kind+path. Historical hotspots and other kinds keep the
 * kind+path 1:1 fallback. Any n:m key group remains resolved + new, preserving
 * multiplicity. Persistent pairs retain unlimited line-shift tolerance.
 *
 * Pure functions over already-validated contract values — no I/O of any kind.
 *
 * Shapes (plain arrays, upstream key order):
 *
 * - `MetricSide` — `{state, value?}` (`value` present exactly when the metric
 *   carries one);
 * - `MetricDelta` — `{id, baseline: MetricSide|null, current: MetricSide|null,
 *   delta?}`: a side is `null` when the metric is absent from that report;
 *   `delta` (`current.value - baseline.value`, positive = more of the measured
 *   debt) exists only when both sides carry a value;
 * - `ScoreDelta` — `{baseline, current, delta}` (positive delta = regression);
 * - `PersistentFinding` — `{baseline, current, lineShift}` with
 *   `lineShift = current.range.start.line - baseline.range.start.line`;
 * - `FindingComparison` — `{new, resolved, persistent}`.
 */
final class Diff
{
    /**
     * One metric's state on one side of a comparison, or `null` when absent.
     *
     * @param array<string, mixed>|null $metric
     * @return array{state: string, value?: int|float}|null
     */
    public static function metricSide(?array $metric): ?array
    {
        if ($metric === null) {
            return null;
        }
        $result = ['state' => $metric['state']];
        if (array_key_exists('value', $metric)) {
            $result['value'] = $metric['value'];
        }

        return $result;
    }

    /**
     * Deterministic finding order: kind, then path, then start line.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function byLocation(array $a, array $b): int
    {
        return strcmp($a['kind'], $b['kind'])
            ?: strcmp($a['path'], $b['path'])
            ?: $a['range']['start']['line'] <=> $b['range']['start']['line'];
    }

    /**
     * A structured scoped key, historical fallback key, or explicit
     * non-matchability (`null`).
     *
     * @param array<string, mixed> $finding
     */
    private static function findingKey(array $finding): ?string
    {
        $identity = $finding['identity'] ?? null;
        if ($finding['kind'] !== 'complexity.hotspot' || $identity === null) {
            return $finding['kind'] . $finding['path'];
        }
        if ($identity['version'] !== HotspotIdentity::HOTSPOT_IDENTITY_VERSION || $identity['state'] !== 'identified') {
            return null;
        }
        $component = $identity['function'];

        return Json::encode([
            $identity['version'],
            $finding['kind'],
            $finding['path'],
            $identity['sourceSet'],
            array_map(
                static fn(array $scope): array => [$scope['kind'], $scope['name'], $scope['member']],
                array_values($identity['scopes']),
            ),
            [$component['kind'], $component['name'], $component['member']],
        ]);
    }

    /**
     * Partition by identity while preserving every explicitly ambiguous
     * occurrence (non-matchable findings go straight to resolved/new).
     *
     * @param list<array<string, mixed>> $baseline
     * @param list<array<string, mixed>> $current
     * @param array{new: list<array<string, mixed>>, resolved: list<array<string, mixed>>, persistent: list<array{baseline: array<string, mixed>, current: array<string, mixed>, lineShift: int}>} $result
     * @return array<string, array{baseline: list<array<string, mixed>>, current: list<array<string, mixed>>}>
     */
    private static function groupFindings(array $baseline, array $current, array &$result): array
    {
        $groups = [];
        foreach (['baseline' => $baseline, 'current' => $current] as $side => $list) {
            foreach ($list as $finding) {
                $id = self::findingKey($finding);
                if ($id === null) {
                    $result[$side === 'baseline' ? 'resolved' : 'new'][] = $finding;
                    continue;
                }
                $groups[$id] ??= ['baseline' => [], 'current' => []];
                $groups[$id][$side][] = $finding;
            }
        }

        return $groups;
    }

    /**
     * Classify with one-to-one pairing only; ambiguous groups never lose
     * multiplicity.
     *
     * @param list<array<string, mixed>> $baseline
     * @param list<array<string, mixed>> $current
     * @return array{new: list<array<string, mixed>>, resolved: list<array<string, mixed>>, persistent: list<array{baseline: array<string, mixed>, current: array<string, mixed>, lineShift: int}>}
     */
    public static function compareFindings(array $baseline, array $current): array
    {
        $result = ['new' => [], 'resolved' => [], 'persistent' => []];
        $groups = self::groupFindings(array_values($baseline), array_values($current), $result);
        foreach ($groups as ['baseline' => $before, 'current' => $after]) {
            if (count($before) === 1 && count($after) === 1) {
                $result['persistent'][] = [
                    'baseline' => $before[0],
                    'current' => $after[0],
                    'lineShift' => $after[0]['range']['start']['line'] - $before[0]['range']['start']['line'],
                ];
                continue;
            }
            // Ambiguous (n:m) groups are never silently paired (SPEC §9).
            array_push($result['resolved'], ...$before);
            array_push($result['new'], ...$after);
        }
        usort($result['new'], self::byLocation(...));
        usort($result['resolved'], self::byLocation(...));
        usort($result['persistent'], static fn(array $a, array $b): int => self::byLocation($a['current'], $b['current']));

        return $result;
    }

    /**
     * Per-metric deltas over the union of ids in two metric records, sorted by id.
     *
     * @param array<string, array<string, mixed>> $baseline
     * @param array<string, array<string, mixed>> $current
     * @return list<array<string, mixed>>
     */
    public static function compareMetricRecords(array $baseline, array $current): array
    {
        $ids = array_values(array_unique(array_map(
            'strval',
            [...array_keys($baseline), ...array_keys($current)],
        )));
        usort($ids, strcmp(...));

        return array_map(static function (string $id) use ($baseline, $current): array {
            $before = $baseline[$id] ?? null;
            $after = $current[$id] ?? null;
            $delta = [
                'id' => $id,
                'baseline' => self::metricSide($before),
                'current' => self::metricSide($after),
            ];
            if ($before !== null && $after !== null && array_key_exists('value', $before) && array_key_exists('value', $after)) {
                $delta['delta'] = $after['value'] - $before['value'];
            }

            return $delta;
        }, $ids);
    }

    /**
     * Per-metric deltas over the union of ids carried by two metric lists, sorted by id.
     *
     * @param list<array<string, mixed>> $baseline
     * @param list<array<string, mixed>> $current
     * @return list<array<string, mixed>>
     */
    public static function compareMetricValues(array $baseline, array $current): array
    {
        $record = static function (array $metrics): array {
            $byId = [];
            foreach ($metrics as $metric) {
                $byId[$metric['id']] = $metric;
            }

            return $byId;
        };

        return self::compareMetricRecords($record($baseline), $record($current));
    }

    /**
     * Per-metric deltas over the union of metric ids on either report, sorted by id.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return list<array<string, mixed>>
     */
    public static function compareMetrics(array $baseline, array $current): array
    {
        return self::compareMetricRecords(self::entries($baseline['metrics']), self::entries($current['metrics']));
    }

    /**
     * A map that may arrive as `stdClass` (a dumped value) as a plain array.
     *
     * @return array<string, mixed>
     */
    private static function entries(mixed $map): array
    {
        return $map instanceof stdClass ? get_object_vars($map) : (array) $map;
    }
}
