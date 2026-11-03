<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiCollector;
use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CiWalk;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\GitlabWalker;
use Trellis\Safeguards\GroovyTokens;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\ChildInspect;

// No upstream test: the budgets a CI file is read within. A walk counts nodes, commands, bytes and uses against the budget of its
// file (CiBudget) and of the inspection (CiFiles); the bytes of a command are charged before they are copied, and a string that is
// repeated is charged each time. Shell input inside a CI file is read within the same bounds, in a child PHP at 128M.

/** A CI file whose one block scalar of `$bytes` bytes is aliased `$aliases` times. */
function aliasedBlock(string $provider, int $bytes, int $aliases): string
{
    $big = str_repeat('a', $bytes);

    return match ($provider) {
        'GitLab CI' => ".x:\n  script: &a |\n    {$big}\n" . implode('', array_map(static fn(int $i): string => "j{$i}:\n  script: *a\n", range(1, $aliases))),
        'GitHub Actions' => "on: push\nx: &a |\n  {$big}\njobs:\n  j:\n    steps:\n" . str_repeat("      - run: *a\n", $aliases),
        default => "x: &a |\n  {$big}\nscript:\n" . str_repeat("  - *a\n", $aliases),
    };
}

describe('the budgets of a file and of an inspection', function () {
    test('throws a CiLimitError past its node and command budgets', function () {
        $budget = new CiBudget();
        expect(fn() => $budget->node(CiBudget::MAX_NODES + 1))->toThrow(CiLimitError::class);
        $budget = new CiBudget();
        expect(function () use ($budget) {
            for ($i = 0; $i <= CiBudget::MAX_COMMANDS; $i++) {
                $budget->command();
            }
        })->toThrow(CiLimitError::class);
    });

    test('CiWalk reads only strings and lists of strings as commands', function () {
        expect(CiWalk::strings(['a', ['b', 3, true, ['k' => 'v']], 'c'], new CiBudget()))->toBe(['a', 'b', 'c'])
            ->and(CiWalk::strings(['k' => 'v'], new CiBudget()))->toBe([])
            ->and(CiWalk::strings('x', new CiBudget()))->toBe(['x']);
    });

    test('the command budget of an inspection is counted in commands and in bytes', function () {
        $files = new CiFiles();
        $commands = static fn(int $n, int $bytes): array => array_fill(0, $n, ['text' => str_repeat('a', $bytes)]);
        expect($files->chargeCommands($commands(CiFiles::MAX_COMMANDS, 1)))->toBeNull()
            ->and($files->chargeCommands($commands(1, 1)))->toContain('exceed the budget of 8000 commands');
        $files = new CiFiles();
        expect($files->chargeCommands($commands(1, CiFiles::MAX_COMMAND_BYTES)))->toBeNull()
            ->and($files->chargeCommands($commands(1, 1)))->toContain('1048576 bytes');
    });

    test('GitLab: the walk of rules over worlds stays within its budget on many jobs and conditions', function () {
        $yaml = "variables:\n" . implode('', array_map(static fn(int $i): string => "  V{$i}: \"{$i}\"\n", range(0, 39)));
        for ($j = 0; $j < 40; $j++) {
            $rules = implode('', array_map(static fn(int $i): string => "    - if: \$V{$i} == \"{$i}\" && \$OTHER{$i} != \"x\"\n      when: never\n", range(0, 5)));
            $yaml .= "j{$j}:\n  rules:\n{$rules}    - when: on_success\n  script: echo {$j}\n";
        }
        $budget = new CiBudget();
        $walked = GitlabWalker::walk(Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS), $budget);
        expect(count($walked['commands']))->toBe(40)
            ->and($budget->spent()['nodes'])->toBeLessThan(20_000);
    });
});

