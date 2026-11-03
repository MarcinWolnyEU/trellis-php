<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConditions;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CiRegex;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\YamlCost;
use Trellis\Tests\Safeguards\Support\ChildRuns;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\LimitRepositories;
use Trellis\Tests\Safeguards\Support\SizedCi;
use Trellis\Tests\Safeguards\Support\Steps;
use Trellis\Tests\Support\TempDir;

// No upstream test: the ledger of `CiRegex`, one for an inspection. It runs a pattern of a CI condition once for each distinct text, within
// a budget and with PCRE options and limits of its own, and a run PCRE does not finish decides nothing. It is the work meter too: a loop
// whose work is a product of lists of a file charges it before the work (at most `CiRegex::MAX_WORK` units); past it the file is a limit
// and no CI file is read, so that no budget of the inspection is freed. The repositories of the last describe run in a child PHP at 128M.

describe('the runs of a pattern', function () {
    $run = static fn(string $compiled, string $text): ?bool => CiRegex::within(null, static fn(): ?bool => CiRegex::matches($compiled, $text));

    test('a pattern that PCRE does not run to its end is neither a match nor a non-match', function () use ($run) {
        $long = str_repeat('a', 60) . 'b';
        expect($run('~^(a|aa)+c|a+b$~', $long))->toBeNull()
            ->and($run('~^ma~', 'main'))->toBeTrue()
            ->and($run('~^ma~', 'dev'))->toBeFalse()
            ->and($run('~a~', str_repeat('b', CiRegex::MAX_SUBJECT + 1)))->toBeNull();
    });

    test('an inspection runs each pattern and text once, and at most MAX_RUNS of them', function () {
        $results = CiRegex::within(null, static function (): array {
            $found = [];
            for ($i = 0; $i < CiRegex::MAX_RUNS; $i++) {
                CiRegex::matches('~^x~', "x{$i}");
            }
            $found[] = CiRegex::matches('~^x~', 'x0');
            $found[] = CiRegex::matches('~^x~', 'y-new');

            return $found;
        });
        expect($results)->toBe([true, null]);
    });

    test('runs no pattern with a PCRE option or limit of its own', function () use ($run) {
        expect($run('~(*LIMIT_MATCH=1000000)a~', 'a'))->toBeNull()
            ->and($run('~a(*ACCEPT)~', 'a'))->toBeNull()
            ->and($run('~(*NO_JIT)a~', 'a'))->toBeNull()
            ->and($run('~(?i)a~', 'A'))->toBeNull()
            ->and($run('~a~x', 'a'))->toBeNull()
            ->and($run('~a~i', 'A'))->toBeTrue()
            ->and($run('~^s:(?:(?<=^s:)main)$~', 's:main'))->toBeTrue()
            ->and(CiRegex::compiles('~(*LIMIT_MATCH=1000000)a~'))->toBeFalse()
            ->and(CiRegex::compiles('~(?:a|b)+~'))->toBeTrue();
    });

    test('matches no text with a line break, a vertical tab or a byte outside ASCII', function () use ($run) {
        expect($run('~^main$~', "main\n"))->toBeNull()
            ->and($run('~main~', "main\n"))->toBeNull()
            ->and($run('~\s~', "\x0B"))->toBeNull()
            ->and($run('~^.$~', 'é'))->toBeNull()
            ->and($run('~^a\sb$~', "a\tb"))->toBeTrue()
            ->and($run('~^.~', "\x7f~"))->toBeTrue();
    });

    test('a condition whose pattern PCRE does not finish over a value of the file is not read, and the reading is quick', function () {
        $start = microtime(true);
        $bits = CiConditions::gitlab('$X !~ /^(a|aa)+c|a+b$/ && ($V0 == "v0" || $V1 == "v1" || $V2 == "v2" || $V3 == "v3" || $V4 == "v4" || $V5 == "v5")', ['X' => str_repeat('a', 60) . 'b']);
        expect($bits)->toBe(CiConditions::UNREAD)
            ->and(microtime(true) - $start)->toBeLessThan(10.0);
    });

    test('a GitLab file of many jobs whose patterns set their own PCRE limits reads configured without running a pattern, and quickly', function () {
        $yaml = 'variables:' . "\n" . '  X: "' . str_repeat('a', 60) . 'b"' . "\n";
        for ($i = 0; $i < 40; $i++) {
            $atoms = implode(' && ', array_map(static fn(int $k): string => '$X !~ /(*NO_JIT)(*LIMIT_MATCH=1000000)^(a|aa)+c' . $k . '|a+b$/', range(0, 19)));
            $yaml .= "j{$i}:\n  rules:\n    - if: '{$atoms}'\n      when: never\n    - when: on_success\n  script:\n    - vendor/bin/phpstan analyse\n";
        }
        $start = microtime(true);
        expect(Levels::of(['.gitlab-ci.yml' => $yaml]))->toBe('configured')
            ->and(microtime(true) - $start)->toBeLessThan(10.0);
    });
});

