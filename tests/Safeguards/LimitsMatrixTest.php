<?php

declare(strict_types=1);

use Trellis\Safeguards\Bounded;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\ConfigText;
use Trellis\Tests\Safeguards\Support\ChildInspect as C;
use Trellis\Tests\Safeguards\Support\YamlHiddenCosts;
use Trellis\Tests\Safeguards\Support\YamlShapes;

// No upstream test: the budget-filling matrix. Every expensive command shape is crossed with every CI provider and with composer
// scripts, filled to the command budget, and inspected in a child PHP with memory_limit=128M: no fatal, under 60 seconds of
// processor time, bounded results. Then the worst YAML shape of each cost dimension at its limit, and every kind of file at its own
// limit at once. The 60 seconds are the processor time of the child (`ChildInspect::run()`): the time on the clock depends on the
// load of the machine, and keeps a bound of its own, five times as wide, that catches a child that waits instead of working.

/**
 * What does not hold of the inspection of `$provider` filled with the command shape `$name`: nothing, or each bound that is passed.
 *
 * @param array<string, mixed> $run what {@see C::run()} returned
 * @return array<string, mixed>
 */
function matrixProblems(string $name, string $provider, array $run): array
{
    $wired = ($run['results']['test-script']['evidence'] ?? '') === 'structurally-wired';

    return array_filter([
        'exit' => $run['exit'] === 0 ? null : substr($run['raw'], 0, 300),
        'slow' => $run['seconds'] < 60.0 && $run['wall'] < 300.0 ? null : [$run['seconds'], $run['wall']],
        'peak' => $run['peak'] < 128 * 1048576 ? null : $run['peak'],
        'findings' => $run['findings'] <= Bounded::MAX_FINDINGS + 1 ? null : $run['findings'],
        'results' => array_keys(array_filter($run['results'], static fn(array $r): bool => count($r['locations']) > Bounded::MAX_LOCATIONS + 1 || strlen($r['notes'] ?? '') >= 16384)),
        'semantics' => match (true) {
            $name === 'non-gating checks' && $wired => 'a run that is not gating wired the safeguard',
            // Travis runs an item without errexit: of `phpunit;phpcs;phpstan;composer audit` only the last statement decides
            $name === 'four checks per command' && $provider === 'travis' && $wired => 'a check before the last statement of a Travis item was wired',
            $name === 'four checks per command' && $provider !== 'travis' && !str_starts_with($provider, 'composer') && !$wired => 'a wired check was not wired',
            default => null,
        },
    ], static fn(mixed $problem): bool => $problem !== null && $problem !== []);
}

describe('every expensive shape fills the budget on every provider', function () {
    foreach (C::shapes() as $name => $shape) {
        test("{$name} x 8 providers at 7,900 commands, in 128M: no fatal, bounded time, memory and report", function () use ($name, $shape) {
            $commands = array_map($shape, range(1, CiFiles::MAX_COMMANDS - 100));
            $problems = [];
            foreach (C::PROVIDERS as $provider) {
                $problems[$provider] = matrixProblems($name, $provider, C::run(static fn(string $repo) => C::write($repo, $provider, $commands)));
            }
            expect(array_filter($problems))->toBe([]);
        });
    }

    test('one command over the budget makes the CI unknown on every provider, in 128M', function () {
        $commands = array_map(C::shapes()['four surfaces per command'], range(1, CiFiles::MAX_COMMANDS + 1));
        foreach (['github', 'gitlab', 'circleci', 'travis', 'semaphore', 'jenkins'] as $provider) {
            $run = C::run(static fn(string $repo) => C::write($repo, $provider, $commands));
            expect($run['exit'])->toBe(0)
                ->and($run['seconds'])->toBeLessThan(60.0)
                ->and($run['results']['ci-pipeline']['evidence'])->toBe('unknown', $provider);
        }
    });

    test('a composer.json over 1 MiB is unknown in 128M, whatever its scripts are', function () {
        $commands = array_map(C::shapes()['two missing paths'], range(1, 30000));
        $run = C::run(static fn(string $repo) => C::write($repo, 'composer', $commands));
        expect($run['exit'])->toBe(0)
            ->and($run['seconds'])->toBeLessThan(60.0)
            ->and($run['results']['test-script']['evidence'])->toBe('unknown')
            ->and($run['results']['test-script']['notes'])->toContain('larger than ' . ConfigText::MAX_CONFIG_BYTES);
    });
});

