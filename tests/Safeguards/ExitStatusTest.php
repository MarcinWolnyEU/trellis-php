<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ExitStatus;
use Trellis\Safeguards\ShellMarks;
use Trellis\Safeguards\ShellSegments;
use Trellis\Safeguards\StatusTests;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: where the status of a check goes when the script says so itself (`ExitStatus`): an explicit exit and the frame it
// ends, a status passed on to an exit right after or through a capture, a `PIPESTATUS` position, and the writes after a capture.
// Every describe but the last lifts the credit gate and reads the status model alone; the last one reads with the gate on, so it
// pins the whole reading.

/** The level of `typecheck-script` of a repository that holds a composer script for PHPStan and one CI file. */
function exitStatusLevel(string $ciFile, string $content): string
{
    return Levels::of(['composer.json' => F::manifest(['stan' => 'phpstan analyse']), $ciFile => $content]);
}

// each test starts with the YAML budget of the process unspent
beforeEach(fn() => ConfigText::resetBudget());

describe('an exit that ends the script with a status', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a status from 1 to 255, plain or quoted, fails the script; 256 does not, and the first exit of a group is the one that runs', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || exit 255"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || exit \"1\""))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || { exit \"2\"; }"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || exit 256"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || exit 256\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || { exit 0; exit 1; }"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || { exit 1; exit 0; }"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || exit 0"))->toBeFalse();
    });

    test('a bare `exit` or `exit $?` is the status of the check only as the first command of the group', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || { exit; }"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || { exit \$?; }"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || { echo bad; exit \$?; }"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || { echo bad; exit; }"))->toBeFalse();
    });
});

