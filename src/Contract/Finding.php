<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/finding.ts — finding contract (SPEC §6.2).
 *
 * A finding is a located piece of evidence: a repo-relative path and a line
 * range, plus a stable, versioned kind (hotspot function, clone group, cycle
 * group, broken hook reference, …). Producers order findings deterministically
 * (§3.2); the schema guarantees each finding is well-located and its range
 * is valid (end never precedes start).
 */
final class Finding
{
    /** A source position: 1-based line, optional 1-based column. */
    public static function position(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'line' => Z::number()->int()->min(1),
            'column' => Z::number()->int()->min(1)->optional(),
        ]));
    }

    /** A half-open-friendly line range; `end` never precedes `start`. */
    public static function range(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'start' => self::position(),
            'end' => self::position(),
        ])->superRefine(static function (array $range, RefinementContext $ctx): void {
            if ($range['end']['line'] < $range['start']['line']) {
                $ctx->addIssue('range end must not precede range start', ['end']);

                return;
            }
            if (
                $range['end']['line'] === $range['start']['line']
                && isset($range['start']['column'], $range['end']['column'])
                && $range['end']['column'] < $range['start']['column']
            ) {
                $ctx->addIssue('range end column must not precede start column on the same line', ['end', 'column']);
            }
        }));
    }

    public static function historicalFinding(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Primitives::dottedId(),
            'path' => Primitives::relativePath(),
            'range' => self::range(),
            'summary' => Z::string()->min(1),
            'facts' => Z::record(Z::string(), Z::unknown())->optional(),
        ]));
    }

    /** Modern identity is scoped to native hotspots; historical absence stays absence. */
    public static function finding(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => self::historicalFinding()
            ->extend(['identity' => HotspotIdentity::hotspotIdentity()->optional()])
            ->superRefine(static function (array $finding, RefinementContext $ctx): void {
                if (array_key_exists('identity', $finding) && $finding['kind'] !== 'complexity.hotspot') {
                    $ctx->addIssue('identity requires complexity.hotspot', ['identity']);
                }
            }));
    }
}
