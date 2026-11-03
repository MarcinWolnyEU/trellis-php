<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellMarks;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\OracleSteps as O;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the credit grammar (`CreditGrammar`), one more gate in front of the status model. A check is credited only when the
// model credits it AND the whole script parses in a small set of shapes that were run in real bash. Nothing here runs a shell: the
// frozen oracle (BashOracleTest) pins the verdicts, this file pins what the grammar reads.

/**
 * What the grammar says about a script, read as GitHub's default shell reads it unless told otherwise.
 *
 * @return array{all: bool, lines: array<int, true>, why: string}
 */
function grammarVerdict(string $script, bool $errexit = true, bool $pipefail = false): array
{
    $texts = array_map(static fn(array $c): string => ShellMarks::plain($c['text']), CiCommands::logical($script, null, 0));

    return CreditGrammar::judge($texts, ['noPipefail' => !$pipefail, 'noErrexit' => !$errexit, 'lastOnly' => false, 'powershell' => false, 'unknownShell' => false, 'posix' => false, 'expression' => false, 'cwd' => 0, 'names' => []]);
}

describe('the productions of the credit grammar', function () {
    // each row: the script, then whether it is wired in GitHub's `bash -e`, `shell: bash` (`-eo pipefail`) and a Travis item (no `-e`, only the last statement counts)
    $credited = [
        ['%C', [true, true, true]],
        ['%C > log 2>&1', [true, true, true]],
        ['env FOO=1 %C', [true, true, true]],
        ['time %C', [true, true, true]],
        ['%C --x=$(echo 1)', [true, true, true]],
        ['%C || exit 1', [true, true, true]],
        ['%C || exit 255', [true, true, true]],
        ['%C || false', [true, true, true]],
        ['%C || { echo failed; exit 1; }', [true, true, true]],
        ['%C | tee log', [false, true, false]],
        ['%C | tee log || exit 1', [false, true, false]],
        ["set -o pipefail\n%C | tee log\necho done", [true, true, false]],
        ['%C | cs2pr', [true, true, true]],
        ['echo x | %C', [true, true, true]],
        ["cd src && %C\necho done", [true, true, false]],
        ["[ -f composer.json ] && %C\necho done", [true, true, false]],
        ["[ -n \"\$SKIP\" ] && %C\necho done", [true, true, false]],
        ['true && %C', [true, true, true]],
        ['%C && %C --other', [true, true, true]],
        ["if [ -f composer.json ]; then %C; fi\necho done", [true, true, false]],
        ["if [ -f composer.json ]; then\n  %C\nelif [ -d src ]; then\n  %C --a\nelse\n  echo none\nfi\necho done", [true, true, false]],
        ["if [ \"\$DB\" = mysql ]; then %C --a; else %C; fi\necho done", [true, true, false]],
        ['%C || %C --other', [true, true, true]],
        ["%C || rc=\$?\nexit \$rc", [true, true, true]],
        ["export rc=0\n%C || rc=\$?\necho x\nexit \"\$rc\"", [true, true, true]],
        ["%C || rc=\$?\nif [ -n \"\$rc\" ]; then\n  echo failed\n  exit \$rc\nfi\necho done", [true, true, true]],
        ["set +e\nset -o pipefail\n%C | tee log\nrc=\${PIPESTATUS[0]}\nif [[ \$rc -ne 0 ]]; then\n  if grep -q x log; then\n    echo hi\n  fi\n  exit \$rc\nfi\necho done", [true, true, true]],
        ["%C\nexit 0", [true, true, false]],
        ["export PATH=\$PATH:bin\n%C", [true, true, true]],
        ["( set +e )\n%C", [true, true, true]],
        ["%C --memory-limit=\$((1<<30))\necho done", [true, true, false]],
        ['%C && echo ok', [true, true, true]],
        ["(set -o pipefail; echo x | cat) || rm -rf out\n%C", [true, true, true]],
    ];
    foreach ($credited as $k => [$template, $expected]) {
        test('credits the shape ' . ($k + 1) . ': ' . str_replace("\n", ' ⏎ ', $template), function () use ($template, $expected) {
            expect(Steps::wiredInBashShells(Steps::withCheck($template)))->toBe($expected);
        });
    }

    // the same shapes with one thing changed: the grammar leaves them configured in every shell
    $near = [
        '%C || true', '%C || echo warn', '%C || exit 0', '%C || exit', '%C || exit $?', '%C || exit 256', '%C || { echo failed; }', '%C || { echo failed; exit 0; }',
        '%C &', '! %C', '( %C )', '{ %C; }', "%C && echo ok\necho done", 'x=$(%C)', 'echo $(%C)', 'eval %C', "%C || {\n  echo failed\n  exit 2\n}\necho done",
        "echo start\nsh -c \"%C\"", "echo start\nxargs %C || true", "echo start\nexec %C", "echo start\ncommand %C", "echo start\nif ! %C; then exit 1; fi",
        "[ -n \"\$CI\" ] && %C\necho done", "[ -z \"\$CI\" ] && %C\necho done", "[ \"\$GITHUB_ACTIONS\" = true ] && %C\necho done", "[ -d / ] && %C\necho done", "[ -d . ] && %C\necho done",
        "test -e . && %C\necho done", "cd /nonexistent && %C\necho done", "cd nonexistent && %C\necho done", "command -v php >/dev/null && %C\necho done", "which php >/dev/null && %C\necho done",
        "grep -q a.php list.txt && %C\necho done", ": > log\n[ -s log ] && %C\necho done", "x=1\n[ -n \"\$x\" ] && %C\necho done", "[ 1 = 1 ] && %C\necho done", "true && %C\necho done",
        "[ -f composer.json ] && [ -d src ] && %C\necho done", "[ ! -f composer.json ] && [ \"\$RUN_PHPSTAN\" = 1 ] && %C\necho done", "[ -f composer.json ] || %C\necho done",
        "[ -n \"\$CI\" ] && exit 0\n%C", "[ -z \"\$CI\" ] || exit 0\n%C", "[ -d / ] && exit 0\n%C", "[ -n \"\$SKIP\" ] && exit 0\n%C", "[ -z \"\$SKIP\" ] || exit 0\n%C || exit 1\necho done", "[ -f composer.json ] || exit 0\n%C",
        "[ -n \"\$SKIP\" ] && exit 0\n[ -n \"\$LINT\" ] && exit 0\n%C",
        "if [ -n \"\$CI\" ]; then %C; fi\necho done", "if true; then %C; fi\necho done", "if %C; then echo ok; fi", "if ! %C; then exit 1; fi", "if ! %C; then echo warn; fi",
        "if [ -f composer.json ]; then if %C; then echo ok; fi; fi", "if [ -f composer.json ]; then exit 0; %C; fi", "if [ -f composer.json ]; then\n  if [ -d src ]; then\n    %C\n  fi\nfi",
        "if [ -f composer.json ] && [ -d src ]; then %C; fi\necho done", "for i in \$(echo); do %C; done", "for i in *.nomatch; do %C; done", "while false; do %C; done",
        "set +e\n%C\necho done", "set -n\n%C", "shopt -uo errexit\n%C\necho ok", "shopt -s expand_aliases\n%C", "set +e && %C", "trap 'exit 0' EXIT\n%C",
        "h='exit 0'\ntrap \"\$h\" EXIT\n%C", "f() { exit 0; }\n%C", "alias vendor/bin/phpstan=true\n%C", "case x in x) %C;; esac", "exit 0\n%C", "false || true\n%C || true\n%C",
        "%C || true\n[ -f composer.json ] && %C\necho done", "( %C | tee log ) || %C", "{ %C | tee log; } || %C\necho ok", "%C | true || ( %C )",
        "%C || rc=\$?\nrc=0\nexit \$rc", "%C || rc=\$?\nexit 0", "%C || rc=\$?\necho \$rc", "%C || rc=\$?\n[ -n \"\$SKIP\" ] && exit 0\nexit \$rc", "%C || rc=\$?\nread rc < /dev/null\nexit \$rc",
        "rc=0\n%C || rc=\$?\nif [ -n \"\$rc\" ]; then\n  exit \$rc\nfi", "%C || rc=\$?\nif [ \"\$rc\" != 0 ]; then\n  exit \$rc\nfi", "set +e\n%C | tee log\nrc=\${PIPESTATUS[1]}\nexit \$rc",
        "export IFS=x\n%C", "export BASH_ENV=/dev/null\n%C", "echo \$'a\\'b'; exit 0\n%C", "local x=1 && %C\necho ok", "set -o pipefail\nfalse | echo x && %C\necho ok", "echo x | {\n  %C\n} || true",
    ];
    test('no near miss is wired in any shell', function () use ($near) {
        $wired = [];
        foreach ($near as $template) {
            $row = Steps::wiredInBashShells(Steps::withCheck($template));
            $row === [false, false, false] || $wired[] = $template . ' => ' . json_encode($row);
        }
        // the Travis item is the exception for a shape that is the last statement: those that end the script are credited there on purpose
        expect(array_values(array_filter($wired, static fn(string $w): bool => !str_contains($w, '[false,false,true]'))))->toBe([]);
    });
});

