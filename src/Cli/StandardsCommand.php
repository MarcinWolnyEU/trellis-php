<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Trellis\Standards\Manifest;
use Trellis\Standards\ManifestError;

/**
 * Port of src/cli/standards.ts — `trellis standards`: print the bundled
 * canonical manifest + versions (SPEC §11, §12). Thin per SPEC §13.1: it
 * loads the manifest via the core loader and shapes the three output variants
 * (per-file path / version / matcher table), computing nothing itself. The
 * JSON variant is the manifest document verbatim, so it doubles as the
 * machine-readable canonical-set descriptor.
 */
final class StandardsCommand extends TrellisCommand
{
    protected function configure(): void
    {
        $this->setName('standards')->setDescription('show canonical manifest + versions');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        try {
            $manifest = Manifest::loadManifest();
        } catch (ManifestError $error) {
            throw new CliError($error->getMessage(), ExitCodes::ERROR, [], $error);
        }
        Output::emit($this->io, $format, new Rendered(
            self::humanManifest($manifest),
            $manifest,
            self::markdownManifest($manifest),
        ));

        return ExitCodes::OK;
    }

    /** @param array{version: string, files: list<array<string, string>>} $manifest */
    private static function humanManifest(array $manifest): string
    {
        $pathWidth = max(4, ...array_map(static fn(array $f): int => mb_strlen($f['path']), $manifest['files']));
        $lines = [
            "trellis standards · canonical set {$manifest['version']} · " . \count($manifest['files']) . ' files',
            '',
            '  ' . self::pad('file', $pathWidth) . '  ' . self::pad('version', 7) . '  matcher',
        ];
        foreach ($manifest['files'] as $file) {
            $lines[] = '  ' . self::pad($file['path'], $pathWidth) . '  ' . self::pad($file['version'], 7) . "  {$file['matcher']}";
        }

        return implode("\n", $lines);
    }

    /** @param array{version: string, files: list<array<string, string>>} $manifest */
    private static function markdownManifest(array $manifest): string
    {
        $lines = [
            "# Canonical standards `{$manifest['version']}`",
            '',
            '**' . \count($manifest['files']) . '** bundled files.',
            '',
            '| File | Version | Matcher |',
            '| --- | --- | --- |',
        ];
        foreach ($manifest['files'] as $file) {
            $lines[] = "| `{$file['path']}` | {$file['version']} | {$file['matcher']} |";
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** Right-pad `$s` to `$width` for fixed-width columns. */
    private static function pad(string $s, int $width): string
    {
        $length = mb_strlen($s);

        return $length >= $width ? $s : $s . str_repeat(' ', $width - $length);
    }
}
