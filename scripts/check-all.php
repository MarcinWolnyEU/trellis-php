<?php

declare(strict_types=1);

namespace Trellis\Scripts;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/check-all.ts — the canonical quiet runner for the os-eco
 * fleet `check:all` standard (docs/check-all-standard.md at the os-eco root).
 *
 * Per-repo variation comes exclusively from composer.json: the runner resolves
 * its gate manifest by filtering the canonical ordered gate list against the
 * scripts the host repo actually defines. Core gates are mandatory (a repo
 * missing one fails the run); conditional gates (check:bundle-size,
 * gen:docs:check, gen:openapi:check, and trellis-php's check:security-data) run only where composer.json defines
 * them. Upstream's `typecheck` gate is `analyse` here (PHPStan is the peer of
 * `tsc --noEmit`).
 *
 * Output contract ("quiet"):
 *   - one aligned `<status> <gate> (N.Ns)` line per gate
 *   - a one-line tally on success
 *   - on failure: the failing gate names plus parsed failure signatures from
 *     the captured output — never the full log
 *   - CHECK_ALL_VERBOSE=1 streams every gate's full output instead
 *   - --bail stops at the first failing gate
 *
 * Each gate runs as `composer run-script <gate>` through the Composer binary
 * that launched `composer check:all` (`COMPOSER_BINARY`), falling back to
 * `composer` on PATH.
 *
 * CLI:
 *   php scripts/check-all.php [--bail]
 *
 * @phpstan-type GateResult array{gate: string, ok: bool, seconds: float, output: string}
 */
final class CheckAll
{
    public const REPO_ROOT = __DIR__ . '/..';

    /**
     * The frozen, ordered gate vocabulary. Cheap static gates first,
     * conditional gates next, the expensive test+coverage gate second-to-last,
     * and the CI-parity meta-gate always LAST so it sees the final manifest.
     * trellis-php's conditional gates: `check:security-data` (the bundled PHP
     * datasets), `check:security` (`composer audit`; needs the network),
     * `check:rector` (Rector's dead-code set, dry run) and `check:perf` (the
     * corpus runtime and memory budgets, the slowest after the tests).
     *
     * @var list<array{name: string, conditional: bool}>
     */
    public const CANONICAL_GATES = [
        ['name' => 'lint', 'conditional' => false],
        ['name' => 'analyse', 'conditional' => false],
        ['name' => 'check:agents', 'conditional' => false],
        ['name' => 'check:dups', 'conditional' => false],
        ['name' => 'check:deps', 'conditional' => false],
        ['name' => 'check:size', 'conditional' => false],
        ['name' => 'check:debt', 'conditional' => false],
        ['name' => 'check:security-data', 'conditional' => true],
        ['name' => 'check:security', 'conditional' => true],
        ['name' => 'check:rector', 'conditional' => true],
        ['name' => 'check:bundle-size', 'conditional' => true],
        ['name' => 'gen:docs:check', 'conditional' => true],
        ['name' => 'gen:openapi:check', 'conditional' => true],
        ['name' => 'check:perf', 'conditional' => true],
        ['name' => 'check:coverage', 'conditional' => false],
        ['name' => 'check:ci-parity', 'conditional' => false],
    ];

    /**
     * Failure signatures of the PHP gate tools (matched case-sensitively on
     * the trimmed, ANSI-stripped line): Pest `FAILED`/`⨯` lines, the scripts'
     * own `✗` and `[missing-*]` lines, PHPStan `[ERROR]`, table rows
     * (`  12     message`) and raw `file.php:12:` lines, the numbered file
     * lists of PHP-CS-Fixer and Rector, `composer audit`'s `Found N …` line,
     * and PHP fatals.
     */
    private const SIGNATURE_RE = '/^FAILED\b|^⨯ |^✗ |^\[ERROR\]|^\[missing-|^Error: |^PHP (?:Fatal|Parse) error|^\d+\) \S|^\d+\s{2,}\S|\.php:\d+:'
        . '|^Found \d+ (?:security vulnerability advisor|abandoned package)/u';
    /**
     * Budget-ratchet violations (case-insensitive, as upstream), and the
     * seven policy lines of a trellis audit (`src/Compare/Policy.php`,
     * `PolicyEvidence.php`): "is 5 count, over the budgeted max 4",
     * "exceeds the configured maximum 35", and "budgeted metric …" that "is
     * absent", "carries no value", "is not emitted", "names no supported
     * provider analysis" or "has no value".
     */
    private const BUDGET_RE = '/\berror\b.*\bbudget\b|exceeds? .*budget|is below floor|over the budgeted max|exceeds the configured maximum'
        . '|\bbudgeted metric\b.*(?:\bis absent\b|\bcarries no value\b|\bis not emitted\b|\bnames no supported provider analysis\b|\bhas no value\b)/iu';
    /** Passing-test lines never carry a failure signature (Pest lists every test). */
    private const PASS_RE = '/^(?:✓|PASS\b)/u';
    private const ANSI_RE = '/\x1B\[[0-9;?]*[A-Za-z]/';
    private const MAX_SIGNATURE_LINES = 50;
    private const TAIL_FALLBACK_LINES = 25;

    /**
     * The host repo's composer.json scripts (each normalized to its commands).
     *
     * @return array<string, list<string>>
     */
    public static function loadScripts(string $composerJsonPath = self::REPO_ROOT . '/composer.json'): array
    {
        return ScriptSupport::loadComposerScripts($composerJsonPath);
    }

