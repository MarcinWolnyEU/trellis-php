<?php

declare(strict_types=1);

namespace Trellis\Compare;

use LogicException;
use Trellis\Contract\Provider;
use Trellis\Contract\Report;
use Trellis\Providers\Capabilities;
use Trellis\Support\Num;

/**
 * Port of src/compare/policy-evidence.ts — the provider-evidence policy family
 * (SPEC §16.3, §16.5, §16.6 — plan `pl-43c5` step 7, trellis-68b9).
 *
 * The declarative policy block can *demand* optional-provider evidence and
 * can aim its budget and new-finding checks at a provider's namespaced
 * evidence — without ever changing scoring (§16.5: provider observations are
 * unscored and a requirement never selects weights) or executing a provider
 * implicitly (§16.4: selection is a later, separate surface). Three routed
 * evaluations live here, each a pure function over the current report (and,
 * for new findings, the step-6 comparison):
 *
 * - **evidence-requirement** (`policy.requireEvidence`) — every named
 *   supported analysis must be carried `complete`. An unrequested,
 *   unavailable, unsupported or incomplete required analysis fails closed
 *   (exit `2`, the report still emitted) even when the native score is
 *   complete and clean. Requiring a capability the supported-provider table
 *   records as resolving to `unsupported` — in trellis-php phase 1 every
 *   provider (conventions §6.7), and the gated `sonarphp` decision (§16.7) —
 *   is a located violation citing the recorded reason, never a crash or a
 *   silent pass. An absent optional provider with no requirement never
 *   violates policy.
 * - **metric budgets over provider evidence** — a budget key under the
 *   reserved `provider.` namespace (`provider.<id>.<metric>`) is evaluated
 *   only over that analysis's carried evidence: a `complete` analysis's
 *   emitted value compares against `max`; any other missing value is never a
 *   fabricated zero — the budget fails closed when the analysis is also
 *   required (`budget-evidence-missing`) and is skipped, with the absence
 *   stated, when it is not (`budget-evidence-absent`).
 * - **new findings over provider evidence** — a `failOnNew` kind under
 *   `provider.` is evaluated over the step-6 per-provider evidence
 *   comparison: only `comparable` evidence is diffed; a changed evidence
 *   basis skips the check (`evidence-noncomparable` — never fictitious
 *   churn, never a silent pass); absence on a side reads as `unrequested`
 *   there and never as a regression (§16.6).
 *
 * Provider ids are trellis-php's (`jscpd`, `deptrac`, `dead-code-detector`,
 * `sonarphp`), read from {@see Capabilities}.
 */
final class PolicyEvidence
{
    /** Machine-readable reason codes for the provider-evidence policy routes. */
    public const REASON_CODES = [
        'requirement-analysis-unknown',
        'requirement-analysis-unrequested',
        'requirement-evidence-unsupported',
        'requirement-evidence-unavailable',
        'requirement-evidence-incomplete',
        'budget-evidence-missing',
        'budget-evidence-absent',
        'evidence-noncomparable',
    ];

    /** Cap on individually listed finding locations inside one reason message. */
    private const MAX_LISTED_LOCATIONS = 5;

    /**
     * The supported external provider analysis ids, sorted — the requirement
     * vocabulary (§16.1).
     *
     * @return list<string>
     */
    public static function supportedProviderAnalysisIds(): array
    {
        $ids = Capabilities::supportedProviderIds();
        usort($ids, strcmp(...));

        return $ids;
    }

    /**
     * Whether a policy subject (a budget key or a failOnNew kind) names a
     * provider's namespaced evidence (§16.5).
     */
    public static function isProviderEvidenceId(string $id): bool
    {
        return str_starts_with($id, Provider::EVIDENCE_NAMESPACE . '.');
    }

    /** The longest-first comparison for namespace matches (deterministic even for dotted provider ids). */
    private static function byLongestProviderId(string $a, string $b): int
    {
        return (strlen($b) - strlen($a)) ?: strcmp($a, $b);
    }

    /**
     * The longest provider id among `$ids` that namespaces `$evidenceId`, or `null`.
     *
     * @param array<string> $ids
     */
    private static function longestNamespaceMatch(array $ids, string $evidenceId): ?string
    {
        $matches = array_values(array_filter(
            $ids,
            static fn(string $providerId): bool => Provider::isNamespacedEvidenceId($evidenceId, $providerId),
        ));
        usort($matches, self::byLongestProviderId(...));

        return $matches[0] ?? null;
    }

