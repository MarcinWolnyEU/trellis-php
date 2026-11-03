<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellLexer;
use Trellis\Safeguards\ShellMarks;
use Trellis\Tests\Safeguards\Support\OracleSteps as O;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: where a failing check does not fail the script (`ErrexitContexts`): a plain command and an explicit exit, `&&` and
// `||` lists, pipes and `!`, the test of an `if` or a loop, a compound in such a context, substitutions, `exec` and the background.
// Every test reads the status model alone, with the credit gate lifted; CreditGrammarTest and BashOracleTest pin what is credited
// with the gate on.

beforeEach(function () {
    CreditGrammar::lift(true);
    ConfigText::resetBudget();
});
afterEach(fn() => CreditGrammar::lift(false));

describe('a plain command, and an explicit exit', function () {
    test('a plain command gates; `|| exit N`, `|| exit` and `|| { …; exit N; }` gate wherever the line is; `|| exit 0` does not', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check}\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || exit 1\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || exit\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || exit \$?\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || { echo bad; exit 1; }\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("set +e\n{$check} || { echo bad; exit 1; }\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || exit 0\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || { echo bad; exit 0; }\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || { echo bad; }\necho done"))->toBeFalse();
    });
});

describe('lists with && and ||', function () {
    test('a member of an && list that is not the last is lost, unless the line is the last of the step and no || can rescue it', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check} && echo ok\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("echo start\n{$check} && echo ok"))->toBeTrue()
            ->and(Steps::gatesCheck("cd src && {$check}\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} && vendor/bin/phpunit; echo done", 'phpstan'))->toBeFalse()
            ->and(Steps::gatesCheck("echo start\n{$check} && echo ok; echo done"))->toBeFalse()
            ->and(Steps::gatesCheck("echo start\n{$check} && echo ok || echo warn"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} && echo ok || exit 1\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} && vendor/bin/phpunit\necho done", 'phpunit'))->toBeFalse(); // a check that runs only after an && (or in a loop or an if) is not credited
    });

    test('a member of an || list whose right side does not exit is lost, as is one before `|| true`', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check} || echo warn\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("echo start\n{$check} || echo warn"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || true\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || vendor/bin/phpunit\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || vendor/bin/phpunit\necho done", 'phpunit'))->toBeFalse(); // nor is a check that runs only after an ||
    });

    test('a pipeline that a later || list rescues, with pipefail, and one a statement follows', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("set -o pipefail\n{$c} | cat || true | tee log\nrc=\$?\nexit \$rc"))->toBeFalse()
            ->and(Steps::wiredIn("set -o pipefail\n{$c} | cat || echo x | tee log"))->toBeFalse()
            ->and(Steps::wiredIn("set -o pipefail\n{$c} | cat && echo ok; echo x"))->toBeFalse()
            ->and(Steps::wiredIn("set -o pipefail\n{$c} | cat || exit 1"))->toBeTrue()
            ->and(Steps::wiredIn("set -o pipefail\n{$c} | cat && echo ok"))->toBeTrue()
            ->and(Steps::wiredIn("bash -c '{$c} && ! exit 1 | tee log || set +e'"))->toBeFalse()
            ->and(Steps::wiredIn("bash -c '{$c} && echo x | tee log || exit 1'"))->toBeTrue();
    });
});

describe('pipes and !', function () {
    test('all but the last of a pipeline are lost without pipefail; with it they gate', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check} | tee log\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} | tee log\necho done", 'phpstan', 0))->toBeTrue()
            ->and(Steps::gatesCheck("cat x | {$check}\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("set -o pipefail\n{$check} | tee log\necho done"))->toBeTrue();
    });

    test('a negated command is lost: it passes when the check fails', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("! {$check}\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("echo start\n! {$check}"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check}\necho done"))->toBeTrue();
    });

    test('a leading ! inverts the whole pipeline', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("! echo x | {$c}"))->toBeFalse()
            ->and(Steps::wiredIn("! echo x | {$c} || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("! {$c} | tee log"))->toBeFalse()
            ->and(Steps::wiredIn("echo x | {$c}"))->toBeTrue();
    });
});

