<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/metric.ts — metric value contract (SPEC §6.1).
 *
 * A metric is a deterministic numeric measurement with a unit and, where
 * meaningful, a numerator/denominator pair (e.g. duplicated lines / analyzed
 * lines). Raw metrics are reported separately from their score contributions
 * (SPEC §3.2) — this schema carries only the raw measurement; scoring
 * contributions live on the report's `score` (§6.4).
 *
 * State invariants (SPEC §3.3, §6 intro — no misleading `complete` states):
 *
 * - `complete` must carry a finite `value` and no `reason`.
 * - `incomplete` must carry a `reason` (what could not be analyzed, §3.3);
 *   a partial `value` is allowed but never required.
 * - `unsupported` / `not-applicable` must not carry a `value` — the
 *   measurement did not happen, so there is nothing to show.
 */
final class Metric
{
    public static function metricValue(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'id' => Primitives::dottedId(),
            'state' => States::analysisState(),
            'value' => Primitives::finiteNumber()->optional(),
            'unit' => Z::string()->min(1),
            'numerator' => Primitives::finiteNumber()->nonnegative()->optional(),
            'denominator' => Primitives::finiteNumber()->positive()->optional(),
            'reason' => Z::string()->min(1)->optional(),
            'detail' => Z::record(Z::string(), Z::unknown())->optional(),
        ])->superRefine(self::checkStateInvariants(...)));
    }

    /**
     * The state invariants of the class docblock, as located issues: the
     * value rules, then the reason rules, then the numerator/denominator pair.
     *
     * @param array<string, mixed> $metric
     */
    private static function checkStateInvariants(array $metric, RefinementContext $ctx): void
    {
        self::checkValuePresence($metric, $ctx);
        self::checkReasonPresence($metric, $ctx);
        if (array_key_exists('numerator', $metric) !== array_key_exists('denominator', $metric)) {
            $ctx->addIssue('numerator/denominator are a pair: both present or both absent', ['denominator']);
        }
    }

    /**
     * `complete` must carry a value; `unsupported` / `not-applicable` must not.
     *
     * @param array<string, mixed> $metric
     */
    private static function checkValuePresence(array $metric, RefinementContext $ctx): void
    {
        $state = $metric['state'];
        $hasValue = array_key_exists('value', $metric);
        if ($state === 'complete' && !$hasValue) {
            $ctx->addIssue('a complete metric must carry a finite value', ['value']);
        }
        if (($state === 'unsupported' || $state === 'not-applicable') && $hasValue) {
            $ctx->addIssue("a {$state} metric must not carry a value", ['value']);
        }
    }

    /**
     * `incomplete` must carry a reason; no other state may.
     *
     * @param array<string, mixed> $metric
     */
    private static function checkReasonPresence(array $metric, RefinementContext $ctx): void
    {
        $state = $metric['state'];
        $hasReason = array_key_exists('reason', $metric);
        if ($state === 'incomplete' && !$hasReason) {
            $ctx->addIssue('an incomplete metric must carry a reason (what could not be analyzed)', ['reason']);
        }
        if ($state !== 'incomplete' && $hasReason) {
            $ctx->addIssue('reason is only meaningful on an incomplete metric', ['reason']);
        }
    }
}
