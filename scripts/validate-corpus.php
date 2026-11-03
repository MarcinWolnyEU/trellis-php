<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use Composer\InstalledVersions;
use RuntimeException;
use Throwable;
use Trellis\Audit\Audit;
use Trellis\Contract\Schema\Schema;
use Trellis\Contract\Schema\Z;
use Trellis\Contract\Version;
use Trellis\Support\Json;
use Trellis\Support\Num;
use Trellis\Support\Path;

require_once __DIR__ . '/lib/ScriptSupport.php';
require_once __DIR__ . '/corpus-report.php';

/**
 * Port of scripts/validate-corpus.ts — the fixed-corpus validation harness
 * (SPEC §14, trellis-e924).
 *
 * Runs the deterministic audit core over the committed corpus in `corpus/`
 * (fixture workspaces plus the trellis-php checkout itself), records runtime
 * and peak-memory observations against the manifest's explicit budgets, and
 * verifies the paired-refactor expectations — clone removal, branch growth,
 * cycle introduction, and clean-addition dilution — plus the single-entry
 * review checks (small-repo behavior, test separation, incomplete-analysis
 * handling). The record feeds `docs/corpus-validation.md`.
 *
 * The audits themselves are the plain core call ({@see Audit::auditWorkspace()}):
 * no model, no network, no project commands. Timing/memory are record
 * metadata only, never payload (SPEC §3.5).
 *
 * CLI:
 *   php scripts/validate-corpus.php [--corpus <dir>] [--runs N]
 *       [--no-self] [--in-process] [--out <record.json>]
 *   php scripts/validate-corpus.php --measure <abs-root> --id <entry-id>
 *
 * Default measurement spawns a fresh child process per run
 * (`php -d memory_limit=1G scripts/validate-corpus.php --measure …`) so peak
 * memory is clean per audit; `--in-process` is the fast path for tests.
 * Exit 0 when every budget, check, and pair expectation holds, else 1 (an
 * operational error — bad flag, unreadable manifest, failed child — also
 * exits 1).
 *
 * Peak memory: upstream reads Linux VmHWM (peak RSS, falling back to the
 * current RSS). The PHP peer is the Zend allocator's peak,
 * `memory_get_peak_usage()` — the same measure on every OS (Windows has
 * no VmHWM), taken for the one audit: the peak is reset before it and what
 * the process already held is subtracted (see `measureInProcess()`). It
 * excludes the PHP binary's own resident image, so it reads lower than an
 * RSS figure. The
 * record keeps upstream's key names (`peakRssMb`, budget `maxPeakRssMb`).
 *
 * @phpstan-import-type EntrySummary from CorpusReport
 * @phpstan-import-type MetricCheck from CorpusReport
 * @phpstan-import-type CorpusPair from CorpusReport
 * @phpstan-import-type CheckResult from CorpusReport
 * @phpstan-import-type PairAssessment from CorpusReport
 * @phpstan-type CorpusEntry array{id: string, path: string, role: 'single'|'pair-before'|'pair-after', review?: string, pair?: string, budget: array{maxMedianMs: int|float, maxPeakRssMb: int|float}, checks?: array<string, MetricCheck>}
 * @phpstan-type CorpusManifest array{'$comment'?: string, version: 1, runs: int, entries: non-empty-list<CorpusEntry>, pairs: list<CorpusPair>}
 * @phpstan-type RunMeasurement array{durationMs: float, peakRssMb: float}
 * @phpstan-type MeasuredRun array{summary: EntrySummary, measurement: RunMeasurement}
 * @phpstan-type EntryObservation array{id: string, entry: CorpusEntry, summary: EntrySummary, runs: list<RunMeasurement>, medianMs: float, peakRssMb: float, budgetBreaches: list<string>}
 * @phpstan-type CorpusEnvironment array{php: string, phpParser: string, platform: string, arch: string, cpu: string, memoryMb: int, analyzerVersion: string, scoringVersion: string, schemaVersion: string, revision: string}
 * @phpstan-type CorpusRecord array{environment: CorpusEnvironment, entries: list<EntryObservation>, checkResults: array<string, list<CheckResult>>, pairs: list<PairAssessment>, ok: bool}
 * @phpstan-type ValidationOptions array{corpusRoot?: string, runs?: int, includeSelf?: bool, mode?: 'child'|'in-process', repoRoot?: string}
 * @phpstan-type CliArgs array{corpus?: string, runs?: int, includeSelf: bool, mode: 'child'|'in-process', out?: string, measure?: string, id?: string}
 */
