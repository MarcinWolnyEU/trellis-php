<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Trellis\Compare\Run as CompareRun;
use Trellis\Contract\Finding;
use Trellis\Report\CompareRender;
use Trellis\Support\Json;

/**
 * Port of src/cli/compare.ts — `trellis compare <baseline.json>
 * <current.json>`: compare two saved report artifacts without running an
 * audit (SPEC §9, §12). Thin per SPEC §13.1: parse flags, call the core
 * `Trellis\Compare\Run::runComparison()` service (load + re-validate both
 * artifacts → pure comparison → optional policy), shape the three output
 * variants, then map the outcome onto the exit-code contract.
 *
 * Comparability is explicit (SPEC §9): an incompatible pair is reported,
 * never silently compared, and fails closed — the comparison summary is
 * still emitted to stdout and the incompatibility reasons go to stderr with
 * exit `2`, exactly like a tripped policy. With `--config <trellis.yaml>`,
 * the file's declarative `policy` block gates the comparison (the current
 * artifact is the subject, the baseline artifact the reference).
 *
 * Exit codes (SPEC §9): `0` clean; `2` when the pair is incompatible or a
 * configured policy trips (report still emitted); `1` on an operational error
 * (an unreadable/invalid artifact or configuration file).
 *
 * PHP note: the JSON variant is the comparison itself, with each carried
 * finding encoded through the finding contract's `dump()` so an empty
 * `facts` map prints `{}` as upstream's `JSON.stringify` does.
 */
final class CompareCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('compare')
            ->setDescription('compare two saved report artifacts without an audit')
            ->addArgument('baseline.json', InputArgument::REQUIRED, 'saved baseline report artifact')
            ->addArgument('current.json', InputArgument::REQUIRED, 'saved current report artifact')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'trellis.yaml whose policy block gates the comparison');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $config = self::stringOption($input, 'config');
        try {
            $result = CompareRun::runComparison(
                (string) $input->getArgument('baseline.json'),
                (string) $input->getArgument('current.json'),
                $config === null ? [] : ['configPath' => $config],
            );
        } catch (Throwable $error) {
            // Every service failure is operational (SPEC §9): the comparison
            // could not run, so nothing was emitted — exit 1 with the reason.
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        }
        ['comparison' => $comparison, 'baseline' => $baseline, 'current' => $current] = $result;
        Output::emit($this->io, $format, new Rendered(
            static fn(): string => CompareRender::renderComparisonTerminal($comparison, $baseline, $current),
            static fn(): string => self::comparisonJson($comparison),
            static fn(): string => CompareRender::renderComparisonMarkdown($comparison, $baseline, $current),
        ));
        $reasons = [
            ...self::incompatibilityReasons($comparison),
            ...self::policyFailureReasons($result['policy'] ?? []),
        ];
        if ($reasons !== []) {
            throw new FailOnExit($reasons);
        }

        return ExitCodes::OK;
    }

    /**
     * One stderr line per compatibility issue of an incompatible pair.
     *
     * @param array<string, mixed> $comparison
     * @return list<string>
     */
    private static function incompatibilityReasons(array $comparison): array
    {
        if ($comparison['compatibility']['comparable']) {
            return [];
        }
        $reasons = [];
        foreach ($comparison['compatibility']['issues'] as $issue) {
            $reasons[] = "the reports are not comparable ({$issue['code']}): {$issue['message']}";
        }

        return $reasons;
    }

    /**
     * One stderr line per reason of each failed policy, when the configured
     * policy tripped.
     *
     * @param array<string, mixed> $policy the policy assessment (empty without `--config`)
     * @return list<string>
     */
    private static function policyFailureReasons(array $policy): array
    {
        if (($policy['failed'] ?? false) !== true) {
            return [];
        }
        $reasons = [];
        foreach ($policy['results'] as $policyResult) {
            if ($policyResult['status'] !== 'fail') {
                continue;
            }
            foreach ($policyResult['reasons'] as $reason) {
                $reasons[] = "policy {$policyResult['policy']} failed: {$reason['message']}";
            }
        }

        return $reasons;
    }

    /**
     * The comparison as `JSON.stringify(comparison, null, 2)`.
     *
     * @param array<string, mixed> $comparison
     */
    public static function comparisonJson(array $comparison): string
    {
        $schema = Finding::finding();
        $dump = static fn(array $finding): mixed => $schema->dump($finding);
        $dumpChanges = static function (array $changes) use ($dump): array {
            foreach (['new', 'resolved'] as $side) {
                if (isset($changes[$side])) {
                    $changes[$side] = array_map($dump, $changes[$side]);
                }
            }
            if (isset($changes['persistent'])) {
                $changes['persistent'] = array_map(static function (array $pair) use ($dump): array {
                    $pair['baseline'] = $dump($pair['baseline']);
                    $pair['current'] = $dump($pair['current']);

                    return $pair;
                }, $changes['persistent']);
            }

            return $changes;
        };
        if (isset($comparison['findings'])) {
            $comparison['findings'] = $dumpChanges($comparison['findings']);
        }
        if (isset($comparison['evidence']['providers'])) {
            $comparison['evidence']['providers'] = array_map(static function (array $provider) use ($dumpChanges): array {
                if (isset($provider['findings'])) {
                    $provider['findings'] = $dumpChanges($provider['findings']);
                }

                return $provider;
            }, $comparison['evidence']['providers']);
        }

        return Json::pretty($comparison);
    }
}