describe('an exit ends the frame it is in, not the script', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $travis = CiCommands::NO_PIPEFAIL | CiCommands::NO_ERREXIT;

    test('an exit in a subshell, in a function or in a pipeline element does not end the script: the check does not gate', function () use ($travis) {
        $cases = [
            'github: ( check || exit 1 ) after set +e' => ["set +e\n( vendor/bin/phpstan analyse || exit 1 )\necho done", CiCommands::NO_PIPEFAIL],
            'github: ( check; exit $? ) after set +e' => ["set +e\n( vendor/bin/phpstan analyse; exit \$? )\necho done", CiCommands::NO_PIPEFAIL],
            'travis: (cd src && check || exit 1) then echo' => ["(cd src && vendor/bin/phpstan analyse || exit 1)\necho done", $travis],
            'a function that is never called' => ["f() { vendor/bin/phpstan analyse || exit 1; }\necho done", $travis],
            'a function, several lines' => ["f() {\n  vendor/bin/phpstan analyse || exit 1\n}\necho done", $travis],
            'a function, the brace on the next line' => ["function f\n{\n  vendor/bin/phpstan analyse || exit 1\n}\necho done", $travis],
            'a function, the keyword form' => ["function f { vendor/bin/phpstan analyse || exit 1; }\necho done", $travis],
            'a group in a pipeline element' => ["echo a | { vendor/bin/phpstan analyse || exit 1; }\necho done", $travis],
            'a subshell with an exit right after, several lines' => ["set +e\n(\n  vendor/bin/phpstan analyse\n  exit \$?\n)\necho done", CiCommands::NO_PIPEFAIL],
            'a subshell captured inside: rc=$? in it' => ["set +e\n( vendor/bin/phpstan analyse; rc=\$?; exit \$rc )\necho done", CiCommands::NO_PIPEFAIL],
        ];
        foreach ($cases as $label => [$script, $modes]) {
            expect(Steps::gates($script, $modes))->toBeFalse($label);
        }
    });

    test('a subshell that is the last command, a { …; } group and a top-level exit gate', function () use ($travis) {
        $cases = [
            'the subshell is the last command (travis)' => ["echo a\n(cd src && vendor/bin/phpstan analyse || exit 1)", $travis],
            'the subshell is the last command (set +e)' => ["set +e\necho a\n( vendor/bin/phpstan analyse || exit 1 )", CiCommands::NO_PIPEFAIL],
            'a group' => ["{ vendor/bin/phpstan analyse || exit 1; }\necho done", $travis],
            'a group, several lines' => ["{\n  vendor/bin/phpstan analyse || exit 1\n}\necho done", $travis],
            'a group after set +e' => ["set +e\n{ vendor/bin/phpstan analyse || exit 1; }\necho done", CiCommands::NO_PIPEFAIL],
            'a top-level || exit 1' => ["vendor/bin/phpstan analyse || exit 1\necho done", $travis],
            'a top-level || exit 1 after set +e' => ["set +e\nvendor/bin/phpstan analyse || exit 1\necho done", CiCommands::NO_PIPEFAIL],
            'errexit on: the subshell fails the script itself' => ["( vendor/bin/phpstan analyse )\necho done", CiCommands::NO_PIPEFAIL],
        ];
        foreach ($cases as $label => [$script, $modes]) {
            expect(Steps::gates($script, $modes))->toBeTrue($label);
        }
    });

    test('only an exit directly in the group on the right of || ends the script', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check} || { echo bad; exit 1; }\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || { echo bad; ( exit 1 ); }\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{$check} || { echo bad; ( exit 1 ); }\necho done"))->toBeFalse();
    });

    test('an exit in a { } group that is the last member of its list ends the script; in a group something follows in the list, or in a subshell, it is not followed', function () {
        $check = Steps::CHECK;
        // a group that is a member of a list and has a check before its last statement is not followed, whatever it exits with
        expect(Steps::gatesCheck("{ {$check} || exit 1; } && echo ok\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("true && { {$check} || exit 1; }\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{ {$check} || exit 1; } || true\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("( {$check} || exit 1 ) && echo ok\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("( {$check} || exit 1 ) | tee log\necho done"))->toBeFalse();
    });

    test('an exit in a subshell does not reach a capture either', function () {
        expect(Steps::gates("set +e\nvendor/bin/phpstan analyse\nrc=\$?\n( exit \$rc )\necho done", CiCommands::NO_PIPEFAIL))->toBeFalse()
            ->and(Steps::gates("set +e\nvendor/bin/phpstan analyse\nrc=\$?\n{ exit \$rc; }\necho done", CiCommands::NO_PIPEFAIL))->toBeTrue()
            ->and(Steps::gates("set +e\nvendor/bin/phpstan analyse\nrc=\$?\nf() { exit \$rc; }\necho done", CiCommands::NO_PIPEFAIL))->toBeFalse();
    });

    test('a { … } group that is a stage of a pipeline runs in a subshell: its exit does not end the script, so the check does not gate through it', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{ {$c} || exit 1; } | tee log"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || { echo bad; exit 1; } | tee log"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || { echo bad; exit 1; } | tee log\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{ {$c} || exit 1; } &\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || exit 1 | tee log"))->toBeFalse();
    });

    test('the same group on its own is the shell: its exit ends the script', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || { echo bad; exit 1; }\necho done"))->toBeTrue()
            ->and(Steps::wiredIn("{ {$c} || exit 1; }\necho done"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || { echo bad; exit 1; }\necho done", 'travis'))->toBeTrue();
    });

    test('through the whole inspection, an exit in a subshell reads configured; in a { } group, or in a subshell that is the last command, structurally-wired', function () {
        expect(exitStatusLevel('.github/workflows/ci.yml', Steps::workflow("set +e\n( vendor/bin/phpstan analyse || exit 1 )\necho done")))->toBe('configured')
            ->and(exitStatusLevel('.github/workflows/ci.yml', Steps::workflow("set +e\n{ vendor/bin/phpstan analyse || exit 1; }\necho done")))->toBe('structurally-wired')
            ->and(exitStatusLevel('.travis.yml', "script:\n  - |\n    (cd src && vendor/bin/phpstan analyse || exit 1)\n    echo done\n"))->toBe('configured')
            ->and(exitStatusLevel('.travis.yml', "script:\n  - |\n    echo done\n    (cd src && vendor/bin/phpstan analyse || exit 1)\n"))->toBe('structurally-wired');
    });
});

describe('a check whose status the script passes on to an exit gates', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $none = 0;
    $pipefailOff = CiCommands::NO_PIPEFAIL;
    $lastOnly = CiCommands::LAST_ONLY | CiCommands::POWERSHELL;

    test('accepted: a tail, an exit right after, a test right after, a capture that reaches an exit', function () use ($none) {
        $accepted = [
            'or exit N' => "set +e\nphpunit || exit 1\necho x",
            'or exit' => "set +e\nphpunit || exit\necho x",
            'or exit $?' => "set +e\nphpunit || exit \$?\necho x",
            'and-or list' => "set +e\ncd app && phpunit || exit 3\necho x",
            'exit right after' => "set +e\nphpunit\nexit \$?",
            'bare exit' => "set +e\nphpunit\nexit",
            'if $? -ne 0' => "set +e\nphpunit\nif [ \$? -ne 0 ]; then exit 1; fi\necho x",
            'if, several lines' => "set +e\nphpunit\nif [[ \$? != 0 ]]; then\n  echo failed\n  exit 2\nfi\necho x",
            'test || exit' => "set +e\nphpunit\n[ \$? -eq 0 ] || exit 1\necho x",
            'capture, test, exit' => "set +e\nphpunit\nrc=\$?\n[ \"\$rc\" -eq 0 ] || exit 1\necho x",
            'capture, if, exit $rc' => "set +e\nphpunit\nrc=\$?\nif [ \$rc -gt 0 ]; then exit \$rc; fi\necho x",
            'capture on the same line' => "set +e\nphpunit; rc=\$?\necho x\nexit \$rc",
            'capture, then exit later' => "set +e\nphpunit\nrc=\$?\necho x\nexit \"\$rc\"",
        ];
        foreach ($accepted as $label => $script) {
            expect(Steps::gates($script, $none, 'phpunit'))->toBeTrue($label);
        }
    });

    test('masked: a capture that is not right after, assigned again, conditional, of another command, or an exit 0', function () use ($none) {
        $masked = [
            'capture is not the next statement' => "set +e\nphpunit\necho hi\nrc=\$?\nexit \$rc",
            'assigned again' => "set +e\nphpunit\nrc=\$?\nrc=0\nexit \$rc",
            'exit under another test' => "set +e\nphpunit\nrc=\$?\nif [ -n \"\$X\" ]; then exit \$rc; fi\necho x",
            'exit 0' => "set +e\nphpunit\nrc=\$?\nexit 0",
            'another command is captured' => "set +e\nphpunit\nphpcs\nrc=\$?\nexit \$rc",
            'an unguarded exit 0 comes first' => "set +e\nphpunit\nrc=\$?\nexit 0\nexit \$rc",
            'capture in a conditional' => "set +e\nphpunit && rc=\$?\nexit \$rc",
            '|| exit 0' => "set +e\nphpunit || exit 0\necho x",
            '&& exit' => "set +e\nphpunit\n[ \$? -eq 0 ] && exit 0\necho x",
            'exit $? in the then is the test' => "set +e\nphpunit\nif [ \$? -ne 0 ]; then exit \$?; fi\necho x",
            'local rc=$? is the status of local' => "set +e\nphpunit\nlocal rc=\$?\nexit \$rc",
            'a read does not reassign but this does' => "set +e\nphpunit\nrc=\$?\nread rc\nexit \$rc",
            'the variable of another capture' => "set +e\nphpunit\nrc=\$?\nother=0\nexit \$other",
            'a test after an echo' => "set +e\nphpunit\necho x\n[ \$? -eq 0 ] || exit 1\necho y",
            'exit in the background' => "set +e\nphpunit\nexit \$? &\necho y",
            'two commands on one line' => "set +e\nphpunit; phpcs\nexit \$?\necho y",
        ];
        foreach ($masked as $label => $script) {
            expect(Steps::gates($script, $none, 'phpunit'))->toBeFalse($label);
        }
    });

    test('check || rc=$? passes the status on only when a later exit reads it', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("set +e\n{$check} || rc=\$?\necho x\nexit \$rc"))->toBeTrue()
            ->and(Steps::gatesCheck("set +e\n{$check} || rc=\$?\necho x\nexit 0"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || rc=\$?\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{$check} || rc=\$?\nrc=0\nexit \$rc"))->toBeFalse();
    });

    test('a test of -n on the captured status exits on a failure, not on a pass', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("set +e\n{$check} || rc=\$?\nif [ -n \"\$rc\" ]; then exit \$rc; fi\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("set +e\n{$check} || rc=\$?\n[ -n \"\$rc\" ] || exit 1\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{$check}\nrc=\$?\n[ -n \"\$rc\" ] && exit \$rc\necho done"))->toBeFalse();
    });

    test('PowerShell: $LASTEXITCODE right after, in a test, or captured; $? and cmd are not read', function () {
        $pwsh = CiCommands::LAST_ONLY | CiCommands::POWERSHELL;
        $accepted = [
            "php vendor/bin/phpunit\nexit \$LASTEXITCODE\nWrite-Output x",
            "php vendor/bin/phpunit\nif (\$LASTEXITCODE -ne 0) { exit 1 }\nWrite-Output x",
            "php vendor/bin/phpunit\nif (\$LASTEXITCODE -ne 0) { exit \$LASTEXITCODE }\nWrite-Output x",
            "php vendor/bin/phpunit\nif (\$LASTEXITCODE -ne 0) {\n  Write-Output failed\n  exit 2\n}\nWrite-Output x",
            "php vendor/bin/phpunit\n\$c = \$LASTEXITCODE\nWrite-Output x\nexit \$c",
        ];
        $masked = [
            "php vendor/bin/phpunit\n\$c = \$?\nexit \$c",
            "php vendor/bin/phpunit\nWrite-Output x\nexit \$LASTEXITCODE",
            "php vendor/bin/phpunit\nexit 0\nWrite-Output x",
            "php vendor/bin/phpunit\n\$c = \$LASTEXITCODE\n\$c = 0\nexit \$c",
            "php vendor/bin/phpunit\nexit\nWrite-Output x",
        ];
        foreach ($accepted as $k => $script) {
            expect(Steps::gates($script, $pwsh, 'vendor/bin/phpunit'))->toBeTrue("accepted {$k}");
        }
        foreach ($masked as $k => $script) {
            expect(Steps::gates($script, $pwsh, 'vendor/bin/phpunit'))->toBeFalse("masked {$k}");
        }
        expect(Steps::gates("php vendor/bin/phpunit\nexit /b %ERRORLEVEL%\necho x", CiCommands::LAST_ONLY, 'vendor/bin/phpunit'))->toBeFalse()
            ->and(Steps::gates("php vendor/bin/phpunit || exit 1\necho x", CiCommands::LAST_ONLY, 'vendor/bin/phpunit'))->toBeFalse();
    });

    test('ExitStatus::propagated names the logical commands and the pipe position', function () {
        $found = ExitStatus::propagated(['set +e', 'a | b', 'rc=${PIPESTATUS[1]}', 'c', 'd || exit 2', 'exit $rc'], false);
        expect($found)->toBe([1 => ['only' => 1], 4 => ['only' => null]]);
    });

    test('the three real scripts of the corpus gate: woocommerce, Yoast, and EasyAdminBundle in bash and in PowerShell', function () use ($pipefailOff, $lastOnly) {
        $woocommerce = "set +e  # Don't exit immediately on error\nset -o pipefail  # But do capture pipeline exit codes\n# comment\npnpm --filter='@woocommerce/plugin-woocommerce' phpstan 2>&1 \\\n    | sed -u 's|^::error file=|::error file=plugins/woocommerce/|' \\\n    | tee /tmp/phpstan-output.txt\nPHPSTAN_EXIT=\${PIPESTATUS[0]}\nif [[ \$PHPSTAN_EXIT -ne 0 ]]; then\n    if grep -q \"was not matched\" /tmp/phpstan-output.txt; then\n        echo \"baseline\"\n    fi\n    exit \$PHPSTAN_EXIT\nfi";
        $yoast = "set +e\ncomposer check-cs-thresholds\nexitcode=\"\$?\"\necho \"EXITCODE=\$exitcode\" >> \"\$GITHUB_OUTPUT\"\nexit \"\$exitcode\"";
        $easyBash = "set +e\nmake tests ARGS=\"x\"\nexit_code=\$?\n\nif [ \"a\" = \"true\" ] && [ \$exit_code -ne 0 ]; then\n    echo \"::warning::allowed\"\n    exit 0\nfi\n\nexit \$exit_code";
        $easyPwsh = "\$cacheDir = php -r \"echo sys_get_temp_dir();\"\n\$cacheDir = Join-Path \$cacheDir \"x\"\nif (Test-Path \$cacheDir) { Remove-Item -Recurse -Force \$cacheDir }\nphp vendor/bin/phpunit\n\$exitCode = \$LASTEXITCODE\n\nif (\"a\" -eq \"true\" -and \$exitCode -ne 0) {\n    Write-Output \"::warning::allowed\"\n    exit 0\n}\n\nexit \$exitCode";
        expect(Steps::gates($woocommerce, $pipefailOff, 'phpstan'))->toBeTrue()
            ->and(Steps::gates($yoast, $pipefailOff, 'check-cs-thresholds'))->toBeTrue()
            ->and(Steps::gates($easyBash, $pipefailOff, 'make tests'))->toBeTrue()
            ->and(Steps::gates($easyPwsh, $lastOnly, 'vendor/bin/phpunit'))->toBeTrue();
    });

    test('the woocommerce script, end to end: typecheck-script and ci-pipeline are structurally wired', function () {
        $script = "set +e\nset -o pipefail\nvendor/bin/phpstan analyse 2>&1 | sed -u 's|a|b|' | tee /tmp/o.txt\nPHPSTAN_EXIT=\${PIPESTATUS[0]}\nif [[ \$PHPSTAN_EXIT -ne 0 ]]; then\n  exit \$PHPSTAN_EXIT\nfi";
        $files = ['composer.json' => F::manifest(['phpstan' => 'phpstan analyse']), '.github/workflows/phpstan.yml' => Steps::workflow($script)];
        expect(Levels::of($files))->toBe('structurally-wired')
            ->and(Levels::of($files, 'ci-pipeline'))->toBe('structurally-wired');
    });
});

