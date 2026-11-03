<?php

declare(strict_types=1);

namespace Trellis\Compare;

use stdClass;
use Trellis\Support\Num;

/**
 * Port of src/compare/policy.ts — failure-policy assessment over a §6.4
 * report (SPEC §6.5, §9, trellis-942c; provider-evidence requirements — SPEC
 * §16.3, plan `pl-43c5` step 7, trellis-68b9).
 *
 * {@see self::assessPolicy()} is a pure function: given the current report,
 * the declarative policy block (`Config::policyConfig()` shape), and an
 * optional baseline artifact, it evaluates every configured policy
 * **independently** and returns structured, coded reasons. Policies never
 * mutate scoring (§7) and never suppress one another — a better aggregate
 * index cannot hide a configured new-cycle or new-hotspot failure (§9);
 * `failed` is the OR of the individual results.
 *
 * The five policy families:
 *
 * - `max-index` — `policy.maxIndex`: the current index must not exceed it.
 * - `metric-budget` — each `policy.budgets` entry: the current raw metric
 *   value must not exceed `max`. A budget naming a metric absent from the
 *   report fails closed (`budget-metric-unknown` — almost certainly a
 *   configuration mistake); a budget over a metric without a value fails
 *   closed with `budget-metric-unevaluable` when the metric is `incomplete`
 *   or `unsupported` (trellis-php deviation: upstream skips it, which let a
 *   work-cap-exhausting file disable the gate) and is `skipped` when it is
 *   `not-applicable` (nothing in scope to measure).
 *   A budget key under the reserved `provider.` namespace names a provider's
 *   namespaced evidence instead and is routed to {@see PolicyEvidence}:
 *   evaluated only over that analysis's carried evidence, never a fabricated
 *   zero (§16.3).
 * - `evidence-requirement` — `policy.requireEvidence`: each named optional
 *   provider analysis must be carried `complete` (§16.3). An unrequested,
 *   unavailable, unsupported or incomplete required analysis fails closed
 *   even when the native score is complete and clean; an absent optional
 *   provider with no requirement never violates policy and never changes the
 *   score (§16.5). Evaluated in {@see PolicyEvidence}.
 * - `score-regression` — `policy.regression`, requires a baseline. The
 *   **absolute** knob `maxIncrease` bounds the index increase in points; the
 *   **relative** knob `maxIncreasePercent` bounds it as a percentage of the
 *   baseline index (`increase > baseline.index × percent / 100` fails). Both
 *   configured ⇒ exceeding either fails; neither configured ⇒ zero tolerance.
 * - `new-findings` — `policy.failOnNew` kinds, requires a baseline: any
 *   baseline-relative **new** finding of a listed kind fails (`new-finding`).
 *   A kind under the reserved `provider.` namespace names a provider's
 *   namespaced finding kind and is routed to {@see PolicyEvidence}, evaluated
 *   over the step-6 per-provider evidence comparison (§16.6).
 *
 * Baseline-dependent policies (`score-regression`, `new-findings`): no
 * baseline at all ⇒ `skipped` with `baseline-absent` (a first run has nothing
 * to regress against); a baseline whose **scored-basis** comparison is
 * incompatible (§9, §16.6 semantics) ⇒ `fail` with `baseline-incompatible`
 * — a gate that cannot be evaluated never silently passes. Advisory-only
 * evidence incompatibility never trips these policies (§16.6).
 *
 * Exit-code distinction (SPEC §9): this class returns only success /
 * policy-failure information. Operational errors — an unreadable or invalid
 * baseline artifact — are thrown by {@see Load} before assessment, so the CLI
 * can keep `1` (operational) distinct from `2` (policy tripped) and `0`
 * (clean).
 *
 * Shapes (plain arrays, upstream key order): `PolicyReason` = `{code,
 * message}`; `PolicyResult` = `{policy, subject?, status, reasons}` with
 * `status` `pass|fail|skipped` (a baseline blocker re-used for a `failOnNew`
 * kind keeps upstream's spread order `{policy, status, reasons, subject}`);
 * `PolicyAssessment` = `{failed, results}`. `AssessPolicyOptions` =
 * `{baseline?, compare?}` (`compare` is forwarded to
 * {@see Compare::compareReports()}).
 */