final class ValidateCorpus
{
    public const SCRIPT_PATH = __FILE__;
    public const DEFAULT_CORPUS_ROOT = __DIR__ . '/../corpus';
    public const DEFAULT_REPO_ROOT = __DIR__ . '/..';

    /** The real-checkout entry `--no-self` skips (upstream: `trellis-self`). */
    public const SELF_ENTRY_ID = 'trellis-php-self';

    /** Memory limit for an audit (the self-audit peaks around 260 MiB). */
    public const AUDIT_MEMORY_LIMIT = '1G';

    /** Flags taking a value in the next argv slot. */
    private const VALUE_FLAGS = ['--corpus' => 'corpus', '--runs' => 'runs', '--out' => 'out', '--measure' => 'measure', '--id' => 'id'];

    private static function checkSchema(): Schema
    {
        return Z::strictObject([
            'eq' => Z::union([Z::number(), Z::string(), Z::boolean()])->optional(),
            'gt' => Z::number()->optional(),
            'ge' => Z::number()->optional(),
            'lt' => Z::number()->optional(),
            'le' => Z::number()->optional(),
            'state' => Z::string()->optional(),
        ]);
    }

    private static function entrySchema(): Schema
    {
        return Z::strictObject([
            'id' => Z::string()->min(1),
            'path' => Z::string()->min(1),
            'role' => Z::enum(['single', 'pair-before', 'pair-after']),
            'review' => Z::string()->optional(),
            'pair' => Z::string()->optional(),
            'budget' => Z::strictObject(['maxMedianMs' => Z::number()->positive(), 'maxPeakRssMb' => Z::number()->positive()]),
            'checks' => Z::record(Z::string(), self::checkSchema())->optional(),
        ]);
    }

    private static function pairSchema(): Schema
    {
        return Z::strictObject([
            'id' => Z::string()->min(1),
            'before' => Z::string()->min(1),
            'after' => Z::string()->min(1),
            'expectDecrease' => Z::array(Z::string())->default([]),
            'expectIncrease' => Z::array(Z::string())->default([]),
            'expectUnchanged' => Z::array(Z::string())->default([]),
            'indexDelta' => Z::strictObject(['min' => Z::number()->optional(), 'max' => Z::number()->optional()])->optional(),
        ]);
    }

    private static function manifestSchema(): Schema
    {
        return Z::strictObject([
            '$comment' => Z::string()->optional(),
            'version' => Z::literal(1),
            'runs' => Z::number()->int()->positive(),
            'entries' => Z::array(self::entrySchema())->min(1),
            'pairs' => Z::array(self::pairSchema()),
        ]);
    }

    /**
     * Load and validate `manifest.json` under `$corpusRoot`.
     *
     * @return CorpusManifest
     * @throws RuntimeException when the file is missing, not JSON, or off-schema
     */
    public static function loadManifest(string $corpusRoot): array
    {
        /** @var CorpusManifest $manifest */
        $manifest = self::manifestSchema()->parse(ScriptSupport::readJson(Path::resolve($corpusRoot, 'manifest.json')));

        return $manifest;
    }

    /** Peak memory of the current process in MiB (`memory_get_peak_usage(true)`; see the class docblock). */
    public static function readPeakRssMb(): float
    {
        return memory_get_peak_usage(true) / (1024 * 1024);
    }

