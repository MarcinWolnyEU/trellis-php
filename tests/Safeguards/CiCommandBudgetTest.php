<?php

declare(strict_types=1);

use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\CiLimitError;
use Trellis\Tests\Safeguards\Support\ChildInspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: the command budget of an inspection. Logical lines are charged to it, composer scripts and CI commands share
// it, and a command is analysed in one pass bounded by its bytes: floods of distinct commands, wrapper words, commands that nest
// commands and chains of script references are read or refused in a child PHP at 128M (ChildInspect), never fatal.

/**
 * @param list<string> $commands
 */
function gitlabList(array $commands): string
{
    $yaml = "t:\n  script:\n";
    foreach ($commands as $command) {
        $yaml .= '    - ' . json_encode($command, JSON_UNESCAPED_SLASHES) . "\n";
    }

    return $yaml;
}

/** @return list<string> distinct commands that cycle through several tools and wrappers */
function distinctCommands(int $from, int $count): array
{
    $templates = ['vendor/bin/phpunit --filter T%d', 'vendor/bin/phpstan analyse -c n%d.neon', 'composer run s%d', 'vendor/bin/phpcs --standard=S%d src', 'echo step %d', 'docker run --rm img vendor/bin/pest --group g%d'];
    $commands = [];
    for ($i = $from; $i < $from + $count; $i++) {
        $commands[] = sprintf($templates[$i % 6], $i);
    }

    return $commands;
}

/** @param list<string> $commands */
function workflowOf(array $commands): string
{
    return "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n" . implode("\n", array_map(static fn(string $c): string => "      - run: {$c}", $commands)) . "\n";
}

/**
 * Write one workflow (`w0.yml`, `w1.yml`, …) for each list of commands.
 *
 * @param list<list<string>> $workflows
 */
function floodWorkflows(string $repo, array $workflows): void
{
    foreach ($workflows as $n => $commands) {
        TempDir::write($repo, [".github/workflows/w{$n}.yml" => workflowOf($commands)]);
    }
}

/** @return list<list<string>> the commands of four workflows: 32 copies of `$command` each, every copy with a number of its own */
function floodCopies(string $command): array
{
    return array_map(static fn(int $f): array => array_map(static fn(int $i): string => "{$command} {$f}{$i}", range(1, 32)), [0, 1, 2, 3]);
}

describe('logical lines are charged to the command budget', function () {
    test('a value of many lines stops at the budget, and a small one is read', function () {
        $budget = new CiBudget();
        expect(fn() => CiCommands::logical(str_repeat("a\n", CiBudget::MAX_COMMANDS + 1), $budget))->toThrow(CiLimitError::class)
            ->and(count(CiCommands::logical("a\nb\n", new CiBudget())))->toBe(2)
            ->and(count(CiCommands::logical(str_repeat("a\n", 500))))->toBe(500);
        expect(fn() => CiCommands::logical(str_repeat("\n", CiBudget::MAX_NODES + 1), new CiBudget()))->toThrow(CiLimitError::class);
    });

    test('a .travis.yml script block of 150,000 one-letter lines is too large', function () {
        $run = ChildInspect::resultOfFile('.travis.yml', "script: |\n" . str_repeat(" a\n", 150000));
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toMatch('~too large to read|too complex to parse safely~');
    });

    test('a Jenkinsfile sh with 1 MiB of one-letter lines is too large', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n  sh '''\n" . str_repeat("a\n", 520000) . "'''\n}\n");
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('too large to read');
    });

    test('three 1 MiB workflows of short lines are each too large', function () {
        $run = ChildInspect::result(static function (string $repo): void {
            mkdir($repo . '/.github/workflows', 0777, true);
            $body = "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - run: |\n" . str_repeat("         a\n", 90000);
            foreach (['a', 'b', 'c'] as $name) {
                file_put_contents($repo . "/.github/workflows/{$name}.yml", $body);
            }
        });
        ChildInspect::endedWithin($run, 60.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toMatch('~too large to read|too complex to parse safely~');
    });
});

