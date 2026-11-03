<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The shared base of every `trellis` subcommand (no upstream file: each
 * commander `register*` function reads `this.optsWithGlobals()`). Holds the
 * process streams and resolves the global `--json` / `--md` output format.
 * Subcommands parse args, call one core service, and shape its three output
 * variants — nothing else (SPEC §13.1).
 */
abstract class TrellisCommand extends Command
{
    public function __construct(protected readonly Io $io)
    {
        parent::__construct();
    }

    /**
     * The output format from the global flags.
     *
     * @throws CliError when both `--json` and `--md` are given
     */
    protected function format(InputInterface $input): string
    {
        return Output::resolveFormat($input->getOption('json') === true, $input->getOption('md') === true);
    }

    /** A string option value, or `null` when absent/empty (commander's truthiness). */
    protected static function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Validate a choice option like commander's `Option.choices()`.
     *
     * @param list<string> $choices
     * @throws CliError
     */
    protected static function choice(InputInterface $input, string $name, string $placeholder, array $choices): ?string
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return null;
        }
        if (!\is_string($value) || !\in_array($value, $choices, true)) {
            $shown = \is_string($value) ? $value : '';

            throw new CliError(
                "option '--{$name} {$placeholder}' argument '{$shown}' is invalid. Allowed choices are "
                    . implode(', ', $choices) . '.',
            );
        }

        return $value;
    }
}
