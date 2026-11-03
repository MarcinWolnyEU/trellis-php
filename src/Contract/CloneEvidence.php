<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\DiscriminatedUnionSchema;
use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/clone-evidence.ts — clone evidence contract (SPEC
 * §16.5).
 *
 * Duplication evidence comes in two distinct units that are declared
 * without ever being equated:
 *
 * - a **pair** — exactly two locations that matched (jscpd reports pairs);
 * - a **group** — one content-identical run shared by two or more members
 *   (the native detector reports groups).
 *
 * Pairs and groups are different units with different semantics (token vs.
 * literal normalization, similarity thresholds): they are never summed,
 * merged, or converted into one another implicitly — a provider's pair
 * counts and the native group counts stay separate evidence.
 *
 * Near-match similarity is **nontransitive** (connected components over near
 * matches do not form safe equivalence groups), so `near` evidence is
 * pair-only — a group structurally cannot carry it.
 */
final class CloneEvidence
{
    /** Match modes (jscpd exact / normalized / near passes). */
    public const CLONE_MATCH_MODES = ['exact', 'normalized', 'near'];

    public static function cloneMatchMode(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::CLONE_MATCH_MODES));
    }

    /** A clone evidence location: repo-relative path plus a valid line range. */
    public static function cloneLocation(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => Primitives::relativePath(),
            'range' => Finding::range(),
        ]));
    }

    /**
     * Deterministic location order: path, then start line/column, then end line.
     *
     * @param array{path: string, range: array{start: array{line: int, column?: int}, end: array{line: int, column?: int}}} $a
     * @param array{path: string, range: array{start: array{line: int, column?: int}, end: array{line: int, column?: int}}} $b
     */
    public static function compareCloneLocations(array $a, array $b): int
    {
        if ($a['path'] !== $b['path']) {
            return strcmp($a['path'], $b['path']) < 0 ? -1 : 1;
        }
        if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
            return $a['range']['start']['line'] - $b['range']['start']['line'];
        }
        $aColumn = $a['range']['start']['column'] ?? 0;
        $bColumn = $b['range']['start']['column'] ?? 0;
        if ($aColumn !== $bColumn) {
            return $aColumn - $bColumn;
        }

        return $a['range']['end']['line'] - $b['range']['end']['line'];
    }

    /**
     * A clone **pair**: exactly two distinct, deterministically ordered member
     * locations (the weaker first, §3.2 determinism).
     */
    public static function clonePair(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Z::literal('pair'),
            'matchMode' => self::cloneMatchMode(),
            'members' => Z::tuple([self::cloneLocation(), self::cloneLocation()]),
        ])->superRefine(static function (array $pair, RefinementContext $ctx): void {
            [$first, $second] = $pair['members'];
            $order = self::compareCloneLocations($first, $second);
            if ($order === 0) {
                $ctx->addIssue("a clone pair's members must be two distinct locations", ['members']);

                return;
            }
            if ($order > 0) {
                $ctx->addIssue('clone pair members must be in deterministic location order', ['members']);
            }
        }));
    }

    /**
     * Group match modes: `near` is excluded — near-match similarity is
     * nontransitive and cannot safely form equivalence groups.
     */
    public static function groupMatchMode(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => self::cloneMatchMode()->exclude(['near']));
    }

    /**
     * A clone **group**: one content-identical run shared by at least two
     * members, in strictly ascending deterministic location order (unique,
     * sorted). Never equated with pairs.
     */
    public static function cloneGroupEvidence(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Z::literal('group'),
            'matchMode' => self::groupMatchMode(),
            'members' => Z::array(self::cloneLocation())->min(2),
        ])->superRefine(static function (array $group, RefinementContext $ctx): void {
            $members = $group['members'];
            $count = count($members);
            for ($i = 1; $i < $count; $i++) {
                if (self::compareCloneLocations($members[$i - 1], $members[$i]) >= 0) {
                    $ctx->addIssue(
                        'clone group members must be distinct and in deterministic location order',
                        ['members', $i],
                    );

                    return;
                }
            }
        }));
    }

    /** Clone evidence: a pair or a group — distinct units, never equated. */
    public static function cloneEvidence(): DiscriminatedUnionSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): DiscriminatedUnionSchema => Z::discriminatedUnion('kind', [
            self::clonePair(),
            self::cloneGroupEvidence(),
        ]));
    }
}
