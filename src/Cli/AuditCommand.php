<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Trellis\Audit\Run as AuditRun;
use Trellis\Config\Load as ConfigLoad;
use Trellis\PhpSecurity\Advisory;
use Trellis\Report\AuditJson;
use Trellis\Report\AuditMarkdown;
use Trellis\Report\AuditTerminal;
use Trellis\Support\Containment;
use Trellis\Support\Path;

/**
 * Port of src/cli/audit.ts — the `audit` command over the deterministic core
 * service (`Trellis\Audit\Run::runWorkspaceAudit()`), with opt-in provider
 * evidence (SPEC §12, §16.4).
 *
 * Order (upstream's): resolve the format → translate `--provider` flags
 * (fail fast, stateless) → validate the `--out` target → run the service
 * (progress on stderr) → emit the report (stdout, or the `--out` file with a
 * stderr confirmation) → apply the policy exit contract (`2` with the
 * reasons on stderr; the report is already out). Every service failure is
 * operational (exit `1`, nothing emitted).
 *
 * PHP addition: the service runs with the cycle collector disabled
 * ({@see Runtime::withoutGc()}).
 */
final class AuditCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('audit')
            ->setDescription('measure + score one workspace; print the sloppiness report')
            ->addArgument('path', InputArgument::REQUIRED, 'path to the PHP workspace to measure')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'write the report artifact to this file (.json/.md inferred)')
            ->addOption('baseline', null, InputOption::VALUE_REQUIRED, 'compare against a saved report artifact (SPEC §9)')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'explicit trellis.yaml (default: discovered at the workspace root)')
            ->addOption('history', null, InputOption::VALUE_NONE, 'record the run in the central history (opt-in; default stateless)')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'SQLite history path (requires --history)')
            ->addOption(
                'provider',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                '<id[:mode]> select an optional evidence provider (repeatable; per provider it overrides the '
                    . 'trellis.yaml providers block). jscpd needs a match mode: --provider jscpd:<exact|normalized|near>',
            )
            ->addOption(
                'php-version',
                null,
                InputOption::VALUE_REQUIRED,
                'check this PHP version instead of the running one for known CVEs / end of life ("off" skips the check)',
            )
            ->addOption('quiet', null, InputOption::VALUE_NONE, 'suppress progress output on stderr')
            ->addOption('verbose', null, InputOption::VALUE_NONE, 'show per-analyzer progress on stderr')
            ->setHelp(<<<'HELP'
                trellis audit <path>
                  [--json|--md] [--out <file>]     artifact: .json/.md inferred from the extension
                  [--baseline <report.json>]       compare against a saved report (SPEC §9)
                  [--config <file>]                explicit trellis.yaml (default: discovered at the root)
                  [--provider <id[:mode]>]         optional evidence provider, repeatable (SPEC §16.4)
                  [--history] [--db <path>]        opt-in persistence (default: stateless)
                  [--php-version <x.y.z|off>]      PHP version to check for CVEs / end of life (default: running PHP)
                  [--quiet|--verbose]

                --provider <id[:mode]> selects an optional evidence provider (dead-code-detector, deptrac,
                jscpd, sonarphp; jscpd needs a match mode: --provider jscpd:<exact|normalized|near>). The
                pinned tool must already be installed locally — trellis never installs or fetches tools at
                audit time — and the analysis runs over isolated temporary scratch storage trellis owns and
                cleans up (native audits create none). In trellis-php phase 1 no provider adapter is
                delivered: every selection is reported as located `unsupported` evidence, never scored.

                The terminal report ends its safeguards with a PHP security advisory: known CVEs that affect the
                PHP running the audit (or --php-version), the release to update to, and end-of-life warnings,
                from the bundled offline databases. It describes the machine, not the workspace, so it is never
                part of the --json/--md artifacts.

                Exit codes: 0 clean · 2 a policy tripped (the report is still emitted; reasons on stderr)
                · 1 operational error (the audit could not run).
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $repoPath = (string) $input->getArgument('path');
        // Translate --provider flags (and reject bad selections) before any
        // measurement work, so an invalid selection fails fast and stateless.
        /** @var list<string> $flags */
        $flags = $input->getOption('provider');
        $providerSelection = $flags === [] ? null : ProviderFlags::providerSelectionFromFlags($flags);
        // Validate the report target up front so a bad --out fails immediately.
        $out = self::stringOption($input, 'out');
        if ($out !== null) {
            self::assertWritableTarget($out, $repoPath);
        }
        $quiet = $input->getOption('quiet') === true;
        $reporter = Progress::createProgressReporter([
            'quiet' => $quiet,
            'verbose' => $input->getOption('verbose') === true,
            'isTTY' => $this->io->stderrIsTty,
            'write' => fn(string $line) => $this->io->errControl($line),
        ]);
        $result = $this->runService($repoPath, $input, $providerSelection, $reporter);
        $report = $result['report'];
        $phpVersion = self::stringOption($input, 'php-version');
        $rendered = new Rendered(
            static fn(): string => AuditTerminal::renderAuditTerminal($report, [
                'phpSecurity' => $phpVersion === 'off' ? [] : Advisory::forRuntime($phpVersion),
            ]),
            static fn(): string => AuditJson::renderAuditJson($report),
            static fn(): string => AuditMarkdown::renderAuditMarkdown($report),
        );
        // --out selects the file destination; otherwise emit the report to stdout.
        if ($out !== null) {
            Output::writeReportFile($out, Output::formatForPath($out, $format), $rendered);
            if (!$quiet) {
                $this->io->err("trellis: report written to {$out}\n");
            }
        } else {
            Output::emit($this->io, $format, $rendered);
        }
        if ($result['policy']['failed']) {
            throw new FailOnExit(self::policyReasonLines($result['policy']));
        }

        return ExitCodes::OK;
    }

    /**
     * Flatten a tripped policy assessment into one stderr line per failed reason.
     *
     * @param array{failed: bool, results: list<array<string, mixed>>} $assessment
     * @return list<string>
     */
    public static function policyReasonLines(array $assessment): array
    {
        $lines = [];
        foreach ($assessment['results'] as $result) {
            if ($result['status'] !== 'fail') {
                continue;
            }
            foreach ($result['reasons'] as $reason) {
                $lines[] = "policy {$result['policy']} failed: {$reason['message']}";
            }
        }

        return $lines !== [] ? $lines : ['a configured policy failed'];
    }

    /**
     * Assert the parent directory of an `--out` target exists and is writable (fail fast), that the target is not a
     * symbolic link, and that a target named inside the audited workspace stays inside it once every link in its
     * directory is resolved (trellis-php hardening: the checkout may be a stranger's pull request, which can commit the
     * report's file or directory name as a link out of it).
     */
    private static function assertWritableTarget(string $path, string $repoPath): void
    {
        $dir = \dirname($path);
        $dir = $dir === '' ? '.' : $dir;
        if (!is_dir($dir)) {
            throw new CliError("could not write report to {$path}: directory {$dir} does not exist");
        }
        if (!is_writable($dir)) {
            throw new CliError("could not write report to {$path}: {$dir} is not writable");
        }
        Output::assertNotLink($path);
        if (Path::isWithin(Path::resolve($repoPath), Path::resolve($path)) && !Containment::inside($repoPath, $dir)) {
            throw new CliError("could not write report to {$path}: its directory resolves outside the audited workspace");
        }
    }

    /**
     * Resolve the core service options. Without `--provider` selections this
     * is a pure pass-through (`--config` or root discovery, decided by the
     * core). With them, the flag selections apply **per provider** over the
     * declarative configuration's `providers` block; the base configuration
     * is loaded through the core loaders with the same precedence the
     * service applies, so an invalid `trellis.yaml` stays the same
     * operational error.
     *
     * @param array<string, array<string, mixed>>|null $providerSelection
     * @return array<string, mixed>
     */
    private function serviceOptions(string $repoPath, InputInterface $input, ?array $providerSelection): array
    {
        $options = [];
        $baseline = self::stringOption($input, 'baseline');
        if ($baseline !== null) {
            $options['baselinePath'] = $baseline;
        }
        if ($input->getOption('history') === true) {
            $options['history'] = true;
        }
        $db = self::stringOption($input, 'db');
        if ($db !== null) {
            $options['db'] = $db;
        }
        $config = self::stringOption($input, 'config');
        if ($providerSelection === null) {
            if ($config !== null) {
                $options['configPath'] = $config;
            }

            return $options;
        }
        try {
            $base = $config !== null ? ConfigLoad::loadAuditConfigFile($config) : ConfigLoad::loadAuditConfig($repoPath);
        } catch (Throwable $error) {
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        }
        $base['providers'] = [...$base['providers'], ...$providerSelection];
        $options['config'] = $base;

        return $options;
    }

    /**
     * Call the core audit service, mapping every failure onto the operational
     * exit (SPEC §9): the audit could not run, nothing was emitted — exit 1
     * with the reason. The progress line is always cleared on the way out.
     *
     * @param array<string, array<string, mixed>>|null $providerSelection
     * @return array{report: array<string, mixed>, policy: array{failed: bool, results: list<array<string, mixed>>}, baseline?: array<string, mixed>, historyRunId?: int}
     */
    private function runService(
        string $repoPath,
        InputInterface $input,
        ?array $providerSelection,
        ?ProgressReporter $reporter,
    ): array {
        try {
            $options = $this->serviceOptions($repoPath, $input, $providerSelection);
            if ($reporter !== null) {
                $options['onProgress'] = $reporter->onProgress(...);
            }

            return Runtime::withoutGc(static fn(): array => AuditRun::runWorkspaceAudit($repoPath, $options));
        } catch (CliError $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        } finally {
            $reporter?->finish();
        }
    }
}
