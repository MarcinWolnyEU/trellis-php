<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\PwshGrammar;
use Trellis\Safeguards\Shell;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: a `shell: pwsh` step. `PwshGrammar` says which scripts are inside the grammar (the forms that are read, the allow-list of
// commands); the status model under it says what a script is credited for (code that never runs, the last statement of a line, a function
// that is only defined) and is held against real PowerShell by the frozen table `Fixtures/pwsh-oracle.json`.

describe('the forms that are read', function () {
    test('plain commands, the check alone, a status guard that fails and the end of the script are inside the grammar', function () {
        foreach ([
            ['vendor/bin/phpunit'], ['& vendor\bin\phpunit.bat'], ['.\vendor\bin\psalm'], ['Write-Host phpunit', 'php vendor/bin/phpunit'], ['php vendor/bin/phpunit', 'exit $LASTEXITCODE'],
            ['php vendor/bin/phpunit', 'if ($LASTEXITCODE -ne 0) { exit 1 }'], ['php vendor/bin/phpunit', '$code = $LASTEXITCODE', 'if ($code -ne 0) {', 'Write-Output "failed"', 'exit $code', '}'],
            ['php vendor/bin/phpunit', '$exitCode = $LASTEXITCODE', 'if ("x" -eq "true" -and $exitCode -ne 0) {', 'exit 0', '}', 'exit $exitCode'],
        ] as $lines) {
            expect(PwshGrammar::outside($lines))->toBeFalse(implode(' / ', $lines));
        }
    });

    test('an exit, return or throw elsewhere, a block, a pipe, a script block and a backtick credit nothing', function () {
        foreach ([
            ['exit 0', 'vendor/bin/phpunit'], ['vendor/bin/phpunit', 'exit 0'], ['vendor/bin/phpunit', 'exit $x'], ['return', 'vendor/bin/phpunit'], ["throw 'x'", 'vendor/bin/phpunit'],
            ['if ($true) { vendor/bin/phpunit }'], ['foreach ($i in @(1)) { vendor/bin/phpunit }'], ['& { vendor/bin/phpunit }'],
            ['vendor/bin/phpunit | Out-Null'], ['vendor/bin/phpunit; exit 0'], ['vendor/bin/phpunit `', '--x'], ['vendor/bin/phpunit && exit 0'], ['$ErrorActionPreference = "Continue"', 'vendor/bin/phpunit'],
            ['Invoke-Expression "exit 0"', 'vendor/bin/phpunit'], ['vendor/bin/phpunit', '$c = $LASTEXITCODE', 'if ($c -ne 0) {', 'exit 0', '}', 'exit $c'],
            ['vendor/bin/phpunit', 'if ($LASTEXITCODE -ne 0) { exit 0 }'],
        ] as $lines) {
            expect(PwshGrammar::outside($lines))->toBeTrue(implode(' / ', $lines));
        }
    });
});

describe('the allow-list of commands', function () {
    $outside = static fn(string $script): bool => PwshGrammar::outside(array_map('trim', explode("\n", $script)));

    foreach ([
        "sal phpstan Write-Host\nvendor/bin/phpstan analyse", "nal phpstan Write-Host\nvendor/bin/phpstan analyse", "Set-Alias phpstan Write-Host\nvendor/bin/phpstan analyse",
        "New-Alias phpstan Write-Host\nvendor/bin/phpstan analyse", "function phpstan { 0 }\nvendor/bin/phpstan analyse", "Set-Item function:phpstan { 0 }\nvendor/bin/phpstan analyse",
        "Remove-Item alias:ls\nvendor/bin/phpstan analyse", "sc x y\nvendor/bin/phpstan analyse", "Set-Variable x 1\nvendor/bin/phpstan analyse", "Import-Module x\nvendor/bin/phpstan analyse",
        "Invoke-Command { exit 0 }\nvendor/bin/phpstan analyse", "foo; sal phpstan Write-Host\nvendor/bin/phpstan analyse",
    ] as $k => $script) {
        test("leaves a script outside the grammar ({$k}): " . str_replace("\n", ' ⏎ ', $script), function () use ($outside, $script) {
            expect($outside($script))->toBeTrue();
        });
    }

    test('keeps the scripts of the commands it knows inside the grammar', function () use ($outside) {
        expect($outside("Write-Host start\nvendor/bin/phpstan analyse\nexit \$LASTEXITCODE"))->toBeFalse()
            ->and($outside("composer install\nphp vendor/bin/phpunit\nexit \$LASTEXITCODE"))->toBeFalse()
            ->and($outside("Get-ChildItem\ncomposer install\nvendor/bin/phpstan analyse"))->toBeFalse();
    });
});

describe('the status model under the grammar', function () {
    // the credit gate is lifted: what is credited is what the status model credits, which the grammar then narrows
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    describe('code that never runs', function () {
        test('exit, return and throw at the top level end the script', function () {
            $c = Steps::CHECK;
            expect(Steps::wiredInPwsh("exit 0\n{$c}"))->toBeFalse()
                ->and(Steps::wiredInPwsh("return\n{$c}"))->toBeFalse()
                ->and(Steps::wiredInPwsh("throw 'x'\n{$c}"))->toBeFalse()
                ->and(Steps::wiredInPwsh("{$c}"))->toBeTrue()
                ->and(Steps::wiredInPwsh("if (\$x) {\n  exit 0\n}\n{$c}"))->toBeFalse(); // an exit 0 in a block that no status guards credits nothing
        });

        test('the body of a loop over nothing and of a test that is false never runs; a block comment is not code', function () {
            $c = Steps::CHECK;
            expect(Steps::wiredInPwsh("foreach (\$i in @()) { {$c} }"))->toBeFalse()
                ->and(Steps::wiredInPwsh("if (\$false) { {$c} }"))->toBeFalse()
                ->and(Steps::wiredInPwsh("if (\$false) {\n  {$c}\n}\n{$c}"))->toBeTrue()
                ->and(Steps::wiredInPwsh("<#\n{$c}\n#>"))->toBeFalse()
                ->and(Steps::wiredInPwsh("<# the check #>\n{$c}"))->toBeTrue()
                ->and(Steps::wiredInPwsh("<#\nlines\n#>\n{$c}"))->toBeTrue()
                ->and(Steps::wiredInPwsh("Write-Output '<#'\n{$c}"))->toBeTrue();
        });
    });

    describe('only the last statement of a line decides', function () {
        test('credits a check that ends its line, and none that shares the line with an exit', function () {
            expect(Steps::wiredInPwsh(Steps::CHECK . '; exit 0'))->toBeFalse()
                ->and(Steps::wiredInPwsh('exit 0; ' . Steps::CHECK))->toBeFalse()
                ->and(Steps::wiredInPwsh('Write-Output a; ' . Steps::CHECK))->toBeTrue();
        });
    });

    describe('a function or a script block that is only defined does not gate', function () {
        $check = 'php vendor/bin/phpstan';
        $pwsh = CiCommands::LAST_ONLY | CiCommands::POWERSHELL;

        test('a function or script block that is only defined does not gate, one that is run in place does', function () use ($check, $pwsh) {
            $lost = [
                "function f {\n  {$check}\n  exit \$LASTEXITCODE\n}\nWrite-Output done",
                "function f { {$check}; exit \$LASTEXITCODE }\nWrite-Output done",
                "\$sb = {\n  {$check}\n  exit \$LASTEXITCODE\n}\nWrite-Output done",
                "\$sb = { {$check}; exit \$LASTEXITCODE }\nWrite-Output done",
            ];
            foreach ($lost as $script) {
                expect(Steps::gatesCheck($script, 'phpstan', $pwsh))->toBeFalse($script);
            }
            expect(Steps::gatesCheck("& {\n  {$check}\n  exit \$LASTEXITCODE\n}\nWrite-Output done", 'phpstan', $pwsh))->toBeTrue()
                ->and(Steps::gatesCheck(". {\n  {$check}\n  exit \$LASTEXITCODE\n}\nWrite-Output done", 'phpstan', $pwsh))->toBeTrue()
                ->and(Steps::gatesCheck("{$check}\nexit \$LASTEXITCODE\nWrite-Output done", 'phpstan', $pwsh))->toBeTrue()
                ->and(Steps::gatesCheck("{$check}\nif (\$?) { Write-Output ok }\nWrite-Output done", 'phpstan', $pwsh))->toBeFalse();
        });

        test('a function or a script block defined on one line does not gate when an exit follows it', function () use ($check, $pwsh) {
            expect(Steps::gatesCheck("function f { {$check} }\nexit \$LASTEXITCODE", 'phpstan', $pwsh))->toBeFalse()
                ->and(Steps::gatesCheck("\$sb = { {$check} }\nexit \$LASTEXITCODE", 'phpstan', $pwsh))->toBeFalse()
                ->and(Steps::gatesCheck("{$check}\nexit \$LASTEXITCODE", 'phpstan', $pwsh))->toBeTrue();
        });
    });

    describe('shapes the reading does not follow', function () {
        test('an exit, return or throw at any depth, a continued line and a pipe credit nothing', function () {
            $c = Steps::CHECK;
            $pwsh = static function (string $script): bool {
                $yaml = "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - shell: pwsh\n        run: |\n" . preg_replace('~^~m', '          ', $script) . "\n";
                foreach (CiConfigs::parseYamlFile('.github/workflows/ci.yml', 'GitHub Actions', $yaml, refuse: false)['entry']['commands'] as $step) {
                    if (in_array('typecheck', Shell::recognizeChecks($step['text']), true)) {
                        return true;
                    }
                }

                return false;
            };
            foreach (["if (\$true) { exit 0 }\n{$c}", "& { exit 0 }\n{$c}", "foreach (\$i in 1) { exit 0 }\n{$c}", "\$null = 1; exit 0\n{$c}", "{$c} | tee log", "{$c} `\n  --no-progress\necho done"] as $script) {
                expect($pwsh($script))->toBeFalse($script);
            }
            expect($pwsh("{$c}"))->toBeTrue()
                ->and($pwsh("{$c}\nexit \$LASTEXITCODE"))->toBeTrue();
        });
    });

    describe('the frozen pwsh table', function () {
        test('no script that real PowerShell does not fail on reads as wired, and the table is read as it was made', function () {
            $falseWired = [];
            $differing = [];
            $wired = 0;
            $table = json_decode((string) file_get_contents(__DIR__ . '/Fixtures/pwsh-oracle.json'), true)['shapes'];
            foreach ($table as [$script, $gates, $wasWired]) {
                $now = Steps::wiredInPwsh($script);
                $wired += (int) $now;
                $now && $gates === 0 && $falseWired[] = str_replace("\n", ' ⏎ ', $script);
                (int) $now === $wasWired || $differing[] = str_replace("\n", ' ⏎ ', $script);
            }
            expect(count($table))->toBe(30)
                ->and($falseWired)->toBe([])
                ->and($differing)->toBe([])
                ->and($wired)->toBe(10); // of the 15 that gate: the other five are not credited (false negatives, see Fixtures/README.md)
        });
    });
});
