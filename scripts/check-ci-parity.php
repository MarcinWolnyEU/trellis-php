<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Trellis\Safeguards\Shell;

require_once __DIR__ . '/lib/ScriptSupport.php';
require_once __DIR__ . '/check-all.php';

/**
 * Port of scripts/check-ci-parity.ts — the CI <-> `check:all` parity drift
 * detector (fleet-canonical port of warren's original, generalized for the
 * os-eco check:all standard).
 *
 * It takes the resolved gate manifest from {@see CheckAll::gates()} as the
 * single source of truth, parses every `.github/workflows/ci*.yml`, and fails
 * when any composer script invoked by a CI `run:` step is not transitively
 * reachable from the gate manifest — i.e. when CI enforces something
 * `composer check:all` does not exercise locally.
 *
 * Script references (in CI steps and in composer.json script bodies) use the
 * exact grammar trellis-php's own safeguard inspection uses
 * ({@see Shell::extractRunReferences()}): `@name`, `composer <name>`,
 * `composer run <name>`, `composer run-script <name>`. Composer's built-in
 * commands (`composer install`, `composer validate`, …) are never scripts —
 * the peer of upstream ignoring `bun run scripts/foo.ts` file invocations.
 *
 * Per-repo escape hatches live OUTSIDE this file, in an optional
 * `scripts/ci-parity-config.json`:
 *
 *   {
 *     "aliases": { "test:ci": "check:coverage" },
 *     "ciOnly": ["report:test-timing", "report:quality-metrics"]
 *   }
 *
 *   - `aliases` maps a CI-side script name onto a canonical gate-reachable
 *     equivalent (same gate, different reporter / preamble).
 *   - `ciOnly` is the explicit allowlist of intentionally CI-only scripts
 *     (summaries / setup with no local equivalent); justify each entry in
 *     the config's "$comment".
 *
 * Anything outside those two sinks is drift: grow the manifest, change the
 * workflow, or add a justified escape-hatch entry.
 *
 * CLI:
 *   php scripts/check-ci-parity.php
 *
 * @phpstan-type ParityConfig array{aliases: array<string, string>, ciOnly: list<string>}
 * @phpstan-type CiInvocation array{workflow: string, job: string, step: int, script: string}
 * @phpstan-type ParityFailure array{workflow: string, job: string, step: int, script: string, canonical: string, reason: string}
 */
final class CheckCiParity
{
    public const WORKFLOWS_DIR = CheckAll::REPO_ROOT . '/.github/workflows';
    public const PARITY_CONFIG = __DIR__ . '/ci-parity-config.json';
    private const ROOT_GATE = 'check:all';

    /** @return ParityConfig */
    public static function loadParityConfig(string $configPath = self::PARITY_CONFIG): array
    {
        $text = ScriptSupport::readIfExists($configPath);
        if ($text === null) {
            return ['aliases' => [], 'ciOnly' => []];
        }
        $raw = ScriptSupport::decodeObject($text, $configPath);
        $aliases = [];
        foreach (self::arrayMember($raw, 'aliases') as $from => $to) {
            if (is_string($to)) {
                $aliases[(string) $from] = $to;
            }
        }
        $ciOnly = array_values(array_filter(self::arrayMember($raw, 'ciOnly'), is_string(...)));

        return ['aliases' => $aliases, 'ciOnly' => $ciOnly];
    }

    /**
     * Composer script names a shell command invokes, line by line.
     *
     * @return list<string>
     */
    public static function extractComposerRunTargets(string $command): array
    {
        $out = [];
        foreach (preg_split('/\R/', $command) ?: [] as $line) {
            array_push($out, ...Shell::extractRunReferences($line));
        }

        return $out;
    }

    /**
     * The host repo's composer.json scripts (each normalized to its commands).
     *
     * @return array<string, list<string>>
     */
    public static function loadScripts(string $composerJsonPath = CheckAll::REPO_ROOT . '/composer.json'): array
    {
        return ScriptSupport::loadComposerScripts($composerJsonPath);
    }

    /**
     * Everything reachable from the gate manifest: the manifest itself, the
     * check:all / verify entry points, and the transitive closure of script
     * references in script bodies.
     *
     * @param array<string, list<string>> $scripts
     * @param list<string> $gates
     * @return array<string, true> the reachable script names (as a set)
     */
    public static function computeReachable(array $scripts, array $gates): array
    {
        $reachable = [];
        $stack = [self::ROOT_GATE, 'verify', ...$gates];
        while ($stack !== []) {
            $name = array_pop($stack);
            if (isset($reachable[$name])) {
                continue;
            }
            $reachable[$name] = true;
            foreach ($scripts[$name] ?? [] as $command) {
                foreach (self::extractComposerRunTargets($command) as $dep) {
                    if (!isset($reachable[$dep])) {
                        $stack[] = $dep;
                    }
                }
            }
        }

        return $reachable;
    }

