<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\Standards\Brand;
use Trellis\Support\Untrusted;

/**
 * Port of src/cli/brand.ts — `trellis brand <repo-path>`: the static CLI
 * brand check (docs/brand-standard.md). Thin per SPEC §13.1: it calls the
 * core `Brand::checkBrand()` and shapes the three output variants.
 *
 * Findings are reported, not enforced: the default exit is `0` so existing
 * repos are never broken silently. `--fail-on findings` opts into exit `2`.
 */
final class BrandCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('brand')
            ->setDescription('static CLI brand check (separate, unscored)')
            ->addArgument('repo-path', InputArgument::REQUIRED, 'path to the repository to check')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'exit non-zero on: findings|none (default: none)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $failOn = self::choice($input, 'fail-on', '<mode>', ['findings', 'none']);
        $report = Brand::checkBrand((string) $input->getArgument('repo-path'));
        Output::emit($this->io, $format, new Rendered(self::humanBrand($report), $report, self::markdownBrand($report)));
        if ($failOn === 'findings' && $report['findings'] !== []) {
            throw new FailOnExit(['brand findings detected (' . \count($report['findings']) . ')']);
        }

        return ExitCodes::OK;
    }

    /** @param array{repo: string, rules: list<string>, findings: list<array{rule: string, detail: string}>} $report */
    public static function humanBrand(array $report): string
    {
        $report = Untrusted::visibleDeep($report); // details quote the audited manifest
        $lines = [
            "trellis brand · {$report['repo']} · " . \count($report['findings']) . ' findings / '
                . \count($report['rules']) . ' rules',
        ];
        foreach ($report['findings'] as $finding) {
            $lines[] = "  {$finding['rule']}: {$finding['detail']}";
        }

        return implode("\n", $lines);
    }

    /** @param array{repo: string, rules: list<string>, findings: list<array{rule: string, detail: string}>} $report */
    public static function markdownBrand(array $report): string
    {
        $lines = ['# Brand check ' . Untrusted::codeSpan($report['repo']), ''];
        if ($report['findings'] === []) {
            $lines[] = 'All brand rules pass.';
        } else {
            $lines[] = '| Rule | Finding |';
            $lines[] = '| --- | --- |';
            foreach ($report['findings'] as $finding) {
                $lines[] = '| ' . Untrusted::markdown($finding['rule']) . ' | ' . Untrusted::markdown($finding['detail']) . ' |';
            }
        }
        $lines[] = '';

        return implode("\n", $lines);
    }
}
