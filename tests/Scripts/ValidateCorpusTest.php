<?php

declare(strict_types=1);

use Trellis\Contract\Version;
use Trellis\Scripts\CorpusReport;
use Trellis\Scripts\ValidateCorpus;
use Trellis\Support\Path;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/validate-corpus.php';

const VALIDATE_CORPUS_ROOT = __DIR__ . '/../../corpus';
const VALIDATE_CORPUS_REPO_ROOT = __DIR__ . '/../..';

/** The committed fixture `$name` as an absolute POSIX path. */
function corpusFixture(string $name): string
{
    return Path::resolve(VALIDATE_CORPUS_ROOT, 'fixtures', $name);
}

/**
 * Write `$manifest` as `manifest.json` in a fresh temp corpus dir.
 *
 * @param array<string, mixed> $manifest
 */
function corpusTempManifest(array $manifest): string
{
    $dir = TempDir::create('trellis-corpus-manifest-');
    TempDir::write($dir, ['manifest.json' => (string) json_encode($manifest)]);

    return $dir;
}

describe('loadManifest', function () {
    test('parses the committed corpus manifest', function () {
        $manifest = ValidateCorpus::loadManifest(VALIDATE_CORPUS_ROOT);
        $ids = array_column($manifest['entries'], 'id');
        expect($manifest['version'])->toBe(1)
            ->and($manifest['runs'])->toBeGreaterThan(0)
            ->and($ids)->toContain(ValidateCorpus::SELF_ENTRY_ID)
            ->and(array_column($manifest['pairs'], 'id'))->toBe(['clone-removal', 'branch-growth', 'cycle-introduction', 'dilution']);
        // Every pair endpoint names a declared entry.
        foreach ($manifest['pairs'] as $pair) {
            expect($ids)->toContain($pair['before'])->toContain($pair['after']);
        }
    });

    test('rejects a manifest with unknown keys', function () {
        $dir = corpusTempManifest(['version' => 1, 'runs' => 1, 'entries' => [], 'pairs' => [], 'bogus' => true]);
        try {
            expect(fn() => ValidateCorpus::loadManifest($dir))->toThrow(RuntimeException::class, 'bogus');
        } finally {
            TempDir::remove($dir);
        }
    });
});

describe('median', function () {
    test('takes the middle of odd counts and the upper middle of even counts', function () {
        expect(ValidateCorpus::median([5, 1, 3]))->toBe(3)
            ->and(ValidateCorpus::median([4, 1, 10, 2]))->toBe(4)
            ->and(ValidateCorpus::median([7]))->toBe(7);
    });
});

describe('readPeakRssMb', function () {
    test('reports a positive peak', function () {
        expect(ValidateCorpus::readPeakRssMb())->toBeGreaterThan(0);
    });
});

describe('collectEnvironment', function () {
    test('records versions, machine facts, and the git revision', function () {
        $env = ValidateCorpus::collectEnvironment(VALIDATE_CORPUS_REPO_ROOT);
        expect($env['analyzerVersion'])->toBe(Version::ANALYZER_VERSION)
            ->and($env['scoringVersion'])->toContain('provisional')
            ->and($env['schemaVersion'])->toBe(Version::SCHEMA_VERSION)
            ->and($env['php'])->toBe(PHP_VERSION)
            ->and($env['phpParser'])->not->toBe('')
            // A checkout without commits (or without git) degrades to `unknown`.
            ->and($env['revision'])->toMatch('/^([0-9a-f]{40}|unknown)$/')
            ->and($env['memoryMb'])->toBeGreaterThan(0);
    });
});

describe('measureInProcess', function () {
    test('audits a fixture and summarizes its report', function () {
        $run = ValidateCorpus::measureInProcess(corpusFixture('clean-small'), 'clean-small');
        expect($run['summary']['index'])->toBe(0)
            ->and($run['summary']['completeness'])->toBe('complete')
            ->and($run['measurement']['durationMs'])->toBeGreaterThanOrEqual(0)
            ->and($run['measurement']['peakRssMb'])->toBeGreaterThan(0);
    });

    test('measures the audit, not memory an earlier test allocated, freed or still holds', function () {
        $freed = str_repeat('x', 256 * 1024 * 1024);
        unset($freed);
        $held = str_repeat('y', 256 * 1024 * 1024);
        $run = ValidateCorpus::measureInProcess(corpusFixture('clean-small'), 'clean-small');
        expect($run['measurement']['peakRssMb'])->toBeGreaterThan(0)->toBeLessThan(256)
            ->and(strlen($held))->toBe(256 * 1024 * 1024);
    });
});

