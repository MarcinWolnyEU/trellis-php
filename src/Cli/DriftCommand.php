<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\Standards\Drift;
use Trellis\Standards\DriftError;
use Trellis\Standards\DriftReport;
use Trellis\Standards\DriftStates;
use Trellis\Standards\ManifestError;

/**
 * Port of src/cli/drift.ts — `trellis drift <repo-path>`: canonical-config
 * drift only (SPEC §11, §12). Thin per SPEC §13.1: it calls the core
 * `Drift::driftRepo()` and shapes the three output variants. Run standalone
 * (no fleet context), allowed deltas default to empty — every non-whitelisted
 * divergence reads as `drift`. `--canonical <v>` pins the canonical set
 * version; an unbundled version surfaces as a {@see CliError}.
 *
 * Exit codes (SPEC §12): `0` clean; `2` when drift is detected (the default;
 * `--fail-on none` disables it); `1` on an operational error. Only the
 * `drift` dimension applies here — there is no scorecard to gate on.
 */
final class DriftCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('drift')
            ->setDescription('canonical-config drift only')
            ->addArgument('repo-path', InputArgument::REQUIRED, 'path to the repository to compare')
            ->addOption('canonical', null, InputOption::VALUE_REQUIRED, 'pin the canonical standards version')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'exit non-zero on: drift|none (default: drift)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $failOn = self::choice($input, 'fail-on', '<mode>', ['drift', 'none']);
        $canonical = self::stringOption($input, 'canonical');
        try {
            $report = Drift::driftRepo(
                (string) $input->getArgument('repo-path'),
                $canonical === null ? [] : ['canonicalVersion' => $canonical],
            );
        } catch (DriftError|ManifestError $error) {
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        }
        Output::emit($this->io, $format, new Rendered(
            static fn(): string => DriftReport::renderDriftTerminal($report),
            $report,
            static fn(): string => DriftReport::renderDriftMarkdown($report),
        ));
        if ($failOn !== 'none' && DriftStates::hasFailingDrift($report['summary'])) {
            throw new FailOnExit([
                'canonical drift detected (' . DriftStates::failingDriftCount($report['summary']) . ' files)',
            ]);
        }

        return ExitCodes::OK;
    }
}
