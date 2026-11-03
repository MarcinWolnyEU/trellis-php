<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\HelpCommand;
use Symfony\Component\Console\Command\ListCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\Version;

/**
 * The symfony/console application standing in for upstream's commander
 * `program` (src/cli/main.ts `buildProgram()`).
 *
 * Adapted so the surface matches upstream's:
 *
 * - the global options are exactly commander's: `--json`, `--md`,
 *   `--help|-h`, `--version|-V`. Symfony's own `--quiet`/`--verbose`/
 *   `--ansi`/`--no-interaction`/`--silent` globals are removed — `audit`
 *   defines `--quiet`/`--verbose` itself (progress control), and stdout must
 *   never be silenced by a verbosity flag;
 * - IO configuration never reads `SHELL_VERBOSITY` or touches the
 *   environment; output is undecorated (no ANSI, like upstream's renderers);
 * - `--version` prints the bare version; `--help` without a command lists
 *   the commands (commander's program help) under the program description;
 * - exceptions propagate to {@see Main::run()}, which owns the exit-code
 *   contract.
 */
final class TrellisApplication extends Application
{
    /** The program description shown atop the command list. */
    public const DESCRIPTION = 'Deterministic sloppiness audit for PHP workspaces (0-100, lower is better)';

    public function __construct()
    {
        parent::__construct('trellis', Version::VERSION);
        $this->setAutoExit(false);
        $this->setCatchExceptions(false);
    }

    public function getLongVersion(): string
    {
        return $this->getVersion();
    }

    public function getHelp(): string
    {
        return 'trellis-php ' . Version::VERSION . "\n\n" . self::DESCRIPTION;
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        if ($this->getCommandName($input) === null && $input->hasParameterOption(['--help', '-h'], true)) {
            $input = new ArrayInput(['command' => 'list']);
        }

        return parent::doRun($input, $output);
    }

    protected function getDefaultInputDefinition(): InputDefinition
    {
        return new InputDefinition([
            new InputArgument('command', InputArgument::REQUIRED, 'The command to execute'),
            new InputOption('help', 'h', InputOption::VALUE_NONE, 'display help for the given command (the command list when none is given)'),
            new InputOption('version', 'V', InputOption::VALUE_NONE, 'output the version number'),
            new InputOption('json', null, InputOption::VALUE_NONE, 'emit machine-readable JSON'),
            new InputOption('md', null, InputOption::VALUE_NONE, 'emit a markdown report'),
        ]);
    }

    protected function getDefaultCommands(): array
    {
        return [new HelpCommand(), new ListCommand()];
    }

    protected function configureIO(InputInterface $input, OutputInterface $output): void
    {
        $output->setDecorated(false);
    }
}
