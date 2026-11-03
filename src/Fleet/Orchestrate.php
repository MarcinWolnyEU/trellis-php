<?php

declare(strict_types=1);

namespace Trellis\Fleet;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;
use Trellis\Audit\Run as AuditRun;
use Trellis\Standards\Drift;

/**
 * Port of src/fleet/orchestrate.ts — fleet orchestration (SPEC §11,
 * trellis-8366): audit every target in a loaded fleet sequentially through
 * the **same deterministic core** a single-repo run uses, and assemble the
 * aggregate `FleetReport`.
 *
 * Each target folds {@see AuditRun::runWorkspaceAudit()} — the exact service
 * `trellis audit` and the SDK's `Client::audit()` call — so a fleet audit and
 * an independent core audit of the same workspace can never drift (the tests
 * prove the measurement payloads are deep-equal). The entry preserves the
 * target's whole §6.4 report (findings, completeness, metrics) plus the
 * declarative §9 policy assessment over the target's own configuration;
 * nothing is re-aggregated or re-scored at the fleet level.
 *
 * **Standards drift stays a separate capability (SPEC §11).** Each target
 * also runs {@see Drift::driftRepo()} with its `canonical` options, and the
 * per-state counts ride along on the entry — but drift never enters the
 * sloppiness index, the policy assessment, or the fleet exit policy. A drift
 * failure (e.g. an unbundled canonical version) degrades to `driftError` on
 * an otherwise healthy entry; it never eats the audit.
 *
 * **Partial-failure isolation:** a target whose path is missing/unreadable,
 * or whose audit throws (e.g. an invalid `trellis.yaml`), becomes a
 * per-target error entry — the fleet keeps going and the surviving targets
 * still score. One bad repo never aborts the run.
 *
 * **Per-target provider scope (SPEC §16, trellis-f3e5).** Optional provider
 * selection rides each target's own configuration (the `providers` block of
 * its `trellis.yaml` or explicit `config`) through the same core service —
 * the fleet holds no provider logic, planning or policy of its own. Every
 * target folds its own isolated audit call, so nothing provider-related is
 * shared across targets; a target that requests no provider stays identical
 * to a native-only audit, and provider evidence never enters the index, the
 * summary counts or the exit rollup. The fleet stays sequential (bounded
 * concurrency of one). In trellis-php phase 1 every requested provider is
 * located `unsupported` evidence (conventions §6.7) and nothing is staged.
 *
 * **Stateless by default (SPEC §8, §10).** With `history` on, each target's
 * run appends to the central audit history and the entry carries the index
 * move against the repo's previous compatible run; without it the fleet
 * opens no database.
 *
 * Shapes (plain arrays, upstream key order):
 *
 * - `FleetTargetOk` `{id, path, ok: true, report, policy, drift:
 *   array<DriftState, int>|null, driftError: string|null, previousIndex:
 *   int|float|null, indexDelta: int|float|null}`;
 * - `FleetTargetErr` `{id, path, ok: false, error}`;
 * - `FleetReport` `{auditedAt, entries, summary: {ok, error, policyFailed}}`.
 *
 * `FleetRunDeps` (all optional): `audit` (`callable(string $root, array
 * $opts): array` — defaults to the real audit service), `drift`
 * (`callable(string $repoPath, array $opts): array`), `pathExists`
 * (`callable(string $absPath): bool`), `now` (`DateTimeInterface`, pinned
 * across the fleet so every entry shares one `auditedAt`), `history`
 * (`bool`), `db` (`string`, meaningful only with `history`).
 */