describe('a PIPESTATUS position is read directly', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $pipefailOff = CiCommands::NO_PIPEFAIL;

    test('PIPESTATUS[n] captured, or exited with, gates without pipefail', function () use ($pipefailOff) {
        expect(Steps::gates("set +e\nvendor/bin/phpstan analyse | tee log\nrc=\${PIPESTATUS[0]}\nexit \$rc", $pipefailOff))->toBeTrue()
            ->and(Steps::gates("set +e\nvendor/bin/phpstan analyse | tee log\nexit \${PIPESTATUS[0]}", $pipefailOff))->toBeTrue()
            ->and(Steps::gates("set +e\nvendor/bin/phpstan analyse | tee log\nexit \"\${PIPESTATUS[0]}\"\necho x", $pipefailOff))->toBeTrue()
            ->and(Steps::gates("set +e\ncat x | vendor/bin/phpstan analyse\nexit \${PIPESTATUS[1]}", $pipefailOff))->toBeTrue()
            ->and(Steps::gates("set +e\nvendor/bin/phpstan analyse | tee log\nexit \${PIPESTATUS[1]}\necho x", $pipefailOff))->toBeFalse()
            ->and(Steps::gates("set +e\ncat x | vendor/bin/phpstan analyse\nexit \${PIPESTATUS[0]}\necho x", $pipefailOff))->toBeFalse()
            ->and(Steps::gates("set +e\nvendor/bin/phpstan analyse | tee log\nrc=\$?\nexit \$rc", $pipefailOff))->toBeFalse();
        $marks = array_column(CiCommands::logical("set +e\nvendor/bin/phpstan analyse | tee log\nexit \${PIPESTATUS[0]}", null, $pipefailOff), 'text');
        expect($marks[1])->toBe('vendor/bin/phpstan analyse | tee log' . ShellSegments::NO_PIPEFAIL . ShellMarks::only(0));
    });

    test('a PIPESTATUS capture counts for the position it names, and only that', function () use ($pipefailOff) {
        expect(Steps::gates("set +e\nset -o pipefail\nphpunit | tee log\nrc=\${PIPESTATUS[0]}\nexit \$rc", $pipefailOff, 'phpunit'))->toBeTrue()
            ->and(Steps::gates("set +e\nset -o pipefail\nphpunit | tee log\nrc=\${PIPESTATUS[1]}\nexit \$rc", $pipefailOff, 'phpunit'))->toBeFalse()
            ->and(Steps::gates("set +e\nset -o pipefail\ncat x | phpunit\nrc=\${PIPESTATUS[0]}\nexit \$rc", $pipefailOff, 'phpunit'))->toBeFalse()
            ->and(Steps::gates("set +e\nset -o pipefail\ncat x | phpunit\nrc=\${PIPESTATUS[1]}\nexit \$rc", $pipefailOff, 'phpunit'))->toBeTrue()
            ->and(Steps::gates("set +e\nphpunit\nrc=\${PIPESTATUS[3]}\nexit \$rc", 0, 'phpunit'))->toBeFalse();
        $marks = array_column(CiCommands::logical("set +e\nset -o pipefail\nphpunit | tee log\nrc=\${PIPESTATUS[0]}\nexit \$rc", null, $pipefailOff), 'text');
        expect($marks[2])->toBe('phpunit | tee log' . ShellMarks::only(0));
    });

    test('a captured PIPESTATUS position reads structurally-wired through the whole inspection, in GitHub\'s default shell and in a Travis item', function () {
        expect(exitStatusLevel('.github/workflows/ci.yml', Steps::workflow("set +e\nvendor/bin/phpstan analyse | tee log\nrc=\${PIPESTATUS[0]}\nexit \$rc")))->toBe('structurally-wired')
            ->and(exitStatusLevel('.travis.yml', "script:\n  - |\n    set +e\n    vendor/bin/phpstan analyse | tee log\n    rc=\${PIPESTATUS[0]}\n    exit \$rc\n"))->toBe('structurally-wired');
    });
});