    /**
     * Audit `$root` in this process (fast path; also the `--measure` child).
     * The peak is the audit's own: the peak is reset first and what the
     * process already held is subtracted, so neither an earlier allocation
     * (freed or still held, such as another test's) nor the host process
     * counts toward the budget.
     *
     * @return MeasuredRun
     */
    public static function measureInProcess(string $root, string $id): array
    {
        self::ensureMemoryLimit();
        // Byte-level (`false`): the chunk-level figure stays flat while the audit fits in chunks the process already reserved.
        $held = memory_get_usage();
        memory_reset_peak_usage();
        $startedAt = hrtime(true);
        $report = Audit::auditWorkspace($root);
        $durationMs = (hrtime(true) - $startedAt) / 1e6;
        $peakRssMb = (memory_get_peak_usage() - $held) / (1024 * 1024);

        return [
            'summary' => CorpusReport::summarizeReport($id, $report),
            'measurement' => ['durationMs' => $durationMs, 'peakRssMb' => $peakRssMb],
        ];
    }

    /**
     * Audit `$root` in a fresh child process so peak memory is clean per run.
     *
     * @return MeasuredRun
     * @throws RuntimeException with the child's stderr when the measurement fails
     */
    public static function measureInChildProcess(string $root, string $id): array
    {
        $result = self::spawn([
            PHP_BINARY,
            '-d',
            'memory_limit=' . self::AUDIT_MEMORY_LIMIT,
            '-d',
            'display_errors=stderr',
            self::SCRIPT_PATH,
            '--measure',
            $root,
            '--id',
            $id,
        ]);
        if ($result['status'] !== 0) {
            throw new RuntimeException("measurement child failed for {$id}: " . trim($result['stderr']));
        }
        try {
            /** @var array{summary: EntrySummary, measurement: array{durationMs: int|float, peakRssMb: int|float}} $run */
            $run = self::measuredRunSchema()->parse(Json::decode($result['stdout']));
        } catch (Throwable $e) {
            throw new RuntimeException("measurement child for {$id} printed no measured run: {$e->getMessage()}", 0, $e);
        }

        return [
            'summary' => $run['summary'],
            'measurement' => ['durationMs' => (float) $run['measurement']['durationMs'], 'peakRssMb' => (float) $run['measurement']['peakRssMb']],
        ];
    }

    /** The `--measure` child's stdout line (upstream trusts it with a cast; validated here). */
    private static function measuredRunSchema(): Schema
    {
        $count = Z::number()->int();

        return Z::strictObject([
            'summary' => Z::strictObject([
                'id' => Z::string(),
                'index' => $count,
                'partial' => Z::boolean(),
                'completeness' => Z::string(),
                'productionFiles' => $count,
                'productionSloc' => $count,
                'testFiles' => $count,
                'testSloc' => $count,
                'metrics' => Z::record(Z::string(), Z::strictObject(['state' => Z::string(), 'value' => Z::number()->nullable()])),
            ]),
            'measurement' => Z::strictObject(['durationMs' => Z::number(), 'peakRssMb' => Z::number()]),
        ]);
    }

    /**
     * Median of a non-empty list (upper middle for even counts — deterministic).
     *
     * @param list<int|float> $values
     */
    public static function median(array $values): int|float
    {
        sort($values, SORT_NUMERIC);

        return $values[intdiv(count($values), 2)] ?? 0;
    }

