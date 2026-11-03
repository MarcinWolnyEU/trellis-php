<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Contract\LineOverlap;

/**
 * Port of src/report/clone-context.ts — the review context appended to a
 * native clone-group finding from its additive `facts.lineOverlap` (v1).
 *
 * Older/malformed/unknown facts are never interpreted as an observed absence:
 * anything that does not validate against the line-overlap contract renders
 * as "unknown".
 */
final class CloneContext
{
    /**
     * The suffix for a finding's rendered summary: empty for every other kind
     * and for observed non-overlap, guidance for observed overlap, "unknown"
     * when the metadata is absent or unreadable.
     *
     * @param array<string, mixed> $finding
     */
    public static function cloneReviewContext(array $finding): string
    {
        if ($finding['kind'] !== 'duplication.clone-group') {
            return '';
        }
        $facts = $finding['facts'] ?? null;
        $lineOverlap = is_array($facts) ? ($facts['lineOverlap'] ?? null) : null;
        $parsed = LineOverlap::lineOverlap()->safeParse($lineOverlap);
        if (!$parsed->success) {
            return ' · line overlap: unknown (metadata unavailable)';
        }
        if (!$parsed->data['overlaps']) {
            return '';
        }

        return ' · line overlap: these matches overlap within one file; review the repeated structure '
            . 'before treating them as separate implementations to consolidate. '
            . 'Line overlap does not prove token overlap or semantic duplication; see JSON facts.lineOverlap for ranges.';
    }
}
