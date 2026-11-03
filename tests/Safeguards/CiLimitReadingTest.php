<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\CiIssue;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CiRegex;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\YamlCost;
use Trellis\Tests\Safeguards\Support\ChildRuns;
use Trellis\Tests\Safeguards\Support\LimitRepositories;
use Trellis\Tests\Support\TempDir;

// No upstream test: a CI file that is a limit (the work meter is spent, or the file is over a bound of a file or of the inspection)
// ends CI reading: no later file is read and credited as if the first had cost nothing. The repositories are those of
// LimitRepositories::afterLimit(), read in a child PHP at 128M (ChildRuns) and, for the issue of each file, in this process.

/**
 * The issue of each CI file, loaded in this process as an inspection loads them (one CiFiles, the YAML budget reset).
 *
 * @param array<string, string> $files
 * @return array<string, string> the issue by path (`''` for a file read)
 */
function ciIssues(array $files): array
{
    $root = TempDir::create('trellis-safeguards-');
    try {
        TempDir::write($root, $files);
        ConfigText::resetBudget();
        $ci = new CiFiles();
        $issues = [];
        foreach (CiConfigs::load($root, Context::loadWorkflows($root, $ci), $ci) as $entry) {
            $issues[$entry['path']] = $entry['issue'] ?? '';
        }

        return $issues;
    } finally {
        ConfigText::resetBudget();
        TempDir::remove($root);
    }
}

describe('a CI file that is a limit of any kind ends CI reading', function () {
    test('says why a later file is not read: the meter, or the first limit of another kind', function () {
        $meter = new CiRegex();
        expect(static fn() => CiRegex::within($meter, static fn() => CiRegex::work(CiRegex::MAX_WORK + 1)))->toThrow(CiLimitError::class)
            ->and($meter->stopped())->toBe(CiRegex::SPENT);
        $nodes = new CiRegex();
        expect($nodes->spent())->toBeFalse()
            ->and($nodes->stopped())->toBeNull();
        $nodes->stop('the file describes more than 200000 nodes');
        $nodes->stop('a later limit');
        expect($nodes->spent())->toBeTrue()
            ->and($nodes->stopped())->toBe(CiRegex::AFTER . 'the file describes more than 200000 nodes')
            ->and(CiIssue::isLimit(CiIssue::TOO_LARGE . (string) $nodes->stopped()))->toBeTrue();
    });

    // (the first three kinds, named here by what stops file A: A leaves no room in the command budget for file B, which is refused, not credited)
    $names = ['aliased matrix keys' => 'the keys of an aliased matrix entry', 'aliased runs-on bytes' => 'the bytes of an aliased runs-on',
        'travis if bytes' => 'the bytes of Travis if:s'];
    $letters = ['aliased matrix keys' => '--uuuuuuuuuuuu', 'aliased runs-on bytes' => '--uuuuuuuuuuuu', 'travis if bytes' => '--uuuuuuuuuuuu',
        'file commands' => '--uuuuuuuuuuuu', 'file uses' => '--uuuuuuuuuuuu',
        'inspection uses' => '--uuuuuucuuuuu', 'inspection bytes' => '--uuuuuuuuuuuu', 'matrix keys' => '--uuuuuuuuuuuu', 'statements' => '--uuuuuuuuuuuu',
        'nesting' => '--uuuuuuuuuuuu', 'semaphore' => '--uuuuuuuuuuuu'];
    foreach ($letters as $kind => $expected) {
        test('credits no file after a limit: ' . ($names[$kind] ?? $kind), function () use ($kind, $expected) {
            $files = LimitRepositories::afterLimit($kind);
            $run = ChildRuns::readings($files);
            expect($run['exit'])->toBe(0, $run['raw'])
                ->and($run['clean'])->toBeTrue($run['raw'])
                ->and($run['typecheck'])->not->toBe('structurally-wired')
                ->and($run['letters'])->toBe($expected)
                // (statements: the status analysis reads 20,000 statements before its limit, about 1.5 s on a quiet machine)
                ->and($run['seconds'])->toBeLessThan($kind === 'statements' ? 3.0 : 2.0);
            // (the files: A is a limit, every CI file after it is one too, with the reason of A; a pipeline A promotes is not reached)
            $issues = array_values(ciIssues($files + ['composer.json' => ChildRuns::COMPOSER]));
            $first = array_search(true, array_map(static fn(string $issue): bool => str_starts_with($issue, CiIssue::TOO_LARGE), $issues), true);
            expect($first)->toBeInt();
            foreach (array_slice($issues, (int) $first + 1) as $later) {
                expect($later)->toBe(CiIssue::TOO_LARGE . CiRegex::AFTER . substr($issues[(int) $first], strlen(CiIssue::TOO_LARGE)));
            }
        });
    }

    test('spends the YAML budget after a limit of any kind, as after the meter', function () {
        $root = TempDir::create('trellis-safeguards-');
        try {
            TempDir::write($root, LimitRepositories::afterLimit('matrix keys'));
            ConfigText::resetBudget();
            Context::loadSafeguardContext($root);
            expect(ConfigText::parseYaml("a: 1\n"))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
        } finally {
            ConfigText::resetBudget();
            TempDir::remove($root);
        }
    });
});