describe('the work meter', function () {
    test('charges the ledger in effect, counts sixteen copies as one unit, and is a limit past MAX_WORK', function () {
        $ledger = new CiRegex();
        CiRegex::within($ledger, static function (): void {
            CiRegex::work(10);
            CiRegex::copies(33);
        });
        expect($ledger->worked())->toBe(12)
            ->and(static fn() => CiRegex::within($ledger, static fn() => CiRegex::work(CiRegex::MAX_WORK)))->toThrow(CiLimitError::class, 'units of work');
        // (with no ledger in effect nothing is counted)
        CiRegex::work(CiRegex::MAX_WORK + 1);
        expect(CiRegex::MAX_WORK)->toBe(524_288);
    });

    test('charges the bytes a loop over a list of the file works on, BYTES to a unit, added up over the charges as the copies are', function () {
        $ledger = new CiRegex();
        CiRegex::within($ledger, static function (): void {
            for ($i = 0; $i < CiRegex::BYTES; $i++) {
                CiRegex::bytes(1);
            }
            for ($i = 0; $i < CiRegex::COPIES; $i++) {
                CiRegex::copies(1);
            }
            CiRegex::work(3);
        });
        expect($ledger->worked())->toBe(5)
            ->and(CiRegex::BYTES)->toBe(1024)
            ->and(static fn() => CiRegex::within($ledger, static fn() => CiRegex::bytes(CiRegex::MAX_WORK * CiRegex::BYTES)))->toThrow(CiLimitError::class, 'units of work');
    });

    test('counts bytes and copies in whole units, and a charge of nothing never throws', function () {
        $ledger = new CiRegex();
        CiRegex::within($ledger, static function () use ($ledger): void {
            CiRegex::bytes(CiRegex::BYTES - 1);
            CiRegex::copies(CiRegex::COPIES - 1);
            expect($ledger->worked())->toBe(0);
            CiRegex::bytes(1);
            CiRegex::copies(CiRegex::COPIES + 1);
            CiRegex::bytesOf(str_repeat('x', 2 * CiRegex::BYTES));
            CiRegex::bytesOf(['not a string']);
            expect($ledger->worked())->toBe(5);
            expect(static fn() => CiRegex::work(CiRegex::MAX_WORK))->toThrow(CiLimitError::class, 'units of work')
                // (past the meter, a charge of less than a unit throws)
                ->and(static fn() => CiRegex::bytes(1))->toThrow(CiLimitError::class)
                ->and(static fn() => CiRegex::copies(1))->toThrow(CiLimitError::class);
            CiRegex::work(0);
            CiRegex::bytes(0);
            CiRegex::copies(0);
            expect($ledger->worked())->toBe(CiRegex::MAX_WORK + 5);
        });
    });

    test('is one for the inspection: a file that spends it is a limit, and so is a later file that charges it', function () {
        $files = new CiFiles();
        $workflow = "on: " . SizedCi::onWithEvents(3000) . "\njobs:\n  t:\n    runs-on: ubuntu-latest\n    strategy:\n      matrix:\n        a: [" . implode(', ', range(1, 64))
            . "]\n    steps:\n      - if: github.event_name == 'zz'\n        run: vendor/bin/phpstan analyse\n";
        $small = "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - if: github.event_name == 'push'\n        run: vendor/bin/phpstan analyse\n";
        $plain = "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpstan analyse\n";
        $first = CiConfigs::parseYamlFile('.github/workflows/a.yml', CiConfigs::GITHUB, $workflow, $files)['entry'];
        $second = CiConfigs::parseYamlFile('.github/workflows/b.yml', CiConfigs::GITHUB, $small, $files)['entry'];
        $third = CiConfigs::parseYamlFile('.github/workflows/c.yml', CiConfigs::GITHUB, $plain, $files)['entry'];
        // (a file read after the meter is spent would be read with the budgets the limited file had not spent: no CI file is read once it is
        // spent (CiFiles::read()), and a file parsed alone after it charges the bytes it reads, so it is a limit)
        expect($first['issue'] ?? '')->toContain('units of work')
            ->and($second['issue'] ?? '')->toContain('units of work')
            ->and($third['issue'] ?? '')->toContain('units of work')
            // (a file read alone has a ledger of its own)
            ->and(CiConfigs::parseYamlFile('.github/workflows/b.yml', CiConfigs::GITHUB, $small, new CiFiles())['entry'])->not->toHaveKey('issue');
    });
});