describe('the test of an if, a while or an until', function () {
    test('the test of an if is lost unless the branch taken on failure exits with a number', function () {
        $check = Steps::CHECK;
        $gates = [
            "if ! {$check}; then exit 1; fi\necho done" => true,
            "if ! {$check}; then\n  echo bad\n  exit 2\nfi\necho done" => true,
            "if {$check}; then echo ok; else exit 1; fi\necho done" => true,
            "if {$check}; then\n  echo ok\nelse\n  echo bad\n  exit 1\nfi\necho done" => true,
            "if ! {$check}; then echo warn; fi\necho done" => false,
            "if {$check}; then echo ok; fi\necho done" => false,
            "if {$check}; then echo ok; else echo warn; fi\necho done" => false,
            "if {$check}; then exit 1; fi\necho done" => false,
            "if ! {$check}; then exit 0; fi\necho done" => false,
            "if ! {$check}; then exit \$?; fi\necho done" => false,
            "if ! {$check}; then { exit 1; }; fi\necho done" => false,
            "if {$check} && true; then exit 1; fi\necho done" => false,
            "if ! {$check}; then ( exit 1 ); fi\necho done" => false,
            "set +e\nif ! {$check}; then exit 1; fi\necho done" => true,
            "set +e\nif ! {$check}; then echo warn; fi\necho done" => false,
        ];
        foreach ($gates as $script => $expected) {
            expect(Steps::gatesCheck($script))->toBe($expected, $script);
        }
        expect(Steps::gatesCheck("echo start\nif ! composer audit; then echo bad; fi", 'composer audit'))->toBeFalse()
            ->and(Steps::gatesCheck("echo start\nif composer audit; then echo ok; else echo bad; fi", 'composer audit'))->toBeFalse();
    });

    test('the list after while and until is lost, whatever the body does', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("while {$check}; do echo again; done\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("until {$check}; do exit 1; done\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("while ! {$check}; do exit 1; done\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("for f in a b; do\n  {$check}\ndone\necho done"))->toBeFalse(); // the body of a loop may not run
    });

    test('a check in the then of an if is not in its condition', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("if [ -f a ]; then {$check}; fi\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("if [ -f a ]; then\n  echo a\nfi\n{$check}\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("while {$check}; do echo a; done\necho done"))->toBeFalse();
    });

    test('a keyword after the `{` of a group is read as a keyword: the test of an if or a while, a negation and a constant branch do not gate', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{ if {$c}; then echo ok; fi; }"))->toBeFalse()
            ->and(Steps::wiredIn("{ while {$c}; do break; done; }"))->toBeFalse()
            ->and(Steps::wiredIn("{ ! {$c}; }"))->toBeFalse()
            ->and(Steps::wiredIn("{ if false; then {$c}; fi; }"))->toBeFalse()
            ->and(Steps::wiredIn("{ if true; then {$c}; fi; }"))->toBeFalse(); // a constant test is not followed, whichever branch it takes
    });
});