    /**
     * Run `$entry` `$runs` times and fold the observations against its budget.
     *
     * @param CorpusEntry $entry
     * @param 'child'|'in-process' $mode
     * @return EntryObservation
     */
    public static function observeEntry(string $corpusRoot, array $entry, int $runs, string $mode): array
    {
        $absRoot = Path::resolve($corpusRoot, $entry['path']);
        $measured = [];
        for ($run = 0; $run < $runs; $run++) {
            $measured[] = $mode === 'child'
                ? self::measureInChildProcess($absRoot, $entry['id'])
                : self::measureInProcess($absRoot, $entry['id']);
        }
        $byDuration = $measured;
        usort($byDuration, static fn(array $a, array $b): int => $a['measurement']['durationMs'] <=> $b['measurement']['durationMs']);
        $medianRun = $byDuration[intdiv(count($byDuration), 2)] ?? null;
        if ($medianRun === null) {
            throw new RuntimeException("no runs recorded for {$entry['id']}");
        }
        $medianMs = $medianRun['measurement']['durationMs'];
        $peakRssMb = 0.0;
        foreach ($measured as $run) {
            $peakRssMb = max($peakRssMb, $run['measurement']['peakRssMb']);
        }
        $budget = $entry['budget'];
        $budgetBreaches = [];
        if ($medianMs > $budget['maxMedianMs']) {
            $budgetBreaches[] = 'median ' . ScriptSupport::fixed($medianMs, 0) . 'ms exceeds budget '
                . CorpusReport::jsString($budget['maxMedianMs']) . 'ms';
        }
        if ($peakRssMb > $budget['maxPeakRssMb']) {
            $budgetBreaches[] = 'peak memory ' . ScriptSupport::fixed($peakRssMb, 0) . 'MiB exceeds budget '
                . CorpusReport::jsString($budget['maxPeakRssMb']) . 'MiB';
        }

        return [
            'id' => $entry['id'],
            'entry' => $entry,
            'summary' => $medianRun['summary'],
            'runs' => array_map(static fn(array $run): array => $run['measurement'], $measured),
            'medianMs' => $medianMs,
            'peakRssMb' => $peakRssMb,
            'budgetBreaches' => $budgetBreaches,
        ];
    }

    /**
     * Collect the environment block; the git revision degrades to `unknown`.
     * Platform/arch use Node's vocabulary (`win32`/`linux`/`darwin`, `x64`/`arm64`).
     *
     * @return CorpusEnvironment
     */
    public static function collectEnvironment(string $repoRoot): array
    {
        ['cpu' => $cpu, 'memoryMb' => $memoryMb] = self::machine();
        $git = self::spawn(['git', 'rev-parse', 'HEAD'], $repoRoot);

        return [
            'php' => PHP_VERSION,
            'phpParser' => self::packageVersion('nikic/php-parser'),
            'platform' => match (PHP_OS_FAMILY) {
                'Windows' => 'win32',
                default => strtolower(PHP_OS_FAMILY),
            },
            'arch' => match (strtolower(php_uname('m'))) {
                'x86_64', 'amd64' => 'x64',
                'aarch64', 'arm64' => 'arm64',
                'i386', 'i686', 'x86' => 'ia32',
                default => strtolower(php_uname('m')),
            },
            'cpu' => $cpu,
            'memoryMb' => $memoryMb,
            'analyzerVersion' => Version::ANALYZER_VERSION,
            'scoringVersion' => Version::SCORING_VERSION,
            'schemaVersion' => Version::SCHEMA_VERSION,
            'revision' => $git['status'] === 0 ? trim($git['stdout']) : 'unknown',
        ];
    }

    /**
     * Run the whole corpus validation and return its record.
     *
     * @param ValidationOptions $options
     * @return CorpusRecord
     * @throws RuntimeException when a pair references an unmeasured entry
     */
    public static function runCorpusValidation(array $options = []): array
    {
        $options += ['corpusRoot' => self::DEFAULT_CORPUS_ROOT, 'repoRoot' => self::DEFAULT_REPO_ROOT, 'mode' => 'child', 'includeSelf' => true];
        $corpusRoot = Path::resolve($options['corpusRoot']);
        $manifest = self::loadManifest($corpusRoot);
        $runs = $options['runs'] ?? $manifest['runs'];
        $observations = [];
        $byId = [];
        $checkResults = [];
        foreach ($manifest['entries'] as $entry) {
            if ($options['includeSelf'] || $entry['id'] !== self::SELF_ENTRY_ID) {
                $observations[] = $byId[$entry['id']] = self::observeEntry($corpusRoot, $entry, $runs, $options['mode']);
            }
        }
        foreach ($observations as $observation) {
            if (isset($observation['entry']['checks'])) {
                $checkResults[$observation['entry']['id']] = CorpusReport::evaluateChecks($observation['summary'], $observation['entry']['checks']);
            }
        }
        $pairs = array_map(static fn(array $pair): array => self::assessManifestPair($pair, $byId), $manifest['pairs']);
        $ok = array_filter($observations, static fn(array $o): bool => $o['budgetBreaches'] !== []) === []
            && array_filter(array_merge(...array_values($checkResults)), static fn(array $r): bool => !$r['ok']) === []
            && array_filter($pairs, static fn(array $p): bool => $p['failures'] !== []) === [];

        return [
            'environment' => self::collectEnvironment(Path::resolve($options['repoRoot'])),
            'entries' => $observations,
            'checkResults' => $checkResults,
            'pairs' => $pairs,
            'ok' => $ok,
        ];
    }