    /**
     * The carried analysis a namespaced evidence id belongs to: the exact
     * metric owner, else the longest namespace match.
     *
     * @param list<array<string, mixed>> $analyses
     * @return array<string, mixed>|null
     */
    private static function owningAnalysis(array $analyses, string $evidenceId): ?array
    {
        foreach ($analyses as $analysis) {
            foreach ($analysis['metrics'] ?? [] as $metric) {
                if ($metric['id'] === $evidenceId) {
                    return $analysis;
                }
            }
        }
        $providerId = self::longestNamespaceMatch(
            array_map(static fn(array $analysis): string => $analysis['provider']['id'], $analyses),
            $evidenceId,
        );
        if ($providerId === null) {
            return null;
        }
        foreach ($analyses as $analysis) {
            if ($analysis['provider']['id'] === $providerId) {
                return $analysis;
            }
        }

        return null;
    }

    /** The known supported provider a not-carried evidence id belongs to (longest id match), or `null`. */
    private static function knownProviderForEvidenceId(string $evidenceId): ?string
    {
        return self::longestNamespaceMatch(self::supportedProviderAnalysisIds(), $evidenceId);
    }

    /**
     * The located note for a capability recorded as `unsupported` — the
     * deferral decision, when one is recorded (§16.7).
     */
    private static function deferredDecisionNote(string $providerId): string
    {
        $decision = Capabilities::providerCapabilityStatus($providerId)['decision'] ?? null;

        return $decision === null
            ? ''
            : " (deferred by {$decision['record']}, issue {$decision['issue']}; prerequisite {$decision['prerequisite']})";
    }

    /**
     * One required analysis carried with a gap state: its state, located
     * (§16.2 — the entry's own reason).
     *
     * @return array{code: string, message: string}
     */
    private static function carriedGapReason(string $analysisId, string $state, ?string $reason): array
    {
        $detail = $reason === null ? '' : " — {$reason}";

        return match ($state) {
            'unrequested' => [
                'code' => 'requirement-analysis-unrequested',
                'message' => "required analysis \"{$analysisId}\" is carried unrequested: the run did not enable it",
            ],
            'unavailable' => [
                'code' => 'requirement-evidence-unavailable',
                'message' => "required analysis \"{$analysisId}\" is unavailable{$detail}",
            ],
            'unsupported' => [
                'code' => 'requirement-evidence-unsupported',
                'message' => "required analysis \"{$analysisId}\" is unsupported{$detail}",
            ],
            'incomplete' => [
                'code' => 'requirement-evidence-incomplete',
                'message' => "required analysis \"{$analysisId}\" is incomplete{$detail}",
            ],
            default => throw new LogicException("not a gap state: {$state}"),
        };
    }

    /**
     * Evaluate one `requireEvidence` entry (see the class docblock): a pass
     * only when the report carries the analysis `complete`; every gap, absence
     * or unknown id fails closed.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed> a `PolicyResult`
     */
    public static function assessEvidenceRequirement(array $report, string $analysisId): array
    {
        $result = [
            'policy' => 'evidence-requirement',
            'subject' => $analysisId,
            'status' => 'pass',
            'reasons' => [],
        ];
        $entry = null;
        foreach (Report::carriedAnalyses($report) as $analysis) {
            if ($analysis['provider']['id'] === $analysisId) {
                $entry = $analysis;
                break;
            }
        }
        if ($entry !== null) {
            if ($entry['state'] === 'complete') {
                return $result;
            }
            $result['status'] = 'fail';
            $result['reasons'][] = self::carriedGapReason($analysisId, $entry['state'], $entry['reason'] ?? null);

            return $result;
        }
        // Not carried: the run did not request it, or the capability cannot be
        // requested at all — both fail closed (§16.3), never a silent pass.
        $result['status'] = 'fail';
        $capability = Capabilities::providerCapabilityStatus($analysisId);
        if ($capability === null) {
            $result['reasons'][] = [
                'code' => 'requirement-analysis-unknown',
                'message' => "required analysis \"{$analysisId}\" names no supported provider analysis — supported: "
                    . implode(', ', self::supportedProviderAnalysisIds()),
            ];

            return $result;
        }
        if (($capability['requestState'] ?? null) === 'unsupported') {
            $result['reasons'][] = [
                'code' => 'requirement-evidence-unsupported',
                'message' => "required analysis \"{$analysisId}\" is not carried and its capability resolves to unsupported: "
                    . $capability['reason'] . self::deferredDecisionNote($analysisId),
            ];

            return $result;
        }
        $result['reasons'][] = [
            'code' => 'requirement-analysis-unrequested',
            'message' => "required analysis \"{$analysisId}\" is not carried by this report: the run did not request it",
        ];

        return $result;
    }