describe('a compound in a context where errexit is ignored', function () {
    test('everything inside a group or subshell that is a non-final member, a non-last pipe stage, negated or a condition is lost', function () {
        $check = Steps::CHECK;
        $lost = [
            "if ( {$check} ); then echo ok; fi\necho done",
            "! ( {$check} )\necho done",
            "! { {$check}; }\necho done",
            "( {$check} ) | tee log\necho done",
            "( {$check} ) || echo warn\necho done",
            "( {$check} ) && echo ok\necho done",
            "{ {$check}; } && echo ok\necho done",
            "{ {$check}; } || true\necho done",
            "{ {$check}; } | tee log\necho done",
            "if { {$check}; }; then echo ok; fi\necho done",
            "{ {$check}; echo x; } && echo ok\necho done",
        ];
        foreach ($lost as $script) {
            expect(Steps::gatesCheck($script))->toBeFalse($script);
        }
        $kept = [
            "( {$check} ) | tee log\necho done" => 0,
            "( {$check} )\necho done" => CiCommands::NO_PIPEFAIL,
            "{ {$check}; }\necho done" => CiCommands::NO_PIPEFAIL,
            "echo start\n{ {$check}; } && echo ok" => CiCommands::NO_PIPEFAIL,
        ];
        foreach ($kept as $script => $modes) {
            expect(Steps::gatesCheck($script, 'phpstan', $modes))->toBeTrue($script);
        }
    });

    test('a compound closed on a later line with || or && is a member of a list: its commands are lost, and an exit inside it is not followed', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("if true; then\n  {$check}\n  echo ok\nfi || true\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("for f in a; do\n  {$check}\ndone || echo warn\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{\n  {$check}\n  echo ok\n} && echo ok\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{\n  {$check} || exit 1\n} && echo ok\necho done"))->toBeFalse() // whatever the group exits with
            ->and(Steps::gatesCheck("{\n  {$check}\n}\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("for f in a; do\n  {$check}\ndone\necho done"))->toBeFalse(); // the body of a loop may not run
        $marks = array_column(CiCommands::logical("if [ -f x ]; then\n  vendor/bin/phpstan analyse\nfi || true\necho done", null, CiCommands::NO_PIPEFAIL), 'text');
        expect($marks[1])->toBe('vendor/bin/phpstan analyse' . ShellMarks::CONTEXT . ShellMarks::DEAD . ShellMarks::NESTED); // the body of an if is not credited either
    });

    test('a subshell closed on a later line by `) | cmd && x || y` is a member of that list', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("set -o pipefail\n( {$c}\n! echo x | tee log ) | grep -v zz && tee log || set -e", 'bash'))->toBeFalse();
    });
});

describe('substitutions, exec, background', function () {
    test('a process substitution and a command substitution are words: the status of what is in them is never seen', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("diff <({$check}) expected.txt\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("diff expected.txt >({$check})\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("out=\$({$check})\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("echo \"\$({$check})\"\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("echo `{$check}`\necho done"))->toBeFalse()
            ->and(array_column(ShellLexer::segments("diff <({$check}) x"), 'text'))->toBe(["diff <({$check}) x"]);
    });

    test('a check in a process or command substitution is never seen: the step reads absent, a false negative', function () {
        [$level] = O::level('github', 'diff <(' . Steps::CHECK . ') /dev/null');
        expect($level)->toBe('absent')
            ->and(O::level('github', 'x=$(' . Steps::CHECK . ')')[0])->toBe('absent');
    });

    test('exec replaces the shell: the check is the status of the step, and the lines after it do not run', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("set +e\nexec {$check}\necho never"))->toBeTrue()
            ->and(Steps::gatesCheck("exec {$check}\necho never", 'phpstan', CiCommands::NO_PIPEFAIL | CiCommands::NO_ERREXIT))->toBeTrue()
            ->and(Steps::gatesCheck("set +e\n( exec {$check} )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\nexec 2>&1\n{$check}\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{$check}\necho done"))->toBeFalse();
    });

    test('a command in the background is lost; eval does not run what its string says as far as the analysis reads', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check} &\nwait \$!\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("eval \"{$check}\"\necho done"))->toBeFalse();
    });

    test('a compound run in the background is not the status of the value', function () {
        $travis = CiCommands::NO_PIPEFAIL | CiCommands::NO_ERREXIT;
        expect(Steps::gates("if [[ \$X == 1 ]]; then\n  vendor/bin/phpstan analyse\nfi &", $travis))->toBeFalse()
            ->and(Steps::gates("if [[ \$X == 1 ]]; then\n  vendor/bin/phpstan analyse\nfi", $travis))->toBeTrue()
            ->and(Steps::gates("{ vendor/bin/phpstan analyse || exit 1; } &\necho done", $travis))->toBeFalse()
            ->and(Steps::gates("( vendor/bin/phpstan analyse || exit 1 ) &\necho done", $travis))->toBeFalse()
            ->and(Steps::gates("set +e\n{\n  vendor/bin/phpstan analyse || exit 1\n} &\necho done", CiCommands::NO_PIPEFAIL))->toBeFalse();
    });
});
