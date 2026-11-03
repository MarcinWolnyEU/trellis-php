<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/line-overlap.ts — additive native clone facts v1;
 * absence in older reports means unknown.
 */
final class LineOverlap
{
    private static function span(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => Primitives::relativePath(),
            'startLine' => Z::number()->int()->positive(),
            'endLine' => Z::number()->int()->positive(),
        ])->refine(
            static fn(array $span): bool => $span['endLine'] >= $span['startLine'],
            'invalid line span',
        ));
    }

    /**
     * `memberIndexes`: zero-based indexes into the finding's `facts.members`,
     * retaining every occurrence. `spans`: union of inclusive line spans
     * covered by at least two members in the same file.
     */
    public static function lineOverlap(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'version' => Z::literal(1),
            'overlaps' => Z::boolean(),
            'memberIndexes' => Z::array(Z::number()->int()->nonnegative()),
            'spans' => Z::array(self::span()),
        ])->refine(
            static fn(array $value): bool => $value['overlaps']
                ? count($value['memberIndexes']) >= 2 && count($value['spans']) > 0
                : count($value['memberIndexes']) === 0 && count($value['spans']) === 0,
            'overlap flag must agree with affected members and spans',
        ));
    }
}
