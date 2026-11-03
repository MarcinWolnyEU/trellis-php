<?php

declare(strict_types=1);

/*
 * Port of src/cli/output.test.ts — `--out` file export (SPEC §12): the file
 * format is inferred from the path extension, with `--json` / `--md` taking
 * precedence; an unknown extension falls back to the human terminal text.
 * Writing routes through a CliError on I/O failure so the top-level handler
 * renders it consistently. PHP additions: format resolution, the JSON error
 * envelope and lazy variants.
 */

use Symfony\Component\Console\Output\BufferedOutput;
use Trellis\Cli\CliError;
use Trellis\Cli\Io;
use Trellis\Cli\Output;
use Trellis\Cli\Rendered;
use Trellis\Support\Json;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

function renderedFixture(): Rendered
{
    return new Rendered('HUMAN', ['value' => 1], '# MD');
}

describe('formatForPath', function () {
    test('infers json/markdown from the extension when no flag is set', function () {
        expect(Output::formatForPath('report.json', 'human'))->toBe('json')
            ->and(Output::formatForPath('report.md', 'human'))->toBe('md');
    });

    test('an explicit --json/--md format overrides the extension', function () {
        expect(Output::formatForPath('report.md', 'json'))->toBe('json')
            ->and(Output::formatForPath('report.json', 'md'))->toBe('md');
    });

    test('an unknown extension falls back to the human terminal text', function () {
        expect(Output::formatForPath('report.txt', 'human'))->toBe('human');
    });
});

describe('writeReportFile', function () {
    test("writes the inferred format's content with a single trailing newline", function () {
        $dir = TempDir::create('trellis-output-');
        try {
            $path = "{$dir}/report.json";
            Output::writeReportFile($path, Output::formatForPath($path, 'human'), renderedFixture());
            expect(file_get_contents($path))->toBe(Json::pretty(['value' => 1]) . "\n");

            $md = "{$dir}/report.md";
            Output::writeReportFile($md, Output::formatForPath($md, 'human'), renderedFixture());
            expect(file_get_contents($md))->toBe("# MD\n");
        } finally {
            TempDir::remove($dir);
        }
    });

    test('never writes through a symbolic link, dangling or not (trellis-php hardening)', function () {
        $dir = TempDir::create('trellis-output-');
        try {
            file_put_contents("{$dir}/victim.txt", "keep\n");
            Links::orSkip("{$dir}/victim.txt", "{$dir}/report.json");
            Links::orSkip("{$dir}/absent.txt", "{$dir}/report.md");

            expect(fn() => Output::writeReportFile("{$dir}/report.json", 'json', renderedFixture()))
                ->toThrow(CliError::class, 'it is a symbolic link')
                ->and(fn() => Output::writeReportFile("{$dir}/report.md", 'md', renderedFixture()))
                ->toThrow(CliError::class, 'it is a symbolic link')
                ->and(file_get_contents("{$dir}/victim.txt"))->toBe("keep\n")
                ->and(file_exists("{$dir}/absent.txt"))->toBeFalse();
        } finally {
            TempDir::remove($dir);
        }
    });

    test('an unwritable path raises a CliError rather than a raw throw', function () {
        $path = sys_get_temp_dir() . '/trellis-no-such-dir-' . bin2hex(random_bytes(4)) . '/nested/report.json';
        expect(fn() => Output::writeReportFile($path, 'json', renderedFixture()))
            ->toThrow(CliError::class, "could not write report to {$path}");
    });
});

describe('resolveFormat and renderError (PHP additions)', function () {
    test('resolves human by default and rejects --json with --md', function () {
        expect(Output::resolveFormat(false, false))->toBe('human')
            ->and(Output::resolveFormat(true, false))->toBe('json')
            ->and(Output::resolveFormat(false, true))->toBe('md')
            ->and(fn() => Output::resolveFormat(true, true))->toThrow(CliError::class, 'choose at most one of --json or --md');
    });

    test('renders a JSON error envelope for --json callers and a trellis: line otherwise', function () {
        $io = Io::buffered();
        $code = Output::renderError($io, new CliError('boom', 1, ['file' => 'a.json']), 'json');
        \assert($io->stderr instanceof BufferedOutput);
        expect($code)->toBe(1)
            ->and(json_decode($io->stderr->fetch(), true))->toBe(['error' => ['message' => 'boom', 'file' => 'a.json']]);

        Output::renderError($io, new CliError('boom'), 'human');
        expect($io->stderr->fetch())->toBe("trellis: boom\n");
    });

    test('emits exactly one trailing newline and renders only the chosen variant', function () {
        $io = Io::buffered();
        $rendered = new Rendered(
            static fn(): string => "HUMAN\n",
            static fn(): string => throw new LogicException('json must stay unrendered'),
            static fn(): string => throw new LogicException('md must stay unrendered'),
        );
        Output::emit($io, 'human', $rendered);
        \assert($io->stdout instanceof BufferedOutput);
        expect($io->stdout->fetch())->toBe("HUMAN\n");
    });

    test('writes report text verbatim, never as console markup', function () {
        $io = Io::buffered();
        Output::emit($io, 'human', new Rendered('<info>x</info> <root>', [], ''));
        \assert($io->stdout instanceof BufferedOutput);
        expect($io->stdout->fetch())->toBe("<info>x</info> <root>\n");
    });
});