describe('the worst YAML shape of each cost dimension, at its limit, in 128M', function () {
    foreach (YamlShapes::TERMS as $term) {
        test("{$term}: parsed within the estimate, and one step more is refused at once", function () use ($term) {
            $at = C::parse(YamlShapes::atLimit($term));
            expect($at['status'])->toBeIn(['parsed', 'invalid'], $at['raw'])
                ->and($at['seconds'])->toBeLessThan(30.0)
                ->and($at['peak'])->toBeLessThan(96 * 1048576);
            $over = C::parse(YamlShapes::overLimit($term));
            expect($over['status'])->toBe('refused', $over['raw'])
                ->and($over['seconds'])->toBeLessThan(30.0);
        });
    }

    // These shapes hide a cost from a scan that reads quotes, anchors or separators: each is priced by raw counts.
    foreach (YamlHiddenCosts::FAMILIES as $name) {
        test("hidden-cost shape {$name}: the largest the model accepts is parsed in 128M within the limit, the next size up is refused", function () use ($name) {
            $n = YamlHiddenCosts::atLimit($name);
            $shape = YamlHiddenCosts::all()[$name];
            $at = C::parse($shape($n));
            expect($at['status'])->toBeIn(['parsed', 'invalid'], $at['raw'])
                ->and($at['seconds'])->toBeLessThan(30.0)
                ->and($at['peak'])->toBeLessThan(96 * 1048576);
            $over = C::parse($shape($n * 2 + 1));
            expect($over['status'])->toBe('refused', $over['raw']);
        });
    }

    test('merges of a 3,500-key block, 120 nested keys, a blank run of 524,288: each refused at once and unknown through the inspection', function () {
        $merges = "b: &b\n" . implode('', array_map(static fn(int $i): string => "  k{$i}: v\n", range(1, 3500))) . implode('', array_map(static fn(int $i): string => "m{$i}:\n  <<: *b\n", range(1, 1600)));
        $deep = '';
        for ($i = 0; $i < 120; $i++) {
            $deep .= str_repeat(' ', $i) . "n{$i}:\n";
        }
        $deep .= implode('', array_map(static fn(int $i): string => str_repeat(' ', 120) . "k{$i}: v\n", range(1, 60000)));
        foreach ([$merges, $deep, 'a' . str_repeat(' ', 524_288) . "b\n", '- a' . str_repeat(' ', 524_288) . "b\n"] as $text) {
            $parse = C::parse($text);
            expect($parse['status'])->toBe('refused', $parse['raw'])
                ->and($parse['seconds'])->toBeLessThan(30.0);
            $run = C::run(static function (string $repo) use ($text): void {
                file_put_contents($repo . '/deptrac.yaml', $text);
            });
            expect($run['exit'])->toBe(0, $run['raw'])
                ->and($run['seconds'])->toBeLessThan(30.0)
                ->and($run['results']['architecture-check']['evidence'])->toBe('unknown');
        }
    });

    test('a flow nesting bomb is refused by the cost model, before symfony/yaml sees it', function () {
        $bomb = C::parse('a: ' . str_repeat('[', 200_000) . "\n");
        expect($bomb['status'])->toBe('refused', $bomb['raw']);
    });

    test('six files at the aggregate limit are refused, not parsed for minutes', function () {
        $text = YamlShapes::atLimit('flow');
        $run = C::run(static function (string $repo) use ($text): void {
            foreach (['deptrac.yaml', 'lefthook.yml', '.pre-commit-config.yaml', 'grumphp.yml', '.gitlab-ci.yml', '.travis.yml'] as $file) {
                file_put_contents($repo . '/' . $file, $text);
            }
        });
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['seconds'])->toBeLessThan(60.0);
    });
});

describe('the combined worst case', function () {
    foreach ([1, 2] as $attempt) {
        test("every kind of file at its own limit, in one repository, is inspected in 128M with no fatal, run {$attempt} of 2", function () {
            $run = C::run(C::combined(...));
            expect($run['exit'])->toBe(0, $run['raw'])
                ->and($run['seconds'])->toBeLessThan(60.0)
                ->and($run['peak'])->toBeLessThan(96 * 1048576)
                ->and($run['results'])->toHaveCount(14)
                ->and($run['findings'])->toBeLessThanOrEqual(Bounded::MAX_FINDINGS + 1);
        });
    }
});