final class Policy
{
    /** The policy families {@see self::assessPolicy()} evaluates. */
    public const POLICY_KINDS = ['max-index', 'metric-budget', 'evidence-requirement', 'score-regression', 'new-findings'];

    /** Machine-readable reason codes (plus {@see PolicyEvidence::REASON_CODES}). */
    public const REASON_CODES = [
        'index-exceeds-max',
        'budget-exceeded',
        'budget-metric-unknown',
        'budget-metric-unevaluable',
        'regression-exceeds-absolute',
        'regression-exceeds-relative',
        'new-finding',
        'baseline-absent',
        'baseline-incompatible',
        ...PolicyEvidence::REASON_CODES,
    ];

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function assessMaxIndex(array $report, int|float $maxIndex): array
    {
        $result = ['policy' => 'max-index', 'status' => 'pass', 'reasons' => []];
        if ($report['score']['index'] > $maxIndex) {
            $result['status'] = 'fail';
            $result['reasons'][] = [
                'code' => 'index-exceeds-max',
                'message' => 'sloppiness index ' . Num::jsString($report['score']['index']) . ' exceeds the configured maximum '
                    . Num::jsString($maxIndex) . ' (lower is better)',
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function assessBudget(array $report, string $id, int|float $max): array
    {
        $result = ['policy' => 'metric-budget', 'subject' => $id, 'status' => 'pass', 'reasons' => []];
        $metric = $report['metrics'][$id] ?? null;
        if ($metric === null) {
            $result['status'] = 'fail';
            $result['reasons'][] = [
                'code' => 'budget-metric-unknown',
                'message' => "budgeted metric \"{$id}\" is absent from the report — check the budget configuration",
            ];

            return $result;
        }
        if (!array_key_exists('value', $metric)) {
            // Fails closed (trellis-php deviation, docs/parity/compare-store-history.md): a metric the
            // audit could not measure (`incomplete`, `unsupported`) must not let its budget pass, or one
            // pathological file that exhausts a work cap disables every budget over that metric.
            // `not-applicable` means there is nothing in scope to measure and stays `skipped`.
            $applicable = $metric['state'] !== 'not-applicable';
            $result['status'] = $applicable ? 'fail' : 'skipped';
            $result['reasons'][] = [
                'code' => 'budget-metric-unevaluable',
                'message' => "budgeted metric \"{$id}\" is {$metric['state']} and carries no value to compare against max "
                    . Num::jsString($max) . ($applicable ? ' — the budget fails closed' : ''),
            ];

            return $result;
        }
        if ($metric['value'] > $max) {
            $result['status'] = 'fail';
            $result['reasons'][] = [
                'code' => 'budget-exceeded',
                'message' => "metric \"{$id}\" is " . Num::jsString($metric['value']) . " {$metric['unit']}, over the budgeted max "
                    . Num::jsString($max),
            ];
        }

        return $result;
    }

    /**
     * Resolve the baseline comparison, or the skip/fail result that replaces
     * baseline-dependent policies.
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $options
     * @return array{comparison: array<string, mixed>}|array{blocker: array<string, mixed>}
     */
    private static function resolveComparison(array $report, array $options): array
    {
        $baseline = $options['baseline'] ?? null;
        if ($baseline === null) {
            return ['blocker' => [
                'policy' => 'score-regression',
                'status' => 'skipped',
                'reasons' => [[
                    'code' => 'baseline-absent',
                    'message' => 'no baseline report supplied: the policy was not evaluated',
                ]],
            ]];
        }
        $comparison = Compare::compareReports($baseline, $report, $options['compare'] ?? []);
        if (!$comparison['compatibility']['comparable']) {
            $details = implode('; ', array_map(
                static fn(array $issue): string => $issue['message'],
                $comparison['compatibility']['issues'],
            ));

            return ['blocker' => [
                'policy' => 'score-regression',
                'status' => 'fail',
                'reasons' => [[
                    'code' => 'baseline-incompatible',
                    'message' => "the baseline report is not comparable: {$details}",
                ]],
            ]];
        }

        return ['comparison' => $comparison];
    }

    /**
     * @param array<string, mixed> $regression
     * @param array<string, mixed> $comparison
     * @return array<string, mixed>
     */
    private static function assessRegression(array $regression, array $comparison): array
    {
        $result = ['policy' => 'score-regression', 'status' => 'pass', 'reasons' => []];
        $score = $comparison['score'] ?? null;
        if ($score === null) {
            return $result; // unreachable: comparable comparisons carry a score delta
        }
        if ($score['delta'] <= 0) {
            return $result; // an equal or better index never regresses
        }
        $reasons = self::regressionReasons(
            $score,
            $regression['maxIncrease'] ?? null,
            $regression['maxIncreasePercent'] ?? null,
        );
        if ($reasons !== []) {
            $result['status'] = 'fail';
            $result['reasons'] = $reasons;
        }

        return $result;
    }

    /**
     * The tolerances a risen index exceeds: the absolute `maxIncrease`, the
     * relative `maxIncreasePercent` of the baseline index, or — with neither
     * configured — zero tolerance.
     *
     * @param array<string, mixed> $score the comparison's score delta (`delta` > 0)
     * @return list<array{code: string, message: string}>
     */
    private static function regressionReasons(array $score, int|float|null $maxIncrease, int|float|null $maxIncreasePercent): array
    {
        $increase = $score['delta'];
        $move = Num::jsString($increase) . ' points (' . Num::jsString($score['baseline']) . ' → '
            . Num::jsString($score['current']) . ')';
        $reasons = [];
        if ($maxIncrease !== null && $increase > $maxIncrease) {
            $reasons[] = [
                'code' => 'regression-exceeds-absolute',
                'message' => "index rose {$move}, over the absolute tolerance " . Num::jsString($maxIncrease),
            ];
        }
        if ($maxIncreasePercent !== null) {
            $bound = ($score['baseline'] * $maxIncreasePercent) / 100;
            if ($increase > $bound) {
                $reasons[] = [
                    'code' => 'regression-exceeds-relative',
                    'message' => "index rose {$move}, over the relative tolerance " . Num::jsString($maxIncreasePercent)
                        . '% of the baseline (' . Num::jsString($bound) . ')',
                ];
            }
        }
        if ($maxIncrease === null && $maxIncreasePercent === null) {
            $reasons[] = [
                'code' => 'regression-exceeds-absolute',
                'message' => "index rose {$move} with zero configured tolerance",
            ];
        }

        return $reasons;
    }

    /**
     * @param array<string, mixed> $comparison
     * @return array<string, mixed>
     */
    private static function assessNewFindings(string $kind, array $comparison): array
    {
        if (PolicyEvidence::isProviderEvidenceId($kind)) {
            return PolicyEvidence::assessProviderNewFindings($kind, $comparison);
        }
        $result = ['policy' => 'new-findings', 'subject' => $kind, 'status' => 'pass', 'reasons' => []];
        $found = array_values(array_filter(
            $comparison['findings']['new'] ?? [],
            static fn(array $finding): bool => $finding['kind'] === $kind,
        ));
        if ($found !== []) {
            $result['status'] = 'fail';
            $result['reasons'][] = ['code' => 'new-finding', 'message' => PolicyEvidence::locationsMessage($found, $kind)];
        }

        return $result;
    }

    /**
     * Every configured metric budget, in sorted metric-id order (deterministic).
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $policy
     * @return list<array<string, mixed>>
     */
    private static function assessBudgets(array $report, array $policy): array
    {
        $required = array_values(array_unique($policy['requireEvidence'] ?? []));
        $budgets = self::entries($policy['budgets'] ?? []);
        $ids = array_map('strval', array_keys($budgets));
        usort($ids, strcmp(...));
        $results = [];
        foreach ($ids as $id) {
            $budget = $budgets[$id] ?? null;
            if ($budget === null) {
                continue;
            }
            $results[] = PolicyEvidence::isProviderEvidenceId($id)
                ? PolicyEvidence::assessProviderEvidenceBudget($report, $id, $budget['max'], $required)
                : self::assessBudget($report, $id, $budget['max']);
        }

        return $results;
    }

    /**
     * Every configured evidence requirement, in sorted analysis-id order
     * (deterministic, duplicates collapsed).
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $policy
     * @return list<array<string, mixed>>
     */
    private static function assessRequirements(array $report, array $policy): array
    {
        $ids = array_values(array_unique($policy['requireEvidence'] ?? []));
        usort($ids, strcmp(...));

        return array_map(
            static fn(string $analysisId): array => PolicyEvidence::assessEvidenceRequirement($report, $analysisId),
            $ids,
        );
    }

    /**
     * The baseline-dependent policies: score regression and failOnNew kinds.
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    private static function assessBaselinePolicies(array $report, array $policy, array $options): array
    {
        $regression = $policy['regression'] ?? null;
        $failOnNew = $policy['failOnNew'] ?? [];
        if ($regression === null && $failOnNew === []) {
            return [];
        }
        $resolved = self::resolveComparison($report, $options);
        $blocker = $resolved['blocker'] ?? null;
        // Read only when `$blocker` is null, i.e. when the comparison resolved.
        $comparison = $resolved['comparison'] ?? [];
        $results = [];
        if ($regression !== null) {
            $results[] = $blocker ?? self::assessRegression(self::entries($regression), $comparison);
        }

        return [...$results, ...self::assessFailOnNew($failOnNew, $blocker, $comparison)];
    }

    /**
     * One `new-findings` result per `failOnNew` kind; when the baseline did not
     * resolve, each is the blocker relabelled for its kind.
     *
     * @param list<string> $kinds
     * @param array<string, mixed>|null $blocker
     * @param array<string, mixed> $comparison
     * @return list<array<string, mixed>>
     */
    private static function assessFailOnNew(array $kinds, ?array $blocker, array $comparison): array
    {
        $results = [];
        foreach ($kinds as $kind) {
            $results[] = $blocker !== null
                ? array_merge($blocker, ['policy' => 'new-findings', 'subject' => $kind])
                : self::assessNewFindings($kind, $comparison);
        }

        return $results;
    }

    /**
     * Evaluate every configured policy against the current report (see the
     * class docblock). Pure: no I/O; operational errors surface from artifact
     * loading, never from here.
     *
     * @param array<string, mixed> $report the current (validated) report
     * @param array<string, mixed> $policy a parsed `policy` block (`budgets`, `failOnNew`, `requireEvidence`, `maxIndex?`, `regression?`)
     * @param array{baseline?: array<string, mixed>, compare?: array<string, mixed>} $options
     * @return array{failed: bool, results: list<array<string, mixed>>}
     */
    public static function assessPolicy(array $report, array $policy, array $options = []): array
    {
        $results = [];
        if (isset($policy['maxIndex'])) {
            $results[] = self::assessMaxIndex($report, $policy['maxIndex']);
        }
        array_push($results, ...self::assessBudgets($report, $policy));
        array_push($results, ...self::assessRequirements($report, $policy));
        array_push($results, ...self::assessBaselinePolicies($report, $policy, $options));
        $failed = false;
        foreach ($results as $result) {
            $failed = $failed || $result['status'] === 'fail';
        }

        return ['failed' => $failed, 'results' => $results];
    }

    /**
     * A map that may arrive as `stdClass` (a dumped value) as a plain array.
     *
     * @return array<array-key, mixed>
     */
    private static function entries(mixed $map): array
    {
        return $map instanceof stdClass ? get_object_vars($map) : (array) $map;
    }
}