describe('measureInChildProcess', function () {
    test('measures the same summary in a fresh process', function () {
        $child = ValidateCorpus::measureInChildProcess(corpusFixture('clean-small'), 'clean-small');
        expect($child['summary']['index'])->toBe(0)
            ->and($child['summary']['completeness'])->toBe('complete')
            ->and($child['measurement']['peakRssMb'])->toBeGreaterThan(0);
    });

    test("throws with the child's stderr when the measurement fails", function () {
        expect(fn() => ValidateCorpus::measureInChildProcess(corpusFixture('nope'), 'nope'))
            ->toThrow(RuntimeException::class, 'measurement child failed for nope: validate-corpus: ');
    });
});

describe('observeEntry', function () {
    test('records budget breaches instead of throwing', function () {
        $manifest = ValidateCorpus::loadManifest(VALIDATE_CORPUS_ROOT);
        $entries = array_values(array_filter($manifest['entries'], static fn(array $e): bool => $e['id'] === 'clean-small'));
        expect($entries)->toHaveCount(1);
        $tight = [...$entries[0], 'budget' => ['maxMedianMs' => 0.001, 'maxPeakRssMb' => 0.001]];
        $observation = ValidateCorpus::observeEntry(VALIDATE_CORPUS_ROOT, $tight, 1, 'in-process');
        expect($observation['budgetBreaches'])->toHaveCount(2)
            ->and($observation['budgetBreaches'][0])->toContain('exceeds budget')
            ->and($observation['budgetBreaches'][1])->toContain('exceeds budget 0.001MiB')
            ->and($observation['id'])->toBe('clean-small')
            ->and($observation['runs'])->toHaveCount(1);
    });
});

describe('parseArgs', function () {
    test('parses flags and values with defaults', function () {
        expect(ValidateCorpus::parseArgs(['--corpus', 'x', '--runs', '5', '--no-self', '--in-process', '--out', 'y']))
            ->toEqual(['corpus' => 'x', 'runs' => 5, 'includeSelf' => false, 'mode' => 'in-process', 'out' => 'y'])
            ->and(ValidateCorpus::parseArgs([]))->toBe(['includeSelf' => true, 'mode' => 'child'])
            ->and(ValidateCorpus::parseArgs(['--measure', 'z', '--id', 'w']))->toMatchArray(['measure' => 'z', 'id' => 'w']);
    });

    test('rejects unknown flags and missing values', function () {
        expect(fn() => ValidateCorpus::parseArgs(['--bogus']))->toThrow(RuntimeException::class, 'unknown flag: --bogus')
            ->and(fn() => ValidateCorpus::parseArgs(['--runs']))->toThrow(RuntimeException::class, 'flag --runs needs a value')
            ->and(fn() => ValidateCorpus::parseArgs(['--runs', 'many']))->toThrow(RuntimeException::class, 'flag --runs needs an integer value');
    });
});

