<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/safeguard.ts — safeguard result contract (SPEC §5.5,
 * §6.3).
 *
 * A safeguard result is configuration evidence about a hook or check —
 * never a metric, and it contributes nothing to the sloppiness index in
 * either direction (§3.2, §5.5). Evidence levels:
 *
 * - `absent` — no configuration surface found (must carry no locations).
 * - `configured` — configuration exists (must carry at least one location).
 * - `structurally-wired` — configuration is verifiably connected to an
 *   enforcement point (must carry at least one location).
 * - `unknown` — the surface uses unsupported constructs (arbitrary shell,
 *   executable config) — explicitly unverified; locations optional.
 *
 * Passing execution is never inferred (§5.5): this schema cannot express a
 * "passing" state at all.
 */
final class Safeguard
{
    public const EVIDENCE_LEVELS = ['absent', 'configured', 'structurally-wired', 'unknown'];

    /** Where the configuration evidence was found; `range` when it is a located reference. */
    public static function safeguardLocation(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => Primitives::relativePath(),
            'range' => Finding::range()->optional(),
        ]));
    }

    public static function safeguardResult(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'id' => Primitives::dottedId(),
            'evidence' => Z::enum(self::EVIDENCE_LEVELS),
            'locations' => Z::array(self::safeguardLocation()),
            'notes' => Z::string()->min(1)->optional(),
        ])->superRefine(static function (array $result, RefinementContext $ctx): void {
            if ($result['evidence'] === 'absent' && count($result['locations']) > 0) {
                $ctx->addIssue('an absent safeguard carries no locations', ['locations']);
            }
            if (
                ($result['evidence'] === 'configured' || $result['evidence'] === 'structurally-wired')
                && count($result['locations']) === 0
            ) {
                $ctx->addIssue("a {$result['evidence']} safeguard must point at its configuration surface", ['locations']);
            }
        }));
    }
}
