<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConditions;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\CiPatterns;
use Trellis\Safeguards\CiRegex;
use Trellis\Safeguards\GreenCondition;
use Trellis\Tests\Safeguards\Support\CacheRepositories;
use Trellis\Tests\Safeguards\Support\ChildRuns;
use Trellis\Tests\Support\TempDir;

// No upstream test: the values an inspection works out once and keeps. Every cache kept across the files of an inspection is
// bounded, and its work is charged before the value is made; a file reads after files that fill a cache as it reads alone, and a
// value that is read once reads as when it is read again for each job, step or question (in a child PHP at 128M, ChildRuns).
// The readings are the 14 results as letters: W wired, c configured, - absent, u unknown.

describe('every cache kept across the files of an inspection is bounded, and its work charged before', function () {
    test('keeps at most MAX_KEPT bytes of keys, and past it works a value out again each time', function () {
        $ledger = new CiRegex();
        $made = 0;
        CiRegex::within($ledger, static function () use (&$made): void {
            $make = static function () use (&$made): int {
                return ++$made;
            };
            $key = str_repeat('k', 1024);
            for ($i = 0; $i < intdiv(CiRegex::MAX_KEPT, 1024); $i++) {
                CiRegex::remembered(sprintf('%04d', $i) . substr($key, 4), $make);
            }
            expect($made)->toBe(intdiv(CiRegex::MAX_KEPT, 1024))
                ->and(CiRegex::remembered('0000' . substr($key, 4), $make))->toBe(1)
                ->and($made)->toBe(intdiv(CiRegex::MAX_KEPT, 1024));
            CiRegex::remembered('over', $make);
            CiRegex::remembered('over', $make);
            expect($made)->toBe(intdiv(CiRegex::MAX_KEPT, 1024) + 2);
        });
    });

    test('charges what it works out for the memo before, one unit for each byte of the key: a parse of an if: or a condition, a pattern', function () {
        $ledger = new CiRegex();
        $if = "github.ref == 'refs/heads/main'";
        CiRegex::within($ledger, static function () use ($if, $ledger): void {
            expect(GreenCondition::isFalse($if))->toBeFalse()
                ->and($ledger->worked())->toBe(strlen("g\0" . $if));
            // (the second reading of the same if: is the tree kept for the inspection, and parses nothing)
            GreenCondition::gates($if, []);
            expect($ledger->worked())->toBe(strlen("g\0" . $if));
            $condition = '$CI_COMMIT_BRANCH == "main"';
            CiConditions::some(false, [[$condition, []]], static fn(Closure $holds): bool => $holds(0));
            expect($ledger->worked())->toBeGreaterThanOrEqual(strlen("g\0" . $if) + strlen("c0\0" . $condition));
            $before = $ledger->worked();
            CiPatterns::compile('^ab+c$');
            expect($ledger->worked())->toBe($before + strlen("p\0^ab+c$"));
        });
        // (with no ledger, nothing is kept and nothing is charged)
        expect(GreenCondition::isFalse('failure()'))->toBeTrue();
    });

    test('keeps what is remembered for the inspection apart by syntax, flags and ledger', function () {
        $ledger = new CiRegex();
        CiRegex::within($ledger, static function (): void {
            // (the same text is another condition for GitLab and for Travis; a pattern with and without `i`; samples once the ledger's runs are spent)
            $gitlab = CiConditions::some(false, [['$A == "x"', []]], static fn(Closure $holds): bool => $holds(0));
            $travis = CiConditions::some(true, [['$A == "x"', []]], static fn(Closure $holds): bool => $holds(0));
            expect($gitlab)->not->toBe($travis)
                ->and(CiPatterns::compile('a'))->toBe('~a~')
                ->and(CiPatterns::compile('a', 'i'))->toBe('~a~i');
            $first = CiPatterns::samples('^ab', (string) CiPatterns::compile('^ab'));
            for ($i = 0; CiRegex::matches('~^z~', "s{$i}") !== null && $i < CiRegex::MAX_RUNS + 1; $i++) {
            }
            expect(CiPatterns::samples('^ab', (string) CiPatterns::compile('^ab')))->toBe($first);
        });
    });

    // (the later file reads as it reads alone: the readings of the files that fill the cache are their own; the regex ledger's runs are spent, lower)
    $both = ['if trees' => '---W----W-----', 'gitlab conditions' => '---W----W-----', 'travis conditions' => '---W----W-----', 'patterns' => '---W----W-----',
        'pattern runs' => '---c----c-----', 'values read once' => '---W----W-----', 'variable words' => '---W----W-----', 'travis texts' => '---Wc---W-----',
        'reference markers' => '---W----W-----', 'shell analyses' => '---W----W-----', 'listings' => '---W----W-----'];
    foreach (CacheRepositories::names() as $name) {
        test("reads a file after one that fills a cache as it reads alone, or lower: {$name}", function () use ($name, $both) {
            $case = CacheRepositories::filling($name);
            [$filled, $alone] = [ChildRuns::readings($case['fill'] + $case['second']), ChildRuns::readings($case['second'])];
            // (a run at or over the bound on a loaded machine is decided by the least of three runs, as in Ladders)
            $seconds = $filled['seconds'];
            if ($seconds >= 2.0) {
                $seconds = min($seconds, ChildRuns::leastSeconds(($case['fill'] + $case['second']) + ['composer.json' => ChildRuns::COMPOSER], 3));
            }
            expect($filled['exit'])->toBe(0, $filled['raw'])
                ->and($filled['letters'])->toBe($both[$name])
                ->and($alone['letters'])->toBe('---W----W-----')
                ->and($name === 'pattern runs' ? $filled['typecheck'] !== 'structurally-wired' : $filled['typecheck'] === $alone['typecheck'])->toBeTrue()
                ->and($seconds)->toBeLessThan(2.0)
                ->and($filled['peak'])->toBeLessThan(64 << 20);
        });
    }
});