    /**
     * Every composer script a workflow's `run:` steps invoke.
     *
     * @return list<CiInvocation>
     */
    public static function extractCiInvocations(string $filePath, string $repoRoot = CheckAll::REPO_ROOT): array
    {
        $doc = self::parseWorkflow($filePath);
        $workflow = ScriptSupport::relative(realpath($repoRoot) ?: $repoRoot, realpath($filePath) ?: $filePath);
        $out = [];
        foreach (self::arrayMember($doc, 'jobs') as $jobName => $job) {
            foreach (array_values(self::arrayMember($job, 'steps')) as $index => $step) {
                $run = is_array($step) ? ($step['run'] ?? null) : null;
                if (!is_string($run)) {
                    continue;
                }
                foreach (self::extractComposerRunTargets($run) as $script) {
                    $out[] = ['workflow' => $workflow, 'job' => (string) $jobName, 'step' => $index, 'script' => $script];
                }
            }
        }

        return $out;
    }

    /** The decoded workflow YAML, or null when the file is missing or does not parse. */
    private static function parseWorkflow(string $filePath): mixed
    {
        try {
            return Yaml::parse(ScriptSupport::readIfExists($filePath) ?? '');
        } catch (ParseException) {
            return null;
        }
    }

    /**
     * The array under `$key` of a decoded YAML/JSON node, or `[]` when the
     * node or the member is not an array.
     *
     * @return array<mixed>
     */
    private static function arrayMember(mixed $node, string $key): array
    {
        return is_array($node) && is_array($node[$key] ?? null) ? $node[$key] : [];
    }

    /**
     * Gate workflows only (ci*.yml / ci*.yaml) — release/publish orchestration
     * is intentionally out-of-band from the per-PR gate.
     *
     * @return list<string>
     */
    public static function listCiWorkflows(string $dir = self::WORKFLOWS_DIR): array
    {
        $entries = is_dir($dir) ? scandir($dir) : false;
        if ($entries === false) {
            return [];
        }
        $files = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry, 'ci') && (str_ends_with($entry, '.yml') || str_ends_with($entry, '.yaml'))) {
                $files[] = $dir . '/' . $entry;
            }
        }
        usort($files, strcmp(...));

        return $files;
    }

    /**
     * @param list<CiInvocation> $invocations
     * @param array<string, true> $reachable
     * @param ParityConfig $config
     * @return list<ParityFailure>
     */
    public static function evaluateParity(array $invocations, array $reachable, array $config): array
    {
        $failures = [];
        foreach ($invocations as $invocation) {
            $canonical = $config['aliases'][$invocation['script']] ?? $invocation['script'];
            if (in_array($canonical, $config['ciOnly'], true) || isset($reachable[$canonical])) {
                continue;
            }
            $reason = $canonical === $invocation['script']
                ? sprintf('not reachable from %s', self::ROOT_GATE)
                : sprintf('aliased to "%s", which is not reachable from %s', $canonical, self::ROOT_GATE);
            $failures[] = $invocation + ['canonical' => $canonical, 'reason' => $reason];
        }

        return $failures;
    }

    /** @return array{invocations: list<CiInvocation>, reachable: array<string, true>, failures: list<ParityFailure>} */
    public static function checkParity(): array
    {
        $reachable = self::computeReachable(self::loadScripts(), CheckAll::gates());
        $invocations = [];
        foreach (self::listCiWorkflows() as $workflow) {
            array_push($invocations, ...self::extractCiInvocations($workflow));
        }

        return [
            'invocations' => $invocations,
            'reachable' => $reachable,
            'failures' => self::evaluateParity($invocations, $reachable, self::loadParityConfig()),
        ];
    }

    public static function main(): int
    {
        ['invocations' => $invocations, 'reachable' => $reachable, 'failures' => $failures] = self::checkParity();
        if ($failures === []) {
            printf(
                "✓ CI parity: %d composer script invocation(s) across CI workflows, all reachable from \"%s\" (%d scripts in graph).\n",
                count($invocations),
                self::ROOT_GATE,
                count($reachable),
            );

            return 0;
        }
        fwrite(STDERR, sprintf(
            "✗ CI parity drift: %d CI step(s) invoke a script that is not reachable from \"%s\":\n\n",
            count($failures),
            self::ROOT_GATE,
        ));
        foreach ($failures as $f) {
            fwrite(STDERR, sprintf("  %s (job=%s, step=%d): composer %s — %s\n", $f['workflow'], $f['job'], $f['step'], $f['script'], $f['reason']));
        }
        fwrite(STDERR, <<<'TXT'

            Fix one of:
              - Wire the script into the GATES manifest / a gate's script body.
              - Change CI to invoke a script that is already reachable.
              - If the step is intentionally CI-only (summary / setup with no local
                equivalent), add it to "ciOnly" in scripts/ci-parity-config.json with a
                justification in the config's "$comment".
              - If two scripts run the same gate under different names, map the CI name
                to its canonical equivalent in "aliases" in scripts/ci-parity-config.json.

            TXT);

        return 1;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    require_once __DIR__ . '/../vendor/autoload.php';
    exit(CheckCiParity::main());
}