final class Orchestrate
{
    /**
     * Audit every target in `$fleet` sequentially through the deterministic
     * core and return the aggregate `FleetReport` (see the class docblock).
     *
     * @param array{defaults: array<string, mixed>, targets: list<array<string, mixed>>, baseDir?: string} $fleet
     * @param array{audit?: callable(string, array<string, mixed>): array<string, mixed>, drift?: callable(string, array<string, mixed>): array<string, mixed>, pathExists?: callable(string): bool, now?: DateTimeInterface, history?: bool, db?: string} $deps
     * @return array{auditedAt: string, entries: list<array<string, mixed>>, summary: array{ok: int, error: int, policyFailed: int}}
     */
    public static function runFleet(array $fleet, array $deps = []): array
    {
        $audit = $deps['audit'] ?? AuditRun::runWorkspaceAudit(...);
        $drift = $deps['drift'] ?? Drift::driftRepo(...);
        $pathExists = $deps['pathExists'] ?? self::realPathExists(...);
        $now = $deps['now'] ?? new DateTimeImmutable();

        $entries = [];
        foreach ($fleet['targets'] as $target) {
            $entries[] = self::runTarget($target, $fleet['defaults'], $audit, $drift, $pathExists, $deps, $now);
        }

        $ok = count(array_filter($entries, static fn(array $e): bool => $e['ok']));
        $policyFailed = count(array_filter($entries, static fn(array $e): bool => $e['ok'] && $e['policy']['failed']));

        return [
            'auditedAt' => self::isoTimestamp($now),
            'entries' => $entries,
            'summary' => ['ok' => $ok, 'error' => count($entries) - $ok, 'policyFailed' => $policyFailed],
        ];
    }

    /** True iff `$absPath` is a readable directory — the real per-target path guard. */
    private static function realPathExists(string $absPath): bool
    {
        return is_dir($absPath) && is_readable($absPath);
    }

    /**
     * Audit one target through the deterministic core and shape its entry
     * (failures isolated).
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $deps
     * @return array<string, mixed>
     */
    private static function runTarget(
        array $target,
        array $defaults,
        callable $audit,
        callable $drift,
        callable $pathExists,
        array $deps,
        DateTimeInterface $now,
    ): array {
        $id = $target['spec']['id'];
        $path = $target['absPath'];
        if (!$pathExists($path)) {
            return ['id' => $id, 'path' => $path, 'ok' => false, 'error' => 'path not found or not a directory'];
        }
        try {
            $options = [];
            if (isset($target['absConfigPath'])) {
                $options['configPath'] = $target['absConfigPath'];
            }
            if (($deps['history'] ?? false) === true) {
                $options['history'] = true;
                if (isset($deps['db'])) {
                    $options['db'] = $deps['db'];
                }
            }
            $options['now'] = $now;
            $result = $audit($path, $options);
            $driftResult = self::runDrift($target, $defaults, $drift);
            $previousIndex = $result['baseline']['score']['index'] ?? null;

            return [
                'id' => $id,
                'path' => $path,
                'ok' => true,
                'report' => $result['report'],
                'policy' => $result['policy'],
                'drift' => $driftResult['summary'],
                'driftError' => $driftResult['error'],
                'previousIndex' => $previousIndex,
                'indexDelta' => $previousIndex === null ? null : $result['report']['score']['index'] - $previousIndex,
            ];
        } catch (Throwable $error) {
            return ['id' => $id, 'path' => $path, 'ok' => false, 'error' => $error->getMessage()];
        }
    }

    /**
     * Run the separate drift capability for one target, isolating its failure
     * from the audit.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $defaults
     * @return array{summary: array<string, int>|null, error: string|null}
     */
    private static function runDrift(array $target, array $defaults, callable $drift): array
    {
        try {
            return [
                'summary' => $drift($target['absPath'], Targets::targetDriftOptions($target, $defaults))['summary'],
                'error' => null,
            ];
        } catch (Throwable $error) {
            return ['summary' => null, 'error' => $error->getMessage()];
        }
    }

    /** `Date.prototype.toISOString()`: UTC, millisecond precision, `Z` suffix. */
    private static function isoTimestamp(DateTimeInterface $now): string
    {
        return DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }
}