describe('what is read once', function () {
    // (in each repository what the value is made of changes after its first reading: the reading is the one of a value worked out again each time)
    $expected = [
        'github env modes, the later job sets BASH_ENV' => '---c----c-----',
        'github env modes, the earlier job sets BASH_ENV' => '---W----W-----',
        'github env modes, the workflow sets SHELLOPTS' => '---c----c-----',
        'github matrix, an included key that holds' => '---W----W-----',
        'github matrix, an included key of an excluded cell' => '---c----c-----',
        'github the same if: under two matrices' => '---c----c-----',
        'github a working-directory, then another' => '---c----c-----',
        'github the words of env:, another value' => '---W----W-----',
        'gitlab the words of variables:, another value' => '---W----W-----',
        'gitlab workflow: rules set BASH_ENV' => '---c----c-----',
        'gitlab workflow: rules set a variable a job rule reads' => '---c----c-----',
        'gitlab a stage named twice, a need on a later stage' => '---c----c-----',
        'gitlab a stage named twice, a need on an earlier stage' => '---W----W-----',
        'gitlab needs in a cycle' => '---c----c-----',
        'gitlab two rules over one variable' => '---W----W-----',
        'travis env.global read by a job if:' => '---cc---c-----',
        'travis the first php of the root, allowed to fail' => '---cW---W-----',
        'travis allow_failures by env, two jobs' => '---Wc---W-----',
        'travis allow_failures by env, white space' => '---cc---c-----',
    ];
    foreach (CacheRepositories::readOnce() as $label => $files) {
        test("{$label}: a value read once reads as when it is read for each job, step or question", function () use ($files, $label, $expected) {
            expect(ChildRuns::letters(ChildRuns::levels($files)['levels']))->toBe($expected[$label]);
        });
    }

    test('reads a BASH_ENV that the variables: of a GitLab file set as configured, and the same file without one as wired', function () {
        // (the controls of the row `gitlab workflow: rules set BASH_ENV` above, the same file with the variable set by a rule of `workflow:`)
        expect(ChildRuns::letters(ChildRuns::levels(CacheRepositories::bashEnv('variables'))['levels']))->toBe('---c----c-----')
            ->and(ChildRuns::letters(ChildRuns::levels(CacheRepositories::bashEnv('unset'))['levels']))->toBe('---W----W-----');
    });

    test('lists a directory again for a name made after it was listed', function () {
        $root = TempDir::create('trellis-safeguards-');
        try {
            $files = new CiFiles();
            expect($files->read($root, 'Jenkinsfile'))->toBeNull();
            TempDir::write($root, ['Jenkinsfile' => "pipeline {\n}\n"]);
            expect($files->read($root, 'Jenkinsfile'))->toHaveKey('text');
        } finally {
            TempDir::remove($root);
        }
    });
});
