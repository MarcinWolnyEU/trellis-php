<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/coverage.ts — source coverage contract (SPEC §3.1,
 * §3.3, §6.4).
 *
 * Every discovered file belongs to exactly one source set. Only `production`
 * and `test` are scored, and they are scored separately; `generated`,
 * `vendored`, `excluded`, and `unsupported` surface are reported as coverage,
 * never counted as clean.
 *
 * Source coverage (how much source of each kind exists — including how much
 * *test* source exists) is a distinct field from analysis completeness (how
 * much of the intended scope was actually measured, SPEC §3.3); the two are
 * never conflated.
 */
final class Coverage
{
    /** Source sets assigned by discovery & classification (SPEC §3.1). */
    public const SOURCE_SETS = ['production', 'test', 'generated', 'vendored', 'declaration-only'];

    /** Coverage scopes reported on a report: the source sets plus the non-source surface. */
    public const COVERAGE_SCOPES = [...self::SOURCE_SETS, 'excluded', 'unsupported'];

    public static function sourceCoverageEntry(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'files' => Z::number()->int()->nonnegative(),
            'sloc' => Z::number()->int()->nonnegative()->optional(),
            'note' => Z::string()->min(1)->optional(),
        ]));
    }

    /**
     * Per-scope coverage on a report. `production` and `test` are always
     * present (they are the scored scopes); the remaining scopes appear when
     * non-empty.
     */
    public static function sourceCoverage(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static function (): ObjectSchema {
            $entry = self::sourceCoverageEntry();

            return Z::strictObject([
                'production' => $entry,
                'test' => $entry,
                'generated' => $entry->optional(),
                'vendored' => $entry->optional(),
                'declaration-only' => $entry->optional(),
                'excluded' => $entry->optional(),
                'unsupported' => $entry->optional(),
            ]);
        });
    }
}