describe('the budgets of a file and of an inspection, by the status model alone', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('the caps of a file, of an inspection, of the Groovy tokens and of the shell depth are pinned', function () {
        expect(CiBudget::MAX_NODES)->toBe(200_000)
            ->and(CiBudget::MAX_COMMANDS)->toBe(20_000)
            ->and(CiBudget::MAX_BYTES)->toBe(2_097_152)
            ->and(CiBudget::MAX_USES)->toBe(10_000)
            ->and(CiFiles::MAX_COMMANDS)->toBe(8_000)
            ->and(CiFiles::MAX_COMMAND_BYTES)->toBe(1_048_576)
            ->and(CiFiles::MAX_VISITED_BYTES)->toBe(8_388_608)
            ->and(CiFiles::MAX_USES)->toBe(10_000)
            ->and(GroovyTokens::MAX_TOKENS)->toBe(60_000)
            ->and((new ReflectionClassConstant(ShellSegments::class, 'MAX_SHELL_DEPTH'))->getValue())->toBe(3);
    });

    test('an alias tree is refused on its nodes (2^18 leaves), and on its commands (2^15 strings)', function () {
        $tree = static function (int $levels, string $leaf): string {
            $y = ".a0: &a0 [{$leaf}, {$leaf}]\n";
            for ($i = 1; $i <= $levels; $i++) {
                $y .= ".a{$i}: &a{$i} [*a" . ($i - 1) . ", *a" . ($i - 1) . "]\n";
            }

            return $y . "job:\n  script: *a{$levels}\n";
        };
        $nodes = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', $tree(17, '1'), refuse: false)['entry'];
        $commands = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', $tree(14, 'x'), refuse: false)['entry'];
        $fine = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', $tree(10, 'x'), refuse: false)['entry'];
        expect($nodes['issue'] ?? '')->toContain('more than 200000 nodes')
            ->and($commands['issue'] ?? '')->toContain('more than 20000 commands')
            ->and($fine['issue'] ?? null)->toBeNull()
            ->and(count($fine['commands']))->toBe(2048);
    });

    test('a workflow that lists 10,002 uses and externals is refused, 10,000 are read (a local ./ use is both)', function () {
        $workflow = static fn(int|float $n): string => "on: push\njobs:\n  a:\n    steps:\n" . implode('', array_map(static fn(int $i): string => "      - uses: ./x/{$i}\n", range(1, (int) $n)));
        $fine = CiConfigs::parseYamlFile('.github/workflows/a.yml', 'GitHub Actions', $workflow(CiBudget::MAX_USES / 2), refuse: false)['entry'];
        $over = CiConfigs::parseYamlFile('.github/workflows/a.yml', 'GitHub Actions', $workflow(CiBudget::MAX_USES / 2 + 1), refuse: false)['entry'];
        expect($fine['issue'] ?? null)->toBeNull()
            ->and(count($fine['uses']))->toBe(CiBudget::MAX_USES / 2)
            ->and($over['issue'] ?? '')->toContain('lists more than 10000 uses and externals');
    });

    test('the budget of an inspection is charged by every file and refuses the one that passes it', function () {
        $files = new CiFiles();
        $files->chargeVisited(CiFiles::MAX_VISITED_BYTES);
        expect(fn() => $files->chargeVisited(1))->toThrow(CiLimitError::class);
        $files = new CiFiles();
        for ($i = 0; $i < CiFiles::MAX_USES; $i++) {
            $files->chargeUse();
        }
        expect(fn() => $files->chargeUse())->toThrow(CiLimitError::class);
        // two files that are each under the limit of a file add up past the limit of the inspection
        $shared = new CiFiles();
        $first = new CiBudget($shared);
        $second = new CiBudget($shared);
        for ($i = 0; $i < 6_000; $i++) {
            $first->use();
        }
        expect(fn() => (static function () use ($second): void {
            for ($i = 0; $i < 6_000; $i++) {
                $second->use();
            }
        })())->toThrow(CiLimitError::class)
            ->and($first->spent()['uses'])->toBe(6_000);
        $bytes = new CiFiles();
        (new CiBudget($bytes))->bytes(1_000);
        (new CiBudget($bytes))->bytes(2_000);
        expect($bytes->visited())->toBe(3_000);
        $spent = new CiFiles();
        $spent->chargeVisited(CiFiles::MAX_VISITED_BYTES - 1000);
        $refused = CiConfigs::parseYamlFile('ci.yml', 'Travis CI', aliasedBlock('Travis CI', 5_000, 2), $spent, refuse: false)['entry'];
        expect($refused['issue'] ?? '')->toContain('more than ' . CiFiles::MAX_VISITED_BYTES . ' bytes');
    });
});

