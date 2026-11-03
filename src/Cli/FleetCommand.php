<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\Audit\AuditRunError;
use Trellis\Fleet\Assess;
use Trellis\Fleet\Report as FleetReport;
use Trellis\Fleet\Run as FleetRun;
use Trellis\Fleet\Targets;
use Trellis\Fleet\TargetsError;

/**
 * Port of src/cli/fleet.ts — the `fleet` command over the deterministic core
 * and the per-target policy assessment (SPEC §11, §12): load the fleet, run
 * every target through `Trellis\Fleet\Run::runFleetTargets()`, emit the
 * aggregate report, then apply the exit rollup (`Assess::assessFleet()` —
 * target errors and tripped declarative policies only; drift never gates).
 * A broken fleet declaration is operational (exit `1`, nothing emitted).
 *
 * PHP addition: the fleet runs with the cycle collector disabled
 * ({@see Runtime::withoutGc()}).
 */
final class FleetCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('fleet')
            ->setDescription('audit every target in targets.yaml')
            ->addOption('targets', null, InputOption::VALUE_REQUIRED, 'fleet declaration', Targets::TARGETS_FILE)
            ->addOption('history', null, InputOption::VALUE_NONE, "record each target's run in the central history (opt-in)")
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'SQLite history path');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $options = [];
        if ($input->getOption('history') === true) {
            $options['history'] = true;
        }
        $db = self::stringOption($input, 'db');
        if ($db !== null) {
            $options['db'] = $db;
        }
        $targets = self::stringOption($input, 'targets') ?? Targets::TARGETS_FILE;
        try {
            $report = Runtime::withoutGc(static fn(): array => FleetRun::runFleetTargets($targets, $options));
        } catch (TargetsError|AuditRunError $error) {
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        }
        Output::emit($this->io, $format, new Rendered(
            static fn(): string => FleetReport::renderFleetTerminal($report),
            static fn(): string => FleetReport::renderFleetJson($report),
            static fn(): string => FleetReport::renderFleetMarkdown($report),
        ));
        $assessment = Assess::assessFleet($report);
        if ($assessment['failed']) {
            throw new FailOnExit($assessment['reasons']);
        }

        return ExitCodes::OK;
    }
}
