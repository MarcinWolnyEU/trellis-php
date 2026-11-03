<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/states.ts — analysis states (SPEC §3.3), the honesty
 * layer of every measurement.
 *
 * - `complete` — the measurement ran over its full intended scope.
 * - `incomplete` — part of the scope could not be analyzed (parse errors,
 *   unresolved references, resource exhaustion); the report says what and
 *   where.
 * - `unsupported` — the source is outside the analyzed language set;
 *   reported as coverage, never cleanliness.
 * - `not-applicable` — the measurement is genuinely meaningless for the
 *   scope; documented per metric, never used to hide an analysis failure.
 */
final class States
{
    public const ANALYSIS_STATES = ['complete', 'incomplete', 'unsupported', 'not-applicable'];

    /** Report-level completeness values (SPEC §6.4). */
    public const COMPLETENESS = ['complete', 'incomplete'];

    public static function analysisState(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::ANALYSIS_STATES));
    }

    /**
     * Report-level completeness (SPEC §6.4): rolled up from metric states.
     * Any `incomplete` metric makes the report `incomplete`; `unsupported` and
     * `not-applicable` are honest states and do not degrade completeness.
     */
    public static function completeness(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::COMPLETENESS));
    }

    /**
     * @param list<string> $states analysis states
     * @return 'complete'|'incomplete'
     */
    public static function rollUpCompleteness(array $states): string
    {
        return in_array('incomplete', $states, true) ? 'incomplete' : 'complete';
    }
}
