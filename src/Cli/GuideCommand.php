<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\Guides\GuideError;
use Trellis\Guides\Guides;

/**
 * Port of src/cli/guide.ts — `trellis guide <name>`: a thin rendering surface
 * over the canonical, read-only core guides (SPEC §12). Human and Markdown
 * output are the guide text; `--json` is `{name, content}`. Reading guidance
 * needs no target and performs no workspace I/O or command execution; an
 * unknown name is exit `1` with the supported names.
 */
final class GuideCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('guide')
            ->setDescription('read bundled task guidance: trellis guide cleanup')
            ->addArgument('name', InputArgument::REQUIRED, 'guide name (cleanup)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        try {
            $guide = Guides::getGuide((string) $input->getArgument('name'));
        } catch (GuideError $error) {
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        }
        Output::emit($this->io, $format, new Rendered($guide['content'], $guide, $guide['content']));

        return ExitCodes::OK;
    }
}
