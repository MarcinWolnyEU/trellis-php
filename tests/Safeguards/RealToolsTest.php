<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiEnvironment;
use Trellis\Safeguards\ShellModes;
use Trellis\Tests\Safeguards\Support\OracleSteps;

// No upstream test: the readings against what the real tools were seen to do, frozen in `Fixtures/real-tools/` (`Fixtures/README.md` has the
// columns): the words of a `shell:` line in bash, dash and busybox ash (`shell-templates.tsv`), and the script runners (`runner-tools.tsv`).

/** @return list<list<string>> the rows of a table of `Fixtures/real-tools/`, each as its columns */
function realToolRows(string $table): array
{
    return array_map(static fn(string $line): array => explode("\t", $line), file(__DIR__ . "/Fixtures/real-tools/{$table}.tsv", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
}

describe('the verified forms of a shell line, against the shells themselves (Fixtures/real-tools/shell-templates.tsv)', function () {
    $rows = realToolRows('shell-templates');

    test('a line that is read as a shell under errexit is one on which bash, dash and busybox ash stop at a failed command and run the script', function () use ($rows) {
        $gating = [];
        foreach ($rows as [$shell, $words, $variable, $onFailure, $onSuccess]) {
            if ($variable === '-') {
                $gating[$shell === 'bash' ? 'bash' : 'sh'][$words][] = $onFailure === 'stops' && $onSuccess === 'ran';
            }
        }
        expect(count($gating['bash']))->toBeGreaterThan(40)->and(count($gating['sh']))->toBeGreaterThan(40);
        $credited = 0;
        foreach ($gating as $name => $lines) {
            foreach ($lines as $words => $cells) {
                $modes = ShellModes::of("{$name} {$words}", true)[0];
                if (($modes & (CiCommands::UNVERIFIED | CiCommands::NO_ERREXIT)) === 0) {
                    $credited++;
                    expect($cells)->not->toContain(false, "{$name} {$words}");
                }
            }
        }
        // (the assertion also holds when no line is read as verified: the number of lines that are is pinned)
        expect($credited)->toBe(25);
    });

    test('a variable that takes the errexit or the script away in a shell is one the reading does not credit', function () use ($rows) {
        $seen = 0;
        foreach ($rows as [$shell, $words, $variable, $onFailure, $onSuccess]) {
            if ($variable !== '-' && !($onFailure === 'stops' && $onSuccess === 'ran')) {
                $seen++;
                expect(CiEnvironment::modes([explode('=', $variable)[0] => 'x']))->toBe(CiCommands::UNVERIFIED, "{$shell} {$variable}");
            }
        }
        expect($seen)->toBeGreaterThan(2);
    });
});

describe('the script runners, against the real tools (Fixtures/real-tools/runner-tools.tsv)', function () {
    $rows = realToolRows('runner-tools');
    // the one form that is read as wired and passes without the check in the real tool: a `--filter` that matches no package (an open item: a named repository needs `--filter`)
    $known = ['pnpm --filter=nosuch exec vendor/bin/phpstan analyse'];

    test('no command that is read as wired passes without the check, or with a failing check, in the real tool', function () use ($rows, $known) {
        $wired = [];
        foreach ($rows as [$tools, $command, $failing, $passing]) {
            if (OracleSteps::wired('github', $command)) {
                $wired[] = $command;
                $falseWired = str_starts_with($failing, '0:') || $passing === '0:N';
                expect($falseWired)->toBe(in_array($command, $known, true), "{$command} [{$failing} {$passing}]");
            }
        }
        // (a zero-false-wired assertion also passes when nothing is read as wired: the commands that are, are pinned)
        expect($wired)->toBe([
            'composer exec vendor/bin/phpstan analyse', 'composer exec -- vendor/bin/phpstan analyse', 'composer exec phpstan analyse', 'composer exec phpstan -- analyse', 'composer -n exec phpstan analyse',
            'composer --no-interaction --no-ansi -q exec phpstan analyse', 'composer --no-plugins -v exec phpstan analyse', 'composer --no-dev exec phpstan analyse', 'composer --timeout=0 exec phpstan analyse',
            'yarn exec vendor/bin/phpstan analyse', 'yarn --silent exec vendor/bin/phpstan analyse', 'pnpm vendor/bin/phpstan analyse', 'pnpm exec vendor/bin/phpstan analyse',
            'pnpm --silent exec vendor/bin/phpstan analyse', 'pnpm --filter=app exec ../../vendor/bin/phpstan analyse', 'pnpm --filter=nosuch exec vendor/bin/phpstan analyse', 'pnpm phpstan',
        ]);
    });
});
