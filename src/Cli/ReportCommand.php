<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\History\Render;
use Trellis\History\Run as HistoryRun;

/**
 * Port of src/cli/report.ts — the `report` command: the audit history
 * dashboard over the central SQLite store (SPEC §10, §11), built by
 * `Trellis\History\Run::buildReport()` and emitted in the caller's format.
 * A store failure (missing `pdo_sqlite`, an unreadable or foreign database)
 * is an operational error, exit `1` ({@see Main}'s operational mapping).
 */
final class ReportCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('report')
            ->setDescription('render history/dashboard from SQLite')
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, 'limit to one target')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'only runs since this date (ISO-8601)')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'SQLite history path');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $query = [];
        foreach (['db', 'repo', 'since'] as $name) {
            $value = self::stringOption($input, $name);
            if ($value !== null) {
                $query[$name] = $value;
            }
        }
        $report = HistoryRun::buildReport($query);
        Output::emit($this->io, $format, new Rendered(
            static fn(): string => Render::renderHistoryTerminal($report),
            $report,
            static fn(): string => Render::renderHistoryMarkdown($report),
        ));

        return ExitCodes::OK;
    }
}