    /**
     * Why a budgeted provider metric has no complete value: the located state
     * of the analysis (or its metric).
     *
     * @param array<string, mixed>|null $owner
     */
    private static function missingValueCause(?array $owner, string $metricId, string $providerId): string
    {
        if ($owner === null) {
            $capability = Capabilities::providerCapabilityStatus($providerId);

            return $capability === null || ($capability['requestState'] ?? null) !== 'unsupported'
                ? 'not carried by this report (the run did not request it)'
                : "not carried by this report — its capability resolves to unsupported ({$capability['reason']})";
        }
        if ($owner['state'] === 'complete') {
            return "carried complete, but its \"{$metricId}\" metric carries no complete value";
        }
        $detail = array_key_exists('reason', $owner) ? " — {$owner['reason']}" : '';

        return $owner['state'] === 'unrequested'
            ? 'carried unrequested (the run did not enable it)'
            : "{$owner['state']}{$detail}";
    }

    /**
     * Evaluate one metric budget whose key names a provider's namespaced
     * evidence (`provider.<id>.<metric>`; see the class docblock). Only a
     * `complete` analysis's emitted value compares against `max` — a missing
     * value is never a fabricated zero: it fails closed when the owning
     * analysis is also required, and is skipped with the absence stated when
     * it is not.
     *
     * @param array<string, mixed> $report
     * @param array<string, true>|list<string> $requiredAnalyses the required analysis ids (a set or a list)
     * @return array<string, mixed> a `PolicyResult`
     */
    public static function assessProviderEvidenceBudget(
        array $report,
        string $metricId,
        int|float $max,
        array $requiredAnalyses,
    ): array {
        $result = [
            'policy' => 'metric-budget',
            'subject' => $metricId,
            'status' => 'pass',
            'reasons' => [],
        ];
        $owner = self::owningAnalysis(Report::carriedAnalyses($report), $metricId);
        $metric = self::emittedMetric($owner, $metricId);
        if ($owner !== null && $owner['state'] === 'complete') {
            if ($metric === null) {
                // The complete analysis ran and did not emit the budgeted id — the key
                // names nothing, exactly like a budget over an unknown native metric.
                $result['status'] = 'fail';
                $result['reasons'][] = [
                    'code' => 'budget-metric-unknown',
                    'message' => "budgeted metric \"{$metricId}\" is not emitted by the complete \"{$owner['provider']['id']}\" analysis — check the budget configuration",
                ];

                return $result;
            }
            // Only a complete analysis's complete value is budgetable: partial
            // evidence (§16.2) never feeds a budget — fewer analyzed files must never
            // pass as a smaller measured value.
            if ($metric['state'] === 'complete' && array_key_exists('value', $metric)) {
                return self::budgetVerdict($result, $metric, $metricId, $max);
            }
        }

        return self::missingValueResult($result, $owner, $metricId, $requiredAnalyses);
    }

