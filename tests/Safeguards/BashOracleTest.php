<?php

declare(strict_types=1);

use Trellis\Tests\Safeguards\Fixtures\OracleCores;
use Trellis\Tests\Safeguards\Support\OracleSteps;
use Trellis\Tests\Support\TempDir;

// No upstream test: the frozen bash oracle. `Fixtures/bash-oracle/oracle.json` holds, for every core of `OracleCores::all()` under three
// prefixes and two suffixes, what five real shells did with the script around a failing stub check, in a bare directory (A) and in a PHP
// project on a CI (B), and what trellis read; `Fixtures/README.md` has the columns and how to regenerate. A verdict is 1 when the check
// ran and the script fails with it. An environment cell is 1 the check ran and the script failed, 0 it ran and the script passed, 2 it
// did not run and the script failed, 3 it did not run and the script passed. A shape read as wired is a false wired when it passes
// where the check ran, or when the check ran in neither environment and the script passed in one (a guard that lets the check run in
// one environment only is no defect). Neither the product nor this test runs a shell. The counts of wired shapes are pinned by hand:
// no tool writes this file, so that a regression cannot be refreshed away (`build.php refresh` prints every reading that changed).

/** The shapes of the fixture: every core with three prefixes and two suffixes. */
const ORACLE_SHAPES = 19740;
/** The shapes whose verdict did not settle in five runs, and so are not in the fixture. */
const ORACLE_DROPPED = 0;
/** The shapes trellis reads as structurally wired, for GitHub's default shell, `shell: bash`, a Travis item and `shell: sh`: each is a script the shell fails on. */
const ORACLE_WIRED = ['github' => 3598, 'bash' => 3749, 'travis' => 2097, 'sh' => 1894];
/** The readings of the fixture, in the order of their columns. */
const ORACLE_PROVIDERS = ['github', 'bash', 'travis', 'sh'];
/** The shells (columns of environments A and B) of each reading: `sh` is read for dash and for ash, and must hold for both. */
const ORACLE_SHELLS = ['github' => [0], 'bash' => [1], 'travis' => [2], 'sh' => [3, 4]];
/** The shapes read through `Inspect::inspectSafeguards` (the real path): every fourth one, each under one provider in turn. */
const ORACLE_INSPECT_EVERY = 4;

/** @return array{columns: list<string>, dropped: list<string>, shapes: list<array<int, mixed>>} the fixture */
function oracleFixture(): array
{
    static $fixture = null;

    return $fixture ??= json_decode((string) file_get_contents(__DIR__ . '/Fixtures/bash-oracle/oracle.json'), true);
}

/** @return list<array<int, mixed>> script, whether each of the five shells fails on it, whether trellis read it as wired (four readings), then A and B for each shell */
function oracleShapes(): array
{
    return oracleFixture()['shapes'];
}

function oracleLine(string $script): string
{
    return str_replace("\n", ' ⏎ ', $script);
}

/**
 * What a shape did in the shell: 'passes' (the check ran in an environment and the script passed), 'unreachable' (the check ran in neither environment and the
 * script passed in one), or ''.
 *
 * @param array<int, mixed> $shape
 */
function oracleDefect(array $shape, int $shell): string
{
    [$a, $b] = [$shape[10 + 2 * $shell], $shape[11 + 2 * $shell]];
    if ($a === 0 || $b === 0) {
        return 'passes';
    }

    return $a >= 2 && $b >= 2 && ($a === 3 || $b === 3) ? 'unreachable' : '';
}

describe('the frozen bash oracle', function () {
    test('holds the shapes of every core, and every shape has a verdict from a real shell', function () {
        $dropped = oracleFixture()['dropped'];
        $shapes = oracleShapes();
        $withoutVerdict = [];
        foreach ($shapes as $shape) {
            foreach ([1, 2, 3, 4, 5] as $column) {
                if ($shape[$column] !== 0 && $shape[$column] !== 1) {
                    $withoutVerdict[] = oracleLine($shape[0]);
                }
            }
            foreach (range(10, 19) as $column) {
                in_array($shape[$column] ?? null, [0, 1, 2, 3], true) || $withoutVerdict[] = oracleLine($shape[0]);
            }
        }
        expect(count($shapes) + count($dropped))->toBe(count(OracleCores::all()) * 6)
            ->and(count($shapes))->toBe(ORACLE_SHAPES)
            ->and(count($dropped))->toBe(ORACLE_DROPPED)
            ->and($withoutVerdict)->toBe([])
            ->and(count(array_filter($shapes, static fn(array $shape): bool => $shape[1] === 1)))->toBeGreaterThan(1500)
            ->and(count(array_filter($shapes, static fn(array $shape): bool => $shape[1] === 0)))->toBeGreaterThan(1500);
    });

    test('no shape of the oracle has a background job nobody waits for or a process substitution, whose verdict races', function () {
        $racy = array_values(array_filter(array_map(static fn(array $shape): string => $shape[0], oracleShapes()), static fn(string $script): bool => preg_match('~<\(|>\(~', $script) === 1 || (preg_match('~(?<![&>|<])&(?![&>])~', $script) === 1 && !str_contains($script, 'wait'))));
        expect($racy)->toBe([]);
    });

    foreach (ORACLE_PROVIDERS as $k => $provider) {
        test("{$provider}: no script that passes in a real shell with the failing check, or never runs it in either environment, is read as structurally wired, and the shapes read as wired are the pinned number", function () use ($k, $provider) {
            $passes = [];
            $unreachable = [];
            $wired = 0;
            foreach (oracleShapes() as $shape) {
                if (OracleSteps::wired($provider, $shape[0])) {
                    $wired++;
                    foreach (ORACLE_SHELLS[$provider] as $shell) {
                        $defect = oracleDefect($shape, $shell);
                        $defect === 'passes' && $passes[] = $shell . ': ' . oracleLine($shape[0]);
                        $defect === 'unreachable' && $unreachable[] = $shell . ': ' . oracleLine($shape[0]);
                    }
                }
            }
            expect($passes)->toBe([])
                ->and($unreachable)->toBe([])
                ->and($wired)->toBe(ORACLE_WIRED[$provider]);
        });
    }

    test('the real path, inspectSafeguards, reads no shape the shell does not fail on as wired, and is the reading of the faster one', function () {
        $repos = [];
        $differing = [];
        $falseWired = [];
        $read = 0;
        try {
            foreach (oracleShapes() as $i => $shape) {
                if ($i % ORACLE_INSPECT_EVERY !== 0) {
                    continue;
                }
                $k = intdiv($i, ORACLE_INSPECT_EVERY) % count(ORACLE_PROVIDERS);
                $provider = ORACLE_PROVIDERS[$k];
                $repos[$provider] ??= TempDir::create('trellis-oracle-');
                $wired = OracleSteps::levelIn($repos[$provider], $provider, $shape[0]) === 'structurally-wired';
                $read++;
                $wired === OracleSteps::wired($provider, $shape[0]) || $differing[] = $provider . ': ' . oracleLine($shape[0]);
                if ($wired) {
                    foreach (ORACLE_SHELLS[$provider] as $shell) {
                        oracleDefect($shape, $shell) === '' || $falseWired[] = $provider . ': ' . oracleLine($shape[0]);
                    }
                }
            }
        } finally {
            array_map(TempDir::remove(...), $repos);
        }
        expect($read)->toBeGreaterThan(1499)
            ->and($falseWired)->toBe([])
            ->and($differing)->toBe([]);
    });
});