    /**
     * Assess one manifest pair against the measured entries it names.
     *
     * @param CorpusPair $pair
     * @param array<string, EntryObservation> $observations
     * @return PairAssessment
     * @throws RuntimeException when the pair references an unmeasured entry
     */
    private static function assessManifestPair(array $pair, array $observations): array
    {
        $before = $observations[$pair['before']] ?? null;
        $after = $observations[$pair['after']] ?? null;
        if ($before === null || $after === null) {
            throw new RuntimeException("pair {$pair['id']} references an unmeasured entry");
        }

        return CorpusReport::assessPair($pair, $before['summary'], $after['summary']);
    }

    /**
     * Parse the CLI flags (see the class docblock).
     *
     * @param list<string> $argv
     * @return CliArgs
     * @throws RuntimeException on an unknown flag or a missing value
     */
    public static function parseArgs(array $argv): array
    {
        $args = ['includeSelf' => true, 'mode' => 'child'];
        $count = count($argv);
        for ($index = 0; $index < $count; $index++) {
            $flag = $argv[$index];
            if ($flag === '--no-self') {
                $args['includeSelf'] = false;
                continue;
            }
            if ($flag === '--in-process') {
                $args['mode'] = 'in-process';
                continue;
            }
            $key = self::VALUE_FLAGS[$flag] ?? null;
            if ($key === null) {
                throw new RuntimeException("unknown flag: {$flag}");
            }
            $value = $argv[++$index] ?? null;
            if ($value === null) {
                throw new RuntimeException("flag {$flag} needs a value");
            }
            if ($key === 'runs') {
                // `Number.parseInt` keeps the leading integer; PHP has no NaN int.
                if (preg_match('/^\s*([+-]?\d+)/', $value, $digits) !== 1) {
                    throw new RuntimeException("flag {$flag} needs an integer value");
                }
                $args['runs'] = (int) $digits[1];
            } else {
                $args[$key] = $value;
            }
        }

        return $args;
    }

    /**
     * Run the CLI over `$argv`, writing to `$write` (stdout by default) and
     * returning the exit code — 0 when the corpus validates (or a measurement
     * was taken), 1 when a budget, check, or pair expectation fails (the
     * failing record is still written).
     *
     * @param list<string> $argv
     * @param (callable(string): void)|null $write
     */
    public static function main(array $argv, ?callable $write = null): int
    {
        $write ??= static function (string $text): void {
            fwrite(STDOUT, $text);
        };
        $args = self::parseArgs($argv);
        if (isset($args['measure'])) {
            $run = self::measureInProcess(Path::resolve($args['measure']), $args['id'] ?? 'measure');
            $write(Json::encode($run) . "\n");

            return 0;
        }
        $options = ['includeSelf' => $args['includeSelf'], 'mode' => $args['mode']];
        if (isset($args['corpus'])) {
            $options['corpusRoot'] = $args['corpus'];
        }
        if (isset($args['runs'])) {
            $options['runs'] = $args['runs'];
        }
        $record = self::runCorpusValidation($options);
        if (isset($args['out'])) {
            file_put_contents(Path::resolve($args['out']), Json::pretty(self::recordJson($record)) . "\n");
        }
        $write(CorpusReport::formatMarkdown($record));

        return $record['ok'] ? 0 : 1;
    }

    /**
     * The record with its map-valued fields marked so empty maps encode as `{}`.
     *
     * @param CorpusRecord $record
     * @return array<string, mixed>
     */
    private static function recordJson(array $record): array
    {
        $entrySchema = self::entrySchema();
        $record['entries'] = array_map(static function (array $observation) use ($entrySchema): array {
            $observation['entry'] = $entrySchema->dump($observation['entry']);

            return $observation;
        }, $record['entries']);
        $record['pairs'] = array_map(static function (array $pair): array {
            $pair['deltas'] = Json::object($pair['deltas']);

            return $pair;
        }, $record['pairs']);
        $record['checkResults'] = Json::object($record['checkResults']);

        return $record;
    }