describe('what the grammar says about a script', function () {
    test('an outside script has a reason, and nothing in it is credited', function () {
        foreach ([
            "trap 'exit 0' EXIT\n%C" => 'forbidden',
            "exit 0\n%C" => 'forbidden',
            "case x in x) %C;; esac" => 'keyword',
            "set +o noexec\n%C" => 'set',
            "f() { :; }\n%C" => 'function',
            "echo \$'a'\n%C" => 'caps-or-ansi-quote',
        ] as $template => $why) {
            $verdict = grammarVerdict(Steps::withCheck($template));
            expect($verdict['all'])->toBeTrue($template)->and($verdict['why'])->toStartWith($why);
        }
    });

    test('a masked copy takes every copy of its kind out and leaves the other kinds', function () {
        $verdict = grammarVerdict("composer validate\nvendor/bin/phpunit || true\nvendor/bin/phpunit --testsuite unit\n" . Steps::CHECK);
        // lines 1 and 2 are the two copies of the test kind, line 0 is a tool and line 3 a type check: only the tests are out
        expect($verdict['all'])->toBeFalse()->and(array_keys($verdict['lines']))->toBe([1, 2]);
    });

    test('a note says what the script is outside of, and not that something never runs', function () {
        [$level, $notes] = O::level('github', "trap 'exit 0' EXIT\n" . Steps::CHECK);
        expect($level)->toBe('configured')
            ->and($notes)->toContain('outside the shapes trellis verifies')
            ->and($notes)->not->toContain('after an `exit`');
    });
});