    /**
     * Resolve the host repo's gate manifest: every core gate (whether or not
     * the repo defines it — a missing core gate must fail loudly, not silently
     * narrow the manifest) plus each conditional gate the repo defines.
     *
     * @param array<string, mixed> $scripts
     * @return list<string>
     */
    public static function resolveGates(array $scripts): array
    {
        $gates = [];
        foreach (self::CANONICAL_GATES as $gate) {
            if (!$gate['conditional'] || array_key_exists($gate['name'], $scripts)) {
                $gates[] = $gate['name'];
            }
        }

        return $gates;
    }

    /**
     * The host repo's resolved manifest — the single source of truth that
     * check-ci-parity.php imports.
     *
     * @return list<string>
     */
    public static function gates(): array
    {
        return self::resolveGates(self::loadScripts());
    }

    public static function formatGateLine(string $status, string $gate, float $seconds, int $width): string
    {
        $mark = $status === 'ok' ? '✓' : '✗';

        return sprintf('%s %s (%ss)', $mark, str_pad($gate, $width), ScriptSupport::fixed($seconds, 1));
    }

    /**
     * Pull the failure-relevant lines out of a gate's captured output: known
     * failure signatures when present, otherwise the tail of the output.
     *
     * @return list<string>
     */
    public static function extractFailureSignatures(string $output): array
    {
        $plain = preg_replace(self::ANSI_RE, '', str_replace("\r\n", "\n", $output)) ?? $output;
        $lines = explode("\n", $plain);
        $matched = array_values(array_filter($lines, static function (string $line): bool {
            $text = trim($line);

            return preg_match(self::PASS_RE, $text) !== 1
                && (preg_match(self::SIGNATURE_RE, $text) === 1 || preg_match(self::BUDGET_RE, $text) === 1);
        }));
        if ($matched !== []) {
            return array_slice($matched, 0, self::MAX_SIGNATURE_LINES);
        }
        $nonBlank = array_values(array_filter($lines, static fn(string $line): bool => trim($line) !== ''));

        return array_slice($nonBlank, -self::TAIL_FALLBACK_LINES);
    }

    /**
     * The command that runs one composer script: the launching Composer binary
     * when known (Composer exports `COMPOSER_BINARY` to its scripts; it is a
     * phar run by this PHP), else `composer` from PATH through the shell.
     *
     * @return list<string>|string
     */
    public static function composerCommand(string $script): array|string
    {
        $binary = getenv('COMPOSER_BINARY');
        if (is_string($binary) && $binary !== '' && is_file($binary)) {
            return [PHP_BINARY, $binary, 'run-script', '--no-interaction', $script];
        }

        return 'composer run-script --no-interaction ' . escapeshellarg($script);
    }

    /** @return GateResult */
    private static function runGate(string $gate, bool $verbose): array
    {
        $start = hrtime(true);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $out = $verbose ? null : self::tempFile();
        $err = $verbose ? null : self::tempFile();
        $descriptors = [
            0 => ['file', $null, 'r'],
            1 => $out === null ? STDOUT : ['file', $out, 'w'],
            2 => $err === null ? STDERR : ['file', $err, 'w'],
        ];
        $process = proc_open(self::composerCommand($gate), $descriptors, $pipes, realpath(self::REPO_ROOT) ?: null);
        $exitCode = is_resource($process) ? proc_close($process) : 1;
        $seconds = (hrtime(true) - $start) / 1e9;
        $output = $out === null || $err === null ? '' : self::drain($out) . "\n" . self::drain($err);

        return ['gate' => $gate, 'ok' => $exitCode === 0, 'seconds' => $seconds, 'output' => $output];
    }

    private static function tempFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'check-all-');

        return $file === false ? sys_get_temp_dir() . '/check-all-' . bin2hex(random_bytes(6)) : $file;
    }

    private static function drain(string $file): string
    {
        $text = ScriptSupport::readIfExists($file) ?? '';
        @unlink($file);

        return $text;
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $verbose = getenv('CHECK_ALL_VERBOSE') === '1';
        $bail = in_array('--bail', $argv, true);
        $gates = self::gates();
        $width = array_reduce($gates, static fn(int $w, string $g): int => max($w, strlen($g)), 0);
        $results = [];
        $overallStart = hrtime(true);

        foreach ($gates as $gate) {
            if ($verbose) {
                echo "\n── {$gate} ──\n";
            }
            $result = self::runGate($gate, $verbose);
            $results[] = $result;
            echo self::formatGateLine($result['ok'] ? 'ok' : 'fail', $gate, $result['seconds'], $width), "\n";
            if (!$result['ok'] && $bail) {
                break;
            }
        }

        $failures = array_values(array_filter($results, static fn(array $r): bool => !$r['ok']));
        $totalSeconds = ScriptSupport::fixed((hrtime(true) - $overallStart) / 1e9, 1);

        if ($failures === []) {
            printf("\n%d/%d gates passed (%ss)\n", count($results), count($gates), $totalSeconds);

            return 0;
        }

        $names = implode(', ', array_map(static fn(array $f): string => $f['gate'], $failures));
        fwrite(STDERR, sprintf("\n%d gate(s) failed: %s\n\n", count($failures), $names));
        foreach ($failures as $failure) {
            fwrite(STDERR, "── {$failure['gate']} ──\n");
            foreach (self::extractFailureSignatures($failure['output']) as $line) {
                fwrite(STDERR, "  {$line}\n");
            }
            fwrite(STDERR, "  ↳ re-run: composer {$failure['gate']}  (or CHECK_ALL_VERBOSE=1 composer check:all)\n");
        }

        return 1;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(CheckAll::main(ScriptSupport::argv()));
}