describe('composer scripts and CI commands share one command budget', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
        $this->result = fn(string $id): array => F::result($this->repo, $id);
    });

    afterEach(function () {
        TempDir::remove($this->repo);
    });

    test('what the scripts leave of the budget is what CI may use', function () {
        $scripts = [];
        for ($i = 0; $i < CiFiles::MAX_COMMANDS - 5; $i++) {
            $scripts["s{$i}"] = "echo {$i}";
        }
        F::put($this->repo, 'composer.json', F::manifest($scripts));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(array_map(static fn(int $i): string => "echo {$i}", range(1, 10))));
        $notes = ($this->result)('ci-pipeline')['notes'];
        expect($notes)->toContain('.github/workflows/ci.yml: not read: the commands of the CI files and composer scripts of this repository exceed the budget');
    });

    test('100,000 composer scripts (5.4 MB) are refused on their size, 8,100 (220 KB) on the command budget', function () {
        foreach ([100000, 8100] as $count) {
            $run = ChildInspect::result(static function (string $repo) use ($count): void {
                $lines = [];
                for ($i = 0; $i < $count; $i++) {
                    $lines[] = '    "s' . $i . '": "echo ' . $i . '"';
                }
                file_put_contents($repo . '/composer.json', "{\n  \"scripts\": {\n" . implode(",\n", $lines) . "\n  }\n}\n");
            }, 'test-script');
            ChildInspect::endedWithin($run, 60.0, (string) $count)
                ->and($run['result']['evidence'])->toBe('unknown')
                ->and($run['result']['notes'])->toContain($count === 100000 ? 'larger than 1048576 bytes' : 'exceed the budget of 8000 commands');
        }
    });
});

describe('distinct commands are analysed once each, up to the command budget', function () {
    test('3000 distinct docker commands near the size cap are read in bounded time', function () {
        $commands = [];
        for ($i = 1; $i <= 3000; $i++) {
            $commands[] = "docker run --rm -v \$PWD:/a img{$i} " . str_repeat("x{$i} ", 20) . "vendor/bin/phpunit{$i}";
        }
        $yaml = gitlabList($commands);
        expect(strlen($yaml))->toBeLessThan(CiFiles::MAX_BYTES);
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
        ChildInspect::endedWithin($run, 30.0);
    });

    test('thousands of distinct plain, tool and substitution commands are read in bounded time', function () {
        $sets = [
            array_map(static fn(int $i): string => "echo step{$i} && composer run-script job{$i} && vendor/bin/phpcs src/dir{$i}", range(1, 6000)),
            array_map(static fn(int $i): string => "vendor/bin/phpunit --filter T{$i} && vendor/bin/rector process dir{$i} && composer audit --locked{$i}", range(1, 6000)),
            array_map(static fn(int $i): string => "echo \$(cat f{$i}) `date` ; (cd x{$i} && vendor/bin/pint) || true", range(1, 9000)),
        ];
        foreach ($sets as $commands) {
            $yaml = gitlabList($commands);
            expect(strlen($yaml))->toBeLessThan(CiFiles::MAX_BYTES);
            $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
            ChildInspect::endedWithin($run, 30.0);
        }
    });

    test('7,900 distinct commands in one .gitlab-ci.yml (just inside the budget) are read, and 19,000 are over the budget, each in under 60 seconds', function () {
        foreach ([[7900, 'structurally-wired'], [19000, 'unknown']] as [$count, $evidence]) {
            $run = ChildInspect::resultOfFile('.gitlab-ci.yml', "t:\n  script:\n    - " . implode("\n    - ", distinctCommands(0, $count)) . "\n");
            ChildInspect::endedWithin($run, 60.0, $evidence)
                ->and($run['result']['evidence'])->toBe($evidence);
        }
    });

    test('7,900 distinct 50-byte commands over four workflows are read, and 39,900 are over the budget, each in under 60 seconds', function () {
        foreach ([[1975, 'structurally-wired'], [9975, 'unknown']] as [$perFile, $evidence]) {
            $run = ChildInspect::result(static fn(string $repo) => floodWorkflows($repo, array_map(
                static fn(int $f): array => array_map(static fn(int $i): string => sprintf('vendor/bin/phpunit --filter T%045d', $f * 10000 + $i), range(1, $perFile)),
                range(0, 3),
            )));
            ChildInspect::endedWithin($run, 60.0, $evidence)
                ->and($run['result']['evidence'])->toBe($evidence);
        }
    });

    test('eight workflows of 10,000 distinct commands each stop at the command budget with an honest unknown for the rest', function () {
        $run = ChildInspect::result(static fn(string $repo) => floodWorkflows($repo, array_map(static fn(int $f): array => distinctCommands($f * 100000, 10000), range(0, 7))));
        ChildInspect::endedWithin($run, 60.0)
            ->and($run['result']['notes'])->toContain('exceed the budget of 8000 commands');
    });
});