    /** Raise `memory_limit` to {@see self::AUDIT_MEMORY_LIMIT} when it is lower (never lowers it). */
    private static function ensureMemoryLimit(): void
    {
        $current = self::iniBytes(ini_get('memory_limit'));
        if ($current >= 0 && $current < self::iniBytes(self::AUDIT_MEMORY_LIMIT)) {
            ini_set('memory_limit', self::AUDIT_MEMORY_LIMIT);
        }
    }

    /** An ini shorthand size (`128M`, `1G`, `-1`) in bytes; negative means unlimited. */
    private static function iniBytes(string $value): int
    {
        $number = (int) $value;

        return match (strtoupper(substr(trim($value), -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }

    /**
     * CPU model and total memory (MiB), best effort: Linux `/proc`, macOS
     * `sysctl`, Windows CIM via PowerShell; `unknown` / 0 when unavailable.
     *
     * @return array{cpu: string, memoryMb: int}
     */
    private static function machine(): array
    {
        [$cpu, $bytes] = match (PHP_OS_FAMILY) {
            'Linux' => self::linuxMachine(),
            'Darwin' => [
                self::spawn(['sysctl', '-n', 'machdep.cpu.brand_string'])['stdout'],
                (int) self::spawn(['sysctl', '-n', 'hw.memsize'])['stdout'],
            ],
            'Windows' => self::windowsMachine(),
            default => ['', 0],
        };
        $cpu = trim($cpu);

        return ['cpu' => $cpu === '' ? 'unknown' : $cpu, 'memoryMb' => Num::roundHalfUp($bytes / (1024 * 1024))];
    }

    /** @return array{string, int} CPU model and total bytes from `/proc`. */
    private static function linuxMachine(): array
    {
        $cpuinfo = ScriptSupport::readIfExists('/proc/cpuinfo') ?? '';
        $meminfo = ScriptSupport::readIfExists('/proc/meminfo') ?? '';

        return [
            preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $cpu) === 1 ? $cpu[1] : '',
            preg_match('/^MemTotal:\s+(\d+)\s*kB$/m', $meminfo, $kb) === 1 ? (int) $kb[1] * 1024 : 0,
        ];
    }

    /** @return array{string, int} CPU model and total bytes from CIM (PowerShell). */
    private static function windowsMachine(): array
    {
        $out = self::spawn(['powershell', '-NoProfile', '-NonInteractive', '-Command',
            '(Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory; (Get-CimInstance Win32_Processor | Select-Object -First 1).Name'])['stdout'];
        $lines = preg_split('/\R/', trim($out)) ?: [];

        return [$lines[1] ?? (string) getenv('PROCESSOR_IDENTIFIER'), (int) ($lines[0] ?? 0)];
    }

    private static function packageVersion(string $package): string
    {
        try {
            return InstalledVersions::getPrettyVersion($package) ?? 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /**
     * Run a command without a shell (stderr captured through a temp file so
     * neither pipe can fill up and block). A command that cannot start
     * reports status -1.
     *
     * @param list<string> $command
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function spawn(array $command, ?string $cwd = null): array
    {
        $errFile = (string) tempnam(sys_get_temp_dir(), 'trellis-corpus-');
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, $cwd);
        if (!is_resource($process)) {
            @unlink($errFile);

            return ['status' => -1, 'stdout' => '', 'stderr' => 'cannot start ' . $command[0]];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $stderr = ScriptSupport::readIfExists($errFile) ?? '';
        @unlink($errFile);

        return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    // A literal include: trellis-php's own graph records it as an external
    // edge instead of an unresolved one (conventions §6.5).
    require_once __DIR__ . '/../vendor/autoload.php';
    try {
        exit(ValidateCorpus::main(ScriptSupport::argv()));
    } catch (Throwable $e) {
        fwrite(STDERR, 'validate-corpus: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