describe('the status model: a captured status is not trusted past a write the analysis does not read', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('after set +e, a substitution, an arithmetic expression, a guarded assignment, a loop variable or a declare that may change the captured status ends the propagation; a read of it does not', function () {
        $c = Steps::CHECK;
        $kept = ["set +e\n{$c} || rc=\$?\necho x\nexit \$rc", "set +e\n{$c} || rc=\$?\na=\$rc\nexit \$rc", "set +e\n{$c} || rc=\$?\necho rc=0\nexit \$rc"];
        $lost = ['rc=$(echo 0)', '(( rc = 0 ))', '[ -f nonexistent ] || rc=0', 'for rc in 0; do :; done', 'rc=0', 'declare rc=0'];
        foreach ($kept as $script) {
            expect(Steps::wiredIn($script))->toBeTrue($script);
        }
        foreach ($lost as $write) {
            expect(Steps::wiredIn("set +e\n{$c} || rc=\$?\n{$write}\nexit \$rc"))->toBeFalse($write);
        }
    });

    test('StatusTests::writes names every command that may write the status variable, and a step with one between the capture and the exit does not gate', function () {
        foreach (['(( rc *= 0 ))', '(( rc-- ))', '(( rc &= 0 ))', 'echo $((rc=0))', ': $((rc=0))', 'let rc*=0', 'let "rc = 0"', 'read -r rc <<< 0', 'printf -v rc 0', 'declare rc=0', 'unset rc', 'typeset rc=0', 'mapfile -t rc <<< 0', 'readonly rc=0', 'source /dev/null', 'read rc'] as $text) {
            expect(StatusTests::writes($text))->toBeTrue($text);
        }
        foreach (['echo rc', '[ $rc -eq 0 ]', 'echo "$rc"', 'true', 'printf %s "$rc"'] as $text) {
            expect(StatusTests::writes($text))->toBeFalse($text);
        }
        $c = Steps::CHECK;
        foreach (['(( rc *= 0 ))', 'echo $((rc=0))', ': $((rc=0))', 'let rc=0', 'read rc <<< 0', 'printf -v rc 0', 'declare rc=0', 'unset rc'] as $write) {
            expect(Steps::wiredIn("{$c} || rc=\$?\n{$write}\nexit \$rc"))->toBeFalse($write);
        }
        expect(Steps::wiredIn("setrc() { rc=0; }\n{$c} || rc=\$?\nsetrc\nexit \$rc"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || rc=\$?\necho x\nexit \$rc"))->toBeTrue();
    });
});

describe('the whole reading: a captured status the script writes again is not credited', function () {
    test('masks a kind when a reset of the captured variable comes after the capture, even if another copy is guarded', function () {
        $guard = '[ -f artisan ] && %C';
        expect(Steps::wiredInShells("$guard\nset +e\n%C\nret=$?\nret=0\nexit \$ret")[0])->toBeFalse()
            ->and(Steps::wiredInShells("$guard\nset +e\nset -o pipefail\n%C | tee log\nret=$?\nret=0\nexit \$ret")[0])->toBeFalse()
            ->and(Steps::wiredInShells("$guard\nset +e\nset -o pipefail\n%C | tee log\nret=$?\nexit \$ret")[0])->toBeTrue()
            ->and(Steps::wiredInShells("ret=0\n%C || ret=$?\nexit \$ret")[0])->toBeTrue();
    });
});