describe('wrapper words and commands that nest commands are capped, not recursed into', function () {
    test('wrapper words repeated thousands of times are capped, not recursed into', function () {
        foreach ([str_repeat('time ', 900), str_repeat('sudo ', 500), str_repeat('php ', 900), str_repeat('env A=b ', 300)] as $prefix) {
            $run = ChildInspect::resultOfFile('.gitlab-ci.yml', "t:\n  script: {$prefix}vendor/bin/phpunit\n");
            ChildInspect::endedWithin($run, 30.0)
                ->and($run['result']['evidence'])->toBe('configured');
        }
        foreach ([str_repeat('time ', 2000), str_repeat('php ', 2000)] as $prefix) {
            $run = ChildInspect::resultOfFile('.gitlab-ci.yml', "t:\n  script: {$prefix}vendor/bin/phpunit\n");
            expect($run['exit'])->toBe(0)
                ->and($run['result']['evidence'])->toBe('unknown')
                ->and($run['result']['notes'])->toContain('words; not read');
        }
    });

    test('eight workflows of 15 near-cap php php php … commands are read or refused, never fatal', function () {
        foreach ([1000, 16000] as $words) {
            $commands = array_map(static fn(int $i): string => str_repeat('php ', $words - $i) . 'a', range(0, 14));
            $run = ChildInspect::result(static fn(string $repo) => floodWorkflows($repo, array_fill(0, 8, $commands)));
            ChildInspect::endedWithin($run, 60.0, "{$words}")
                ->and($run['result']['evidence'])->toBe($words === 1000 ? 'configured' : 'unknown');
        }
    });

    test('128 commands of five php words and 15 KB of padding are read in under 60 seconds', function () {
        $command = 'php php php php php vendor/bin/phpunit ' . str_repeat('x', 14000);
        $run = ChildInspect::result(static fn(string $repo) => floodWorkflows($repo, floodCopies($command)));
        ChildInspect::endedWithin($run, 60.0)
            ->and($run['result']['evidence'])->toBe('configured');
    });

    test('nested find -exec and bash -c chains are bounded', function () {
        $find = 'find . ' . str_repeat('-exec find . ', 2000) . '-exec php -l {} \\;';
        $bash = json_encode(str_repeat('bash -c ', 400) . 'vendor/bin/phpunit');
        foreach (["t:\n  script: {$find}\n", "t:\n  script: {$bash}\n"] as $yaml) {
            $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
            ChildInspect::endedWithin($run, 30.0);
        }
    });

    test('eight workflows of 15 find -exec find … commands, one find with 400 nested -execs, sh -c x40 and nested quoting are read in bounded time', function () {
        $run = ChildInspect::result(static function (string $repo): void {
            floodWorkflows($repo, array_fill(0, 8, array_map(static fn(int $i): string => 'find . ' . str_repeat('-exec find . ', 70 - $i) . '-exec vendor/bin/phpunit {} \;', range(0, 14))));
            $nested = 'vendor/bin/phpunit';
            for ($d = 0; $d < 9; $d++) {
                $nested = 'sh -c ' . json_encode($nested);
            }
            file_put_contents($repo . '/.gitlab-ci.yml', "a:\n  script:\n    - " . json_encode(str_repeat('sh -c ', 40) . 'vendor/bin/phpunit') . "\n    - " . json_encode($nested) . "\n    - " . json_encode('find . ' . str_repeat('-exec find . ', 400) . '-exec vendor/bin/phpunit {} \;') . "\n");
        });
        ChildInspect::endedWithin($run, 60.0);
    });

    test('128 find -exec find … commands of 14 KB are too complex: unknown, with a note, in under 60 seconds', function () {
        $command = 'find . ' . str_repeat('-exec find . ', 300) . '-exec vendor/bin/phpunit {} \\; ' . str_repeat('x', 10000);
        $run = ChildInspect::result(static fn(string $repo) => floodWorkflows($repo, floodCopies($command)));
        ChildInspect::endedWithin($run, 60.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('a command has too many invocations or is too complex; not read');
    });
});

describe('script reference chains', function () {
    test('a 1,000-link @sN chain with 1,000 composer sN steps is wired in bounded time', function () {
        $run = ChildInspect::result(static function (string $repo): void {
            $scripts = [];
            for ($i = 0; $i < 1000; $i++) {
                $scripts["s{$i}"] = $i < 999 ? '@s' . ($i + 1) : 'vendor/bin/phpunit';
            }
            F::put($repo, 'composer.json', F::manifest($scripts));
            $steps = array_map(static fn(int $i): string => "composer s{$i}", range(0, 999));
            F::put($repo, '.github/workflows/ci.yml', F::workflow($steps));
        });
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('structurally-wired');
    });

    test('a 4,000-link chain is not fatal and its note stays short', function () {
        $run = ChildInspect::result(static function (string $repo): void {
            $scripts = [];
            for ($i = 0; $i < 4000; $i++) {
                $scripts["s{$i}"] = $i < 3999 ? '@s' . ($i + 1) : 'vendor/bin/phpunit';
            }
            F::put($repo, 'composer.json', F::manifest($scripts));
            F::put($repo, '.github/workflows/ci.yml', F::workflow(['composer s0']));
        }, 'test-script');
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('structurally-wired')
            ->and($run['result']['notes'])->toContain('… 3995 more → ')
            ->and(strlen(json_encode($run['result'])))->toBeLessThan(1500);
    });
});