describe('main', function () {
    test('--measure writes the measured run as JSON', function () {
        $written = '';
        $code = ValidateCorpus::main(['--measure', corpusFixture('clean-small'), '--id', 'm'], function (string $text) use (&$written): void {
            $written .= $text;
        });
        $run = json_decode($written, true);
        expect($code)->toBe(0)
            ->and($run['summary']['id'])->toBe('m')
            ->and($run['summary']['index'])->toBe(0)
            ->and($run['measurement']['peakRssMb'])->toBeGreaterThan(0);
    });

    test('writes the record file and returns 0 when the corpus validates', function () {
        $dir = TempDir::create('trellis-corpus-main-');
        try {
            $written = '';
            $code = ValidateCorpus::main(
                ['--corpus', VALIDATE_CORPUS_ROOT, '--runs', '1', '--no-self', '--in-process', '--out', "{$dir}/record.json"],
                function (string $text) use (&$written): void {
                    $written .= $text;
                },
            );
            $record = json_decode((string) file_get_contents("{$dir}/record.json"), true);
            expect($code)->toBe(0)
                ->and($written)->toContain('overall: ok')
                ->and($record['ok'])->toBeTrue()
                ->and($record['entries'])->toHaveCount(11);
        } finally {
            TempDir::remove($dir);
        }
    });

    test('returns 1 and still writes the record when a budget fails', function () {
        $dir = corpusTempManifest([
            'version' => 1,
            'runs' => 1,
            'entries' => [[
                'id' => 'tight',
                'path' => corpusFixture('clean-small'),
                'role' => 'single',
                'budget' => ['maxMedianMs' => 0.001, 'maxPeakRssMb' => 0.001],
                'checks' => ['index' => ['eq' => 0]],
            ]],
            'pairs' => [],
        ]);
        try {
            $written = '';
            $code = ValidateCorpus::main(['--corpus', $dir, '--in-process', '--out', "{$dir}/record.json"], function (string $text) use (&$written): void {
                $written .= $text;
            });
            expect($code)->toBe(1)
                ->and($written)->toContain('overall: FAIL')
                ->and($written)->toContain('exceeds budget')
                ->and(json_decode((string) file_get_contents("{$dir}/record.json"), true)['ok'])->toBeFalse();
        } finally {
            TempDir::remove($dir);
        }
    });

    test('keeps empty maps as JSON objects in the record file', function () {
        $dir = corpusTempManifest([
            'version' => 1,
            'runs' => 1,
            'entries' => [[
                'id' => 'only',
                'path' => corpusFixture('clean-small'),
                'role' => 'single',
                'budget' => ['maxMedianMs' => 60000, 'maxPeakRssMb' => 4096],
            ]],
            'pairs' => [['id' => 'self', 'before' => 'only', 'after' => 'only']],
        ]);
        try {
            $code = ValidateCorpus::main(['--corpus', $dir, '--in-process', '--out', "{$dir}/record.json"], function (string $text): void {});
            $json = (string) file_get_contents("{$dir}/record.json");
            expect($code)->toBe(0)
                ->and($json)->toContain('"checkResults": {}')
                ->and($json)->toContain('"deltas": {}');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('the entry script exits 1 with the message on an operational error', function () {
        $run = ScriptRunner::run('validate-corpus.php', ['--bogus']);
        expect($run['exitCode'])->toBe(1)
            ->and($run['stderr'])->toContain('unknown flag: --bogus');
    });
});

describe('runCorpusValidation', function () {
    test('validates the fixture corpus: budgets, checks, and pair expectations all hold', function () {
        $record = ValidateCorpus::runCorpusValidation([
            'corpusRoot' => VALIDATE_CORPUS_ROOT,
            'runs' => 1,
            'includeSelf' => false,
            'mode' => 'in-process',
        ]);
        expect($record['entries'])->toHaveCount(11)
            ->and($record['pairs'])->toHaveCount(4)
            ->and($record['ok'])->toBeTrue();
        foreach ($record['pairs'] as $pair) {
            expect($pair['failures'])->toBe([]);
        }
        // The review checks are attached to the single-role entries.
        $checked = array_keys($record['checkResults']);
        sort($checked);
        expect($checked)->toBe(['clean-small', 'incomplete-parse', 'test-separation']);
        // The record renders through the markdown view unchanged.
        $markdown = CorpusReport::formatMarkdown($record);
        expect($markdown)->toContain('### dilution (index 42 → 42)')
            ->toContain('overall: ok');
    });

    test('throws when a pair references an unmeasured entry', function () {
        $dir = corpusTempManifest([
            'version' => 1,
            'runs' => 1,
            'entries' => [[
                'id' => 'only',
                'path' => corpusFixture('clean-small'),
                'role' => 'single',
                'budget' => ['maxMedianMs' => 5000, 'maxPeakRssMb' => 1024],
            ]],
            'pairs' => [['id' => 'broken', 'before' => 'only', 'after' => 'missing']],
        ]);
        try {
            expect(fn() => ValidateCorpus::runCorpusValidation(['corpusRoot' => $dir, 'runs' => 1, 'mode' => 'in-process']))
                ->toThrow(RuntimeException::class, 'pair broken references an unmeasured entry');
        } finally {
            TempDir::remove($dir);
        }
    });
});