describe('the gate is the model AND the grammar', function () {
    test('a negated check is an instance of its kind, so it masks the kind, and the model alone would credit it', function () {
        $script = Steps::withCheck("echo a\nif ! %C; then exit 1; fi\necho b");
        expect(Steps::wiredInBashShells($script))->toBe([false, false, false])
            ->and(CreditGrammar::lifted(static fn(): array => Steps::wiredInBashShells($script)))->toBe([true, true, true]);
    });

    test('the gate lifted gives what the models credit, and is restored after, even when the read throws', function () {
        $script = Steps::withCheck("echo a\nif ! %C; then exit 1; fi\necho b");
        expect(CreditGrammar::isLifted())->toBeFalse();
        try {
            CreditGrammar::lifted(static function (): void {
                expect(CreditGrammar::isLifted())->toBeTrue();
                throw new RuntimeException('read');
            });
        } catch (RuntimeException) {
        }
        expect(CreditGrammar::isLifted())->toBeFalse()->and(O::wired('github', $script))->toBeFalse();
    });

    test('the single-command value is read by the grammar like the same command after another statement', function () {
        foreach (['sh -c "%C"', 'exec %C', 'command %C', '$X %C'] as $template) {
            expect(O::wired('github', Steps::withCheck($template)))->toBe(str_starts_with($template, '$X'), $template)
                ->and(O::wired('github', Steps::withCheck("echo start\n" . $template)))->toBe(str_starts_with($template, '$X'), $template);
        }
    });

    test('a value of one command is read by the grammar: nothing goes by it', function () {
        // each of these is the whole `run:` of a step: a value of one command goes through the grammar too, and is not read as the check alone
        foreach (["bash -n -c '%C'", "sh -n -c '%C'", 'exec %C', 'command %C', 'phpdbg vendor/bin/phpstan analyse', 'env -C /tmp %C', 'MAKEFLAGS=-n %C', "sudo bash -nc '%C'"] as $template) {
            expect(Levels::ofGithubStep($template))->toBe('configured', $template);
        }
        // (a check behind a program the recognizer does not read is no check at all)
        expect(Levels::ofGithubStep('ionice -c3 %C'))->toBe('absent');
        expect(Levels::ofGithubStep('%C'))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('XDEBUG_MODE=off %C --no-progress > log 2>&1'))->toBe('structurally-wired');
    });
});

describe('a statement that always fails or leaves the project is no plain command', function () {
    test('false, read, a test in the middle of the script, a subshell with an exit and a cd out of the project put the script outside', function () {
        foreach (['false', 'read x < /dev/null', '[ -f composer.json ]', '[ ! -s out.txt ]', '(exit 1)', 'cd /', 'cd ~', 'cd /tmp && true', 'cd', 'cd -'] as $statement) {
            $script = Steps::withCheck("if [ -n \"\$SKIP\" ]; then\n  {$statement}\n  %C\nfi\necho done");
            expect(Steps::wiredInBashShells($script))->toBe([false, false, false], $statement);
        }
    });

    test('the same statements in a list or a condition, a cd into the project and a test that ends the script are plain', function () {
        foreach (['false || true', 'true && false || true', 'cd src', 'cd src && true', 'cd "$DIR"', 'cd .. && true', 'mkdir -p out || true', 'echo x | cat'] as $statement) {
            $script = Steps::withCheck("if [ -n \"\$SKIP\" ]; then\n  {$statement}\n  %C\nfi\necho done");
            expect(Steps::wiredInBashShells($script)[0])->toBeTrue($statement);
        }
        expect(Steps::wiredInBashShells(Steps::withCheck("%C | tee log\n[ ! -s log ]"))[1])->toBeTrue()
            ->and(Steps::wiredInBashShells(Steps::withCheck("%C\n[ ! -s log ]\necho done")))->toBe([false, false, false]);
    });

    test('a check in a substitution is an instance of its kind: it masks every other copy of it', function () {
        foreach (["[ -f composer.json ] && %C\nout=\$(%C 2>&1 || true)", "%C\necho `%C || true`", "%C\necho \$(%C | tee log)"] as $template) {
            expect(Steps::wiredInBashShells(Steps::withCheck($template)))->toBe([false, false, false], $template);
        }
    });
});
