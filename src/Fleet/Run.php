<?php

declare(strict_types=1);

namespace Trellis\Fleet;

use DateTimeInterface;
use Trellis\Audit\AuditRunError;

/**
 * Port of src/fleet/run.ts — load targets and audit each workspace through
 * the shared core, with opt-in history: the fleet service the CLI's
 * `trellis fleet` and the SDK's `Client::fleet()` both fold.
 *
 * `FleetRunOptions` (mirrors the CLI flags): `history?` (opt-in persistence,
 * SPEC §10: record each target's run and resolve stored baselines; default
 * `false`), `db?` (SQLite history path, meaningful only with `history`;
 * defaults to `$TRELLIS_DB` or `~/.trellis-php/trellis.db`), `now?`
 * (`DateTimeInterface` pinned across the whole pass; defaults to now).
 */
final class Run
{
    /**
     * Load the fleet at `$targetsPath` and audit every target through the
     * deterministic core, returning the aggregate `FleetReport`. A per-target
     * failure is isolated into an error entry without aborting the fleet
     * (SPEC §11); a malformed `targets.yaml` throws {@see TargetsError}; `db`
     * without `history` throws {@see AuditRunError}.
     *
     * @param array{history?: bool, db?: string|null, now?: DateTimeInterface} $opts
     * @return array{auditedAt: string, entries: list<array<string, mixed>>, summary: array{ok: int, error: int, policyFailed: int}}
     * @throws TargetsError|AuditRunError
     */
    public static function runFleetTargets(string $targetsPath = Targets::TARGETS_FILE, array $opts = []): array
    {
        $history = ($opts['history'] ?? false) === true;
        if (isset($opts['db']) && !$history) {
            throw new AuditRunError(
                'db is meaningful only with history: fleet runs are stateless by default (SPEC §10) — '
                    . 'pass --history (CLI) or history: true (SDK) to record the runs',
            );
        }
        $fleet = Targets::loadFleet($targetsPath);
        $deps = [];
        if (isset($opts['now'])) {
            $deps['now'] = $opts['now'];
        }
        if ($history) {
            $deps['history'] = true;
            if (isset($opts['db'])) {
                $deps['db'] = $opts['db'];
            }
        }

        return Orchestrate::runFleet($fleet, $deps);
    }
}
