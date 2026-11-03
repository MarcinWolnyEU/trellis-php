<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/analysis-result.ts — the minimum analysis result
 * contract (SPEC §16.2).
 *
 * One interface represents native analyzers and external providers alike:
 * provenance (provider identity + analysis identity), one of the five
 * provider states, observed coverage, and — only for measured states —
 * metrics, findings and clone evidence. The state matrix is enforced
 * structurally so contradictory statuses cannot validate:
 *
 * | state       | analysis | coverage    | reason  | evidence |
 * |-------------|----------|-------------|---------|----------|
 * | unrequested | absent   | absent      | absent  | absent   |
 * | unavailable | optional | absent      | present | absent   |
 * | unsupported | optional | absent      | present | absent   |
 * | incomplete  | present  | present     | present | allowed  |
 * | complete    | present  | = selection | absent  | allowed  |
 *
 * A `complete` result must have observed exactly its selected files with no
 * diagnostics and no unsupported context — a successful process with empty
 * output can never establish complete coverage (§16.2). Measured output
 * always carries provenance, and external evidence carries namespaced
 * identities (`provider.<id>.…`) so it never collides with native metrics or
 * finding kinds (§16.5).
 */
final class AnalysisResult
{
    /** Fields that constitute measured output (never fabricated for absent states). */
    private const MEASURED_OUTPUT_FIELDS = ['metrics', 'findings', 'cloneEvidence'];

    private const UNREQUESTED_FIELDS = [
        'analysis',
        'reason',
        'location',
        'observedCoverage',
        'execution',
        'metrics',
        'findings',
        'cloneEvidence',
    ];

    private const NEVER_RAN_FIELDS = ['observedCoverage', 'metrics', 'findings', 'cloneEvidence'];