describe('the bytes of a command are charged before they are copied, a repeated string each time, by the status model alone', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('every visit of a string is charged again, and so are the lines a quote joins', function () {
        $budget = new CiBudget();
        CiWalk::strings(['abc', ['abc', 'abcd']], $budget);
        expect($budget->spent())->toBe(['nodes' => 4, 'commands' => 3, 'bytes' => 10, 'uses' => 0]);
        $logical = new CiBudget();
        CiCommands::logical("echo \"a\nbc\"", $logical);
        // the value, then the one line joined
        expect($logical->spent()['bytes'])->toBe(strlen("echo \"a\nbc\"") + strlen("bc\"") + 1);
        $continued = new CiBudget();
        CiCommands::logical("a \\\nbb \\\nccc", $continued);
        // the value, then the two lines a backslash joined
        expect($continued->spent()['bytes'])->toBe(strlen("a \\\nbb \\\nccc") + strlen('bb \\') + 1 + strlen('ccc') + 1);
    });

    test('the walkers charge a command, a uses and an external when they take it', function () {
        $budget = new CiBudget();
        $out = new CiCollector($budget);
        $out->command('abcd');
        $out->uses('actions/checkout@v4');
        $out->external('uses: ./x');
        expect($budget->spent())->toBe(['nodes' => 0, 'commands' => 1, 'bytes' => 4 + 19 + 9, 'uses' => 2]);
    });

    foreach (['GitLab CI', 'GitHub Actions', 'Travis CI'] as $provider) {
        test("{$provider}: a 100 KB block aliased 1,300 times is refused on its bytes, not read", function () use ($provider) {
            $entry = CiConfigs::parseYamlFile('ci.yml', $provider, aliasedBlock($provider, 100_000, 1300), refuse: false)['entry'];
            expect($entry['issue'] ?? '')->toContain('more than 2097152 bytes of commands')
                ->and($entry['commands'])->toBe([]);
        });

        test("{$provider}: the same block aliased 15 times (300 KB charged twice over) is still read", function () use ($provider) {
            $entry = CiConfigs::parseYamlFile('ci.yml', $provider, aliasedBlock($provider, 10_000, 15), refuse: false)['entry'];
            expect($entry['issue'] ?? null)->toBeNull()
                ->and(count($entry['commands']))->toBe(15);
        });
    }

    test('a CI file charges the inspection once in the walkers and once in the logical pass', function () {
        $files = new CiFiles();
        CiConfigs::parseYamlFile('ci.yml', 'Travis CI', "script:\n  - echo abc\n  - echo de\n", $files, refuse: false);
        expect($files->visited())->toBe(2 * (strlen('echo abc') + strlen('echo de')));
    });
});

describe('shell input inside a CI file', function () {
    test('a CI file with a command over the word cap is an issue', function () {
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "t:\n  script: vendor/bin/phpunit " . str_repeat('a ', 1100) . "\n")['entry'];
        expect($entry['issue'])->toBe('a command is over 16384 bytes or 1024 words; not read');
    });

    test('a 700 KB command is unread, not scanned', function () {
        $run = ChildInspect::resultOfFile('.github/workflows/ci.yml', "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - run: echo " . str_repeat('a ', 358000) . "\n");
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown');
    });

    test('a 1 MB run of one-letter commands is bounded', function () {
        $run = ChildInspect::resultOfFile('.github/workflows/ci.yml', "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - run: " . str_repeat('a;', 500000));
        ChildInspect::endedWithin($run, 30.0);
    });

    test('a 40000-deep subshell chain is unread in bounded time', function () {
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', "t:\n  script: " . str_repeat('(', 40000) . 'a' . str_repeat(')||true', 40000) . "\n");
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown');
    });

    test('a long and-or list under the command cap is read in bounded time', function () {
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', "t:\n  script: " . str_repeat('vendor/bin/phpunit && ', 2900) . "echo ok || echo failed\n");
        ChildInspect::endedWithin($run, 30.0);
    });
});