    /**
     * The owning analysis's emitted metric record for `$metricId`, or `null`
     * (no owner, or the owner did not emit it).
     *
     * @param array<string, mixed>|null $owner
     * @return array<string, mixed>|null
     */
    private static function emittedMetric(?array $owner, string $metricId): ?array
    {
        foreach ($owner['metrics'] ?? [] as $candidate) {
            if ($candidate['id'] === $metricId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Compare a complete analysis's complete value against the budgeted `max`.
     *
     * @param array<string, mixed> $result the pending `PolicyResult`
     * @param array<string, mixed> $metric the emitted metric record (`state: complete`, with a `value`)
     * @return array<string, mixed> a `PolicyResult`
     */
    private static function budgetVerdict(array $result, array $metric, string $metricId, int|float $max): array
    {
        if ($metric['value'] > $max) {
            $result['status'] = 'fail';
            $result['reasons'][] = [
                'code' => 'budget-exceeded',
                'message' => "metric \"{$metricId}\" is " . Num::jsString($metric['value']) . " {$metric['unit']}, over the budgeted max "
                    . Num::jsString($max),
            ];
        }

        return $result;
    }

    /**
     * The budgeted value is missing: fail closed when the owning analysis is
     * required, else skip with the absence stated (never a fabricated zero).
     *
     * @param array<string, mixed> $result the pending `PolicyResult`
     * @param array<string, mixed>|null $owner the carried owning analysis, if any
     * @param array<string, true>|list<string> $requiredAnalyses
     * @return array<string, mixed> a `PolicyResult`
     */
    private static function missingValueResult(array $result, ?array $owner, string $metricId, array $requiredAnalyses): array
    {
        // Name the owning provider: the carried analysis when there is one, else
        // the known supported provider — an id belonging to no supported
        // analysis names nothing and fails as unknown.
        $providerId = $owner['provider']['id'] ?? self::knownProviderForEvidenceId($metricId);
        if ($providerId === null) {
            $result['status'] = 'fail';
            $result['reasons'][] = [
                'code' => 'budget-metric-unknown',
                'message' => "budgeted metric \"{$metricId}\" names no supported provider analysis — supported: "
                    . implode(', ', self::supportedProviderAnalysisIds()),
            ];

            return $result;
        }
        $cause = self::missingValueCause($owner, $metricId, $providerId);
        $required = array_is_list($requiredAnalyses)
            ? in_array($providerId, $requiredAnalyses, true)
            : isset($requiredAnalyses[$providerId]);
        if ($required) {
            $result['status'] = 'fail';
            $result['reasons'][] = [
                'code' => 'budget-evidence-missing',
                'message' => "budgeted metric \"{$metricId}\" has no value: the \"{$providerId}\" analysis is {$cause} — a required analysis's budget fails closed",
            ];

            return $result;
        }
        $result['status'] = 'skipped';
        $result['reasons'][] = [
            'code' => 'budget-evidence-absent',
            'message' => "budgeted metric \"{$metricId}\" was not evaluated: the \"{$providerId}\" analysis is {$cause} and no requirement demands it — no zero value was fabricated",
        ];

        return $result;
    }

    /**
     * The bounded location listing shared with the native new-findings message
     * format.
     *
     * @param list<array<string, mixed>> $found
     */
    public static function locationsMessage(array $found, string $kind): string
    {
        $locations = array_map(
            static fn(array $finding): string => "{$finding['path']}:{$finding['range']['start']['line']}",
            array_slice($found, 0, self::MAX_LISTED_LOCATIONS),
        );
        $rest = count($found) - count($locations);

        return count($found) . " new \"{$kind}\" finding(s) vs the baseline: " . implode(', ', $locations)
            . ($rest > 0 ? " (+{$rest} more)" : '');
    }

    /**
     * The step-6 comparison entry a namespaced finding kind belongs to
     * (longest provider-id match).
     *
     * @param array<string, mixed> $comparison
     * @return array<string, mixed>|null
     */
    private static function owningProviderComparison(string $kind, array $comparison): ?array
    {
        $providers = $comparison['evidence']['providers'];
        $providerId = self::longestNamespaceMatch(
            array_map(static fn(array $provider): string => $provider['providerId'], $providers),
            $kind,
        );
        foreach ($providers as $provider) {
            if ($provider['providerId'] === $providerId) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * Evaluate one `failOnNew` kind that names a provider's namespaced finding
     * kind (see the class docblock): only `comparable` evidence is diffed; a
     * changed basis skips the check; absence on a side never reads as
     * regression churn (§16.6).
     *
     * @param array<string, mixed> $comparison a `ReportComparison`
     * @return array<string, mixed> a `PolicyResult`
     */
    public static function assessProviderNewFindings(string $kind, array $comparison): array
    {
        $result = [
            'policy' => 'new-findings',
            'subject' => $kind,
            'status' => 'pass',
            'reasons' => [],
        ];
        $provider = self::owningProviderComparison($kind, $comparison);
        if ($provider === null) {
            return $result; // carried on neither side: no finding of this kind can exist
        }
        if ($provider['status'] === 'noncomparable') {
            $result['status'] = 'skipped';
            $result['reasons'][] = [
                'code' => 'evidence-noncomparable',
                'message' => "the \"{$provider['providerId']}\" evidence basis is not comparable between the runs ("
                    . implode('; ', array_map(static fn(array $reason): string => $reason['message'], $provider['reasons']))
                    . ") — new \"{$kind}\" findings cannot be claimed against it",
            ];

            return $result;
        }
        if ($provider['status'] !== 'comparable' || !array_key_exists('findings', $provider)) {
            return $result;
        }
        $found = array_values(array_filter(
            $provider['findings']['new'],
            static fn(array $finding): bool => $finding['kind'] === $kind,
        ));
        if ($found !== []) {
            $result['status'] = 'fail';
            $result['reasons'][] = ['code' => 'new-finding', 'message' => self::locationsMessage($found, $kind)];
        }

        return $result;
    }
}