    public static function analysisResult(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'provider' => Provider::providerIdentity(),
            'state' => Provider::providerState(),
            'analysis' => Analysis::analysisIdentity()->optional(),
            'reason' => Z::string()->min(1)->optional(),
            'location' => Primitives::relativePath()->optional(),
            'observedCoverage' => Analysis::observedCoverage()->optional(),
            'execution' => Analysis::executionMetadata()->optional(),
            'metrics' => Z::array(Metric::metricValue())->optional(),
            'findings' => Z::array(Finding::finding())->optional(),
            'cloneEvidence' => Z::array(CloneEvidence::cloneEvidence())->optional(),
        ])->superRefine(static function (array $result, RefinementContext $ctx): void {
            self::validateProvenance($result, $ctx);
            self::validateNamespacing($result, $ctx);
            self::validateState($result, $ctx);
        }));
    }

    /** @param array<string, mixed> $result */
    private static function hasMeasuredOutput(array $result): bool
    {
        foreach (self::MEASURED_OUTPUT_FIELDS as $field) {
            if (array_key_exists($field, $result)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Measured output always carries the analysis identity that produced it.
     *
     * @param array<string, mixed> $result
     */
    private static function validateProvenance(array $result, RefinementContext $ctx): void
    {
        if (self::hasMeasuredOutput($result) && !array_key_exists('analysis', $result)) {
            $ctx->addIssue(
                'measured output (metrics, findings, clone evidence) requires the analysis identity that produced it',
                ['analysis'],
            );
        }
    }

    /** Whether an external evidence id is `provider.<providerId>.<valid dotted name>`. */
    private static function isExternalEvidenceId(string $id, string $prefix): bool
    {
        return str_starts_with($id, $prefix)
            && Primitives::dottedId()->accepts(substr($id, strlen($prefix)));
    }

    /** @param array<string, mixed> $result */
    private static function validateExternalNamespacing(array $result, RefinementContext $ctx): void
    {
        $prefix = Provider::EVIDENCE_NAMESPACE . '.' . $result['provider']['id'] . '.';
        foreach ($result['metrics'] ?? [] as $index => $metric) {
            if (!self::isExternalEvidenceId($metric['id'], $prefix)) {
                $ctx->addIssue(
                    "external metric ids must be namespaced \"{$prefix}<name>\" — got \"{$metric['id']}\"",
                    ['metrics', $index, 'id'],
                );
            }
        }
        foreach ($result['findings'] ?? [] as $index => $finding) {
            if (!self::isExternalEvidenceId($finding['kind'], $prefix)) {
                $ctx->addIssue(
                    "external finding kinds must be namespaced \"{$prefix}<kind>\" — got \"{$finding['kind']}\"",
                    ['findings', $index, 'kind'],
                );
            }
        }
    }

    /**
     * The `provider.` namespace is reserved: native results never carry
     * external evidence ids.
     *
     * @param array<string, mixed> $result
     */
    private static function validateNativeNamespaceReserved(array $result, RefinementContext $ctx): void
    {
        $reserved = Provider::EVIDENCE_NAMESPACE . '.';
        foreach ($result['metrics'] ?? [] as $index => $metric) {
            if (str_starts_with($metric['id'], $reserved)) {
                $ctx->addIssue(
                    "native metric ids must not use the reserved \"{$reserved}\" namespace — got \"{$metric['id']}\"",
                    ['metrics', $index, 'id'],
                );
            }
        }
        foreach ($result['findings'] ?? [] as $index => $finding) {
            if (str_starts_with($finding['kind'], $reserved)) {
                $ctx->addIssue(
                    "native finding kinds must not use the reserved \"{$reserved}\" namespace — got \"{$finding['kind']}\"",
                    ['findings', $index, 'kind'],
                );
            }
        }
    }

    /** @param array<string, mixed> $result */
    private static function validateNamespacing(array $result, RefinementContext $ctx): void
    {
        if ($result['provider']['kind'] === 'external') {
            self::validateExternalNamespacing($result, $ctx);

            return;
        }
        self::validateNativeNamespaceReserved($result, $ctx);
    }

    /**
     * @param array<string, mixed> $result
     * @param list<string> $fields
     */
    private static function rejectExtras(array $result, RefinementContext $ctx, array $fields, string $message): void
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $result)) {
                $ctx->addIssue("{$message}: \"{$field}\" must be absent", [$field]);
            }
        }
    }

    /**
     * An analysis that never ran (unavailable/unsupported) is located, with a
     * reason — never fabricated evidence (§16.2).
     *
     * @param array<string, mixed> $result
     */
    private static function validateNeverRan(array $result, RefinementContext $ctx): void
    {
        self::rejectExtras(
            $result,
            $ctx,
            self::NEVER_RAN_FIELDS,
            "a {$result['state']} analysis never ran and cannot fabricate evidence",
        );
        if (!array_key_exists('reason', $result)) {
            $ctx->addIssue("a {$result['state']} analysis must carry a reason", ['reason']);
        }
    }

    /**
     * Coverage can never exceed the selection: an analyzed file outside the
     * intent is contradictory.
     *
     * @param array<string, mixed> $result
     */
    private static function requireCoverageWithinSelection(array $result, RefinementContext $ctx): void
    {
        $intended = array_flip(array_column($result['analysis']['selection']['files'] ?? [], 'path'));
        foreach ($result['observedCoverage']['analyzedFiles'] ?? [] as $index => $path) {
            if (!isset($intended[$path])) {
                $ctx->addIssue(
                    "analyzed file \"{$path}\" is outside the analysis selection",
                    ['observedCoverage', 'analyzedFiles', $index],
                );
            }
        }
    }

    /**
     * An incomplete analysis must show a gap: missing files, diagnostics, or
     * unsupported context (§16.2).
     *
     * @param array<string, mixed> $result
     */
    private static function requireCoverageGap(array $result, RefinementContext $ctx): void
    {
        $coverage = $result['observedCoverage'] ?? null;
        $analysis = $result['analysis'] ?? null;
        if ($coverage === null || $analysis === null) {
            return;
        }
        $fullyCovered = count($coverage['analyzedFiles']) === count($analysis['selection']['files'])
            && count($coverage['diagnostics']) === 0
            && count($coverage['unsupported']) === 0;
        if ($fullyCovered) {
            $ctx->addIssue(
                'an incomplete analysis must show a coverage gap (missing files, diagnostics, or unsupported context)',
                ['state'],
            );
        }
    }

    /** @param array<string, mixed> $result */
    private static function validateIncomplete(array $result, RefinementContext $ctx): void
    {
        if (!array_key_exists('analysis', $result)) {
            $ctx->addIssue('an incomplete analysis must carry its analysis identity', ['analysis']);
        }
        if (!array_key_exists('observedCoverage', $result)) {
            $ctx->addIssue('an incomplete analysis must carry what it did observe', ['observedCoverage']);
        }
        if (!array_key_exists('reason', $result)) {
            $ctx->addIssue('an incomplete analysis must carry a reason (what could not be analyzed)', ['reason']);
        }
        self::requireCoverageWithinSelection($result, $ctx);
        self::requireCoverageGap($result, $ctx);
    }

    /**
     * A complete analysis observed exactly its selection — no diagnostics, no
     * unsupported context, and never fewer files than intended. Empty or
     * partial output cannot establish complete coverage (§16.2).
     *
     * @param array<string, mixed> $result
     */
    private static function requireCompleteCoverage(array $result, RefinementContext $ctx): void
    {
        $coverage = $result['observedCoverage'] ?? null;
        if ($coverage === null) {
            return;
        }
        if (count($coverage['diagnostics']) > 0) {
            $ctx->addIssue('a complete analysis carries no diagnostics', ['observedCoverage', 'diagnostics']);
        }
        if (count($coverage['unsupported']) > 0) {
            $ctx->addIssue('a complete analysis carries no unsupported context', ['observedCoverage', 'unsupported']);
        }
        $intended = implode("\n", array_column($result['analysis']['selection']['files'] ?? [], 'path'));
        if (implode("\n", $coverage['analyzedFiles']) !== $intended) {
            $ctx->addIssue(
                'a complete analysis must have observed exactly its selected files — empty or partial output cannot establish complete coverage',
                ['observedCoverage', 'analyzedFiles'],
            );
        }
    }

    /** @param array<string, mixed> $result */
    private static function validateComplete(array $result, RefinementContext $ctx): void
    {
        if (!array_key_exists('analysis', $result)) {
            $ctx->addIssue('a complete analysis must carry its analysis identity', ['analysis']);
        }
        if (!array_key_exists('observedCoverage', $result)) {
            $ctx->addIssue('a complete analysis must carry asserted observed coverage', ['observedCoverage']);
        }
        if (array_key_exists('reason', $result)) {
            $ctx->addIssue('a complete analysis has no failure to explain', ['reason']);
        }
        if (array_key_exists('location', $result)) {
            $ctx->addIssue('location is only meaningful for a failed or partial analysis', ['location']);
        }
        self::requireCompleteCoverage($result, $ctx);
    }

    /** @param array<string, mixed> $result */
    private static function validateState(array $result, RefinementContext $ctx): void
    {
        switch ($result['state']) {
            case 'unrequested':
                self::rejectExtras($result, $ctx, self::UNREQUESTED_FIELDS, 'an unrequested analysis carries no evidence');

                return;
            case 'unavailable':
            case 'unsupported':
                self::validateNeverRan($result, $ctx);

                return;
            case 'incomplete':
                self::validateIncomplete($result, $ctx);

                return;
            case 'complete':
                self::validateComplete($result, $ctx);
        }
    }
}