describe('a limit of the work meter frees no budget of the inspection', function () {
    test('reads no CI file once the meter is spent, and spends the YAML budget with it', function () {
        $root = TempDir::create('trellis-safeguards-');
        try {
            TempDir::write($root, ['.travis.yml' => "language: php\nscript: " . Steps::CHECK . "\n"]);
            $files = new CiFiles();
            expect($files->read($root, '.travis.yml'))->toHaveKey('text')
                ->and(static fn() => CiRegex::within($files->regex, static fn() => CiRegex::work(CiRegex::MAX_WORK + 1)))->toThrow(CiLimitError::class)
                ->and($files->regex->spent())->toBeTrue()
                ->and($files->read($root, '.travis.yml'))->toBe(['issue' => 'too large to read: ' . CiRegex::SPENT])
                // (an absent file stays absent)
                ->and($files->read($root, '.gitlab-ci.yml'))->toBeNull();
            ConfigText::resetBudget();
            expect(ConfigText::parseYaml("a: 1\n")['ok'])->toBeTrue();
            ConfigText::spendBudget();
            expect(ConfigText::parseYaml("a: 1\n"))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
        } finally {
            ConfigText::resetBudget();
            TempDir::remove($root);
        }
    });

    test('credits no workflow read after one that spends the meter, with 7,800 or 7,700 echo lines before it', function () {
        // (with 7,700 lines the later workflow fits in the command budget, with 7,800 it does not: once five `if:` steps have spent the meter
        // neither is read, and every result that depends on CI is unknown)
        $longer = ChildRuns::levels(LimitRepositories::meterThenWorkflow(7800, 5));
        $shorter = ChildRuns::levels(LimitRepositories::meterThenWorkflow(7700, 5));
        expect($longer['levels']['typecheck-script'] ?? '')->not->toBe('structurally-wired')
            ->and(ChildRuns::letters($longer['levels']))->toBe('--uuuuuuuuuuuu')
            ->and($longer['seconds'])->toBeLessThan(2.0)
            ->and(ChildRuns::letters($shorter['levels']))->toBe('--uuuuuuuuuuuu')
            ->and($shorter['seconds'])->toBeLessThan(2.0);
    });

    test('reads the same workflows with three if: steps, under the meter, up to the command budget', function () {
        // (no bound on the seconds here: the logical pass over 7,800 commands of one run takes over 2 s, LOOSE_ENDS item 27)
        $under = ChildRuns::levels(LimitRepositories::meterThenWorkflow(7800, 3));
        expect($under['exit'])->toBe(0, $under['raw'])
            ->and(ChildRuns::letters($under['levels']))->toBe('--uuuuuucuuuuu');
    });

    foreach (['commands', 'command bytes', 'uses', 'visited bytes', 'total bytes', 'yaml', 'regex'] as $budget) {
        test("credits no later file that is over the budget of {$budget} after a file that spent the meter", function () use ($budget) {
            // (file A spends the meter before it spends most of this budget in its own walk; file B is over the budget once A is counted in full)
            $repository = LimitRepositories::afterMeter($budget);
            $run = ChildRuns::levels($repository['files']);
            expect($run['exit'])->toBe(0, $run['raw'])
                ->and($run['clean'])->toBeTrue($run['raw'])
                ->and($run['levels'][$repository['id']] ?? '')->toBe('unknown')
                ->and(in_array('structurally-wired', $run['levels'], true) && $budget !== 'yaml')->toBeFalse()
                ->and($run['seconds'])->toBeLessThan(2.0);
        });
    }
});
