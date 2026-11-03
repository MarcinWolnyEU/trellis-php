<?php

declare(strict_types=1);

use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\OpaqueGuards;
use Trellis\Safeguards\ScriptDoubts;
use Trellis\Safeguards\ShellLexer;
use Trellis\Tests\Safeguards\Support\OracleSteps as O;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the positions a check is credited in, as an allow-list (`ScriptDoubts`): a script with a shape the reading does not
// follow reads `configured`, and a guard that depends on the environment is opaque (`OpaqueGuards`), so the check behind it keeps its
// credit. Every test reads the status model alone, with the credit gate lifted.

beforeEach(fn() => CreditGrammar::lift(true));
afterEach(fn() => CreditGrammar::lift(false));

describe('a script with a shape the reading does not follow is not credited', function () {
    test('a constant branch that shares its segment with another block, or an and-or list, is not credited', function () {
        $c = Steps::CHECK;
        foreach ([
            "if false; then for f in a b; do echo \$f; done; {$c}; fi", "while false; do if [ -f x ]; then :; fi; {$c}; done", "until true; do while false; do :; done; {$c}; done",
            "echo x || if false; then {$c}; fi", "[ -f x ] || while false; do {$c}; done", "if true; then :; else if [ -f x ]; then :; fi; {$c}; fi",
            "if false; then if [ -f x ]; then :; fi; {$c}; fi", "while false; do while false; do :; done; {$c}; done",
        ] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    test('a compound whose errexit bash ignores, with the check not its last statement, is not credited', function () {
        $c = Steps::CHECK;
        foreach ([
            "{ {$c}; true; } && echo ok", "( cd src; {$c}; echo finished ) && echo ok", "if true; then {$c}; true; fi && echo ok", "case x in x) {$c}; true;; esac && echo ok",
            "while true; do {$c}; break; done && echo ok", "{ {$c}; true; } || false", "( {$c}; rc=\$? ) || false", "(\n  cd src\n  {$c}\n  cd ..\n) || { echo failed; exit 1; }",
            "{ cd src; {$c}; cd ..; } || exit 1",
        ] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    // the one-line forms `( check ) || exit 1` and `{ true; check; } || exit 1` are pinned in ListOutcomesTest
    test('a subshell whose check is its last statement still gates, and so does a retry of the check it ran', function () {
        $c = Steps::CHECK;
        foreach (["( cd src && {$c} ) || exit 1", "(\n  cd src\n  {$c}\n) || { echo failed; exit 1; }"] as $script) {
            expect(O::wired('github', $script))->toBeTrue($script);
        }
        expect(O::wired('github', "(vendor/bin/phpstan analyse --error-format=checkstyle | cs2pr) || vendor/bin/phpstan analyse"))->toBeTrue();
    });

    test('a compound that is a stage of a pipeline in a list that is not the end is not credited', function () {
        $c = Steps::CHECK;
        foreach (["( {$c} ) | tee log || failed=1", "{ {$c}; } | tee log || x=1", "( {$c} ) | tee log && echo ok\necho done"] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    test('a negated compound is not credited', function () {
        $c = Steps::CHECK;
        foreach (["{ ! { for i in 1; do {$c}; done; }; } & wait \$!", "{ ! { if true; then {$c}; fi; }; } & wait \$!", "! ( {$c} )\necho done", "if ! { {$c}; }; then exit 1; fi\necho done"] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    test('a second check of a kind in a list whose first one is lost is not credited', function () {
        $c = Steps::CHECK;
        // a kind that is read twice is credited only when every instance is a plain statement (the allow-list); in a list, a pipeline, negated or
        // in a condition an instance is not, even at the end of the script
        foreach (["{$c} && {$c}\necho done", "{$c} && echo ok && {$c}\necho done", "{$c} && {$c}; (( 1 ))", "! {$c} || {$c}", "{$c} | tee log && {$c}\necho done", "echo start\n{$c} && {$c}\necho done",
            "{$c} | tee log || {$c}\necho done", "if {$c}; then {$c}; fi", "if [ $? -eq 0 ]; then {$c}; fi", "if [ \$rc -ne 0 ]; then {$c}; else echo x; fi", "{$c} & wait \$! && {$c}\necho done"] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
        // the list that ends the script is the status of the script: a failure of the first fails it
        expect(O::wired('github', "echo start\n{$c} && {$c}"))->toBeTrue()
            ->and(O::wired('github', "{$c} --a\n{$c} --b"))->toBeTrue()
            ->and(O::wired('github', "{$c} --a; {$c} --b"))->toBeTrue()
            ->and(O::wired('github', "{$c}\necho done"))->toBeTrue()
            // a retry: the second runs when the first failed; and both branches of an if run the check
            ->and(O::wired('github', "{$c} --a || {$c} --b\necho done"))->toBeTrue()
            ->and(O::wired('github', "if [ -f x ]; then {$c} --a; else {$c}; fi\necho done"))->toBeTrue();
    });

    test('an array assignment that holds the check, a $\'…\' string and the builtins that skip or end the script', function () {
        $c = Steps::CHECK;
        foreach (["arr=(\n  {$c}\n)", "arr=( {$c} )", "x=\$'a\\''; {$c}", "x=1 exit 0\n{$c}", "builtin exit 0\n{$c}", "command exit 0\n{$c}", "eval 'exit 0'\n{$c}", "exec >log true\n{$c}", "set -n\n{$c}",
            "set -o noexec\n{$c}", "set() { :; }\nset -e\n{$c}", "exit() { :; }\n{$c}", "case x in y) {$c};; esac"] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    test('a negated exit, a double negation, a negated check in a retried group and the other shapes the fuzz found are not credited', function () {
        $c = Steps::CHECK;
        foreach ([
            "{ {$c} || ! exit 0; {$c} | {$c}\n}\n( sleep 0; echo bad >&2 )\necho done",
            "echo bad >&2 && { set -o pipefail && ! {$c}; } || {$c}",
            "if ! ! {$c} --no-progress; then exit 1; fi",
            // a check in a substitution that the lexer splits at a case, an exit in a group inside a group, a check after a command that always fails
            "{$c} | cat; x=\$([ \$? -eq 0 ]; case x in\n  x) true; {$c}; printf ok | tee log;;\nesac | grep -v zz)",
            "( {$c} || echo bg & wait \$! | tee log )\n{ { exit 0; }; {$c} --no-progress; }\n[ -f composer.json ]",
            "false\n{$c}",
        ] as $script) {
            expect(Steps::wiredInSomeShell($script))->toBeFalse($script);
        }
    });

    test('ScriptDoubts: a constant test, an exit the model does not read, a literal case, an array of words, a $\'…\' string and a function named like a builtin are doubts', function () {
        foreach (["if false; then x; fi" => true, "while true; do x; break; done" => true, "if [ -f x ]; then x; fi" => false, "x=1 exit 0" => true, "builtin exit 0" => true,
            "eval 'exit 0'" => true, "exec >log true" => true, "exec 2>&1" => false, "exec > /dev/null" => false, "set -n" => true, "set -o noexec" => true, "set -eo pipefail" => false,
            "case x in y) echo;; esac" => true, "case \"\$X\" in y) echo;; esac" => false, "command -v phpstan" => false, "arr=(\n x\n)" => true, "echo \$'a\\''" => true] as $script => $doubt) {
            $doubts = new ScriptDoubts();
            $doubts->feed(ShellLexer::segments((string) $script));
            expect($doubts->doubtful())->toBe($doubt, (string) $script);
        }
        $shadowed = new ScriptDoubts(['set' => true]);
        expect($shadowed->doubtful())->toBeTrue()
            ->and((new ScriptDoubts(['build' => true]))->doubtful())->toBeFalse();
    });
});

describe('a guard that depends on the environment is opaque', function () {
    test('OpaqueGuards: a check behind a guard that depends on the environment keeps its credit; behind a constant, a status or a variable of the script it does not', function () {
        $c = Steps::CHECK;
        foreach ([
            "if [ -f composer.json ]; then {$c}; fi", "[ \"\$PHP\" = 8.3 ] && {$c}\necho done", "[ -n \"\$SKIP\" ] && exit 0\n{$c}\necho done", "command -v phpstan >/dev/null && {$c}\necho done",
            "if [[ \$X == true ]]; then {$c}; fi", "[ -f x ] || {$c}\necho done", "if [ -f x ]; then exit 0; fi\n{$c}", "while [ -f lock ]; do {$c}; done", "[ ! -f x ] && {$c}\necho done",
            "if [ -f x ]; then {$c} --a; elif [ -f y ]; then :; fi", "[ \"\$(uname)\" = Linux ] && {$c}\necho done",
        ] as $script) {
            expect(O::wired('github', $script))->toBeTrue($script);
        }
        // not an environment: a constant, the status of a command, a variable the script assigned
        foreach ([
            "[[ -n x ]] && {$c}\necho done", "[ 1 = 1 ] || {$c}\necho done", "[ \$? -eq 0 ] && {$c}\necho done", "if [ \$rc -ne 0 ]; then {$c}; fi", "rc=\$?\nif [ \"\$rc\" = 0 ]; then {$c}; fi",
            "x=1\nif [ \"\$x\" = 1 ]; then {$c}; fi", "[ -z \"\$failed\" ] && exit 0\n{$c}\necho done", "if [ -f x ] || {$c}; then :; fi\n{$c}\n",
        ] as $script) {
            expect(O::wired('github', $script))->toBe(str_ends_with($script, "{$c}\n"), $script);
        }
        $guards = new OpaqueGuards();
        expect($guards->isTest('[ -f composer.json ]'))->toBeTrue()
            ->and($guards->isTest('! [ -d vendor ]'))->toBeTrue()
            ->and($guards->isTest('[[ $CI == true ]]'))->toBeTrue()
            ->and($guards->isTest('test -x ./vendor/bin/phpunit'))->toBeTrue()
            ->and($guards->isTest('grep -q phpstan composer.json'))->toBeTrue()
            ->and($guards->isTest('[ -n x ]'))->toBeFalse()
            ->and($guards->isTest('[ $? -eq 0 ]'))->toBeFalse()
            ->and($guards->isTest('echo x'))->toBeFalse();
        $guards->track('MODE=ci');
        expect($guards->isTest('[ "$MODE" = ci ]'))->toBeFalse()
            ->and($guards->isTest('[ "$OTHER" = ci ]'))->toBeTrue();
    });
});
