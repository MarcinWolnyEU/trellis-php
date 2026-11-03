<?php

declare(strict_types=1);

use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ScriptFlow;
use Trellis\Safeguards\Shell;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: what a check is not credited for where it stands in the script as a whole (`ScriptFlow`): code that never runs, a
// trap that ends the script, the body of a function, a function or an alias with the name of the check; and two commands that run a
// check their own way, a shell a command starts and `find -exec`. Every test reads the status model alone, with the credit gate lifted.

beforeEach(fn() => CreditGrammar::lift(true));
afterEach(fn() => CreditGrammar::lift(false));

describe('code that never runs, in bash', function () {
    test('a negated check, a check a constant keeps from running and a check under a constant test do not gate', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("! {$c} || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("true || {$c}"))->toBeFalse()
            ->and(Steps::wiredIn("true || {$c}\necho done"))->toBeFalse()
            ->and(Steps::wiredIn(": || {$c}"))->toBeFalse()
            ->and(Steps::wiredIn("false && {$c}"))->toBeFalse()
            ->and(Steps::wiredIn("if false; then {$c}; fi"))->toBeFalse()
            ->and(Steps::wiredIn("if true; then :; else {$c}; fi"))->toBeFalse()
            ->and(Steps::wiredIn("false || {$c}"))->toBeTrue()
            ->and(Steps::wiredIn("true && {$c}"))->toBeTrue()
            ->and(Steps::wiredIn("if true; then {$c}; fi"))->toBeFalse(); // a constant test is not followed, whichever branch it takes
    });

    test('a constant test skips its branch, across lines, and the branch it takes is not followed either', function () {
        $c = Steps::CHECK;
        foreach (["if false; then\n  {$c}\nfi", "if true; then\n  echo x\nelse\n  {$c}\nfi", "if false; then\n  echo x\nelif true; then\n  echo y\nelse\n  {$c}\nfi", "while false; do\n  {$c}\ndone", "until true; do\n  {$c}\ndone",
            "true || {\n  {$c}\n}", "true || {\n  {$c}\n} || exit 1", "false && {\n  {$c}\n}", ": || {\n  {$c}\n}", "if ! false; then\n  echo x\nelse\n  {$c}\nfi", "if true && true; then\n  echo x\nelse\n  {$c}\nfi",
            "if true; then echo x; else {$c}; fi", "echo x || {$c}", "if true; then\n  echo x\nelif true; then\n  {$c}\nfi"] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script);
        }
        // a block with a constant test is not followed at all, whichever branch runs
        foreach (["if true; then\n  {$c}\nelse\n  echo x\nfi", "if false; then\n  echo x\nelse\n  {$c}\nfi", "if false; then\n  echo x\nelif true; then\n  {$c}\nfi", "while true; do\n  {$c}\n  break\ndone", "until false; do\n  {$c}\n  break\ndone"] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script);
        }
        expect(Steps::wiredIn("false || {\n  {$c}\n}"))->toBeTrue();
    });

    test('a builtin that sets an option, a variable or a trap has a status of 0, so `x || check` does not run the check', function () {
        $c = Steps::CHECK;
        foreach (['set -e', 'set +o pipefail', 'shopt -s nullglob', 'trap - EXIT', 'export A=1', 'unset A', 'wait'] as $first) {
            expect(Steps::wiredIn("{$first} || {$c}"))->toBeFalse($first);
        }
        expect(Steps::wiredIn("{$c} || set -e", 'github'))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || printf 'failed'"))->toBeFalse()
            ->and(Steps::wiredIn("[ -f nonexistent ] || {$c}"))->toBeTrue();
    });

    test('the pipeline stages after a stage that is skipped are skipped with it', function () {
        expect(Steps::wiredIn('set -e || set +e | grep -v zz || ' . Steps::CHECK . " | grep -v zz\necho done"))->toBeFalse();
    });

    test('an exit, return or exec that always runs, on the same line or an earlier one, ends the script', function () {
        $c = Steps::CHECK;
        foreach (["exit 0\n{$c}", "exit\n{$c}", "exit 1\n{$c}", "exec true\n{$c}", "exit 0; {$c}", "exit 0 && {$c}", "exit 0 || {$c}", "exit 0\necho x\n{$c}", "{ exit 0; }\n{$c}", "{\n  exit 0\n}\n{$c}", "( exit 0; {$c} )",
            "true && exit 0\n{$c}", "if true; then exit 0; fi\n{$c}", "if true; then\n  exit 0\nfi\n{$c}", "for i in 1; do exit 0; done\n{$c}", "while true; do exit 0; done\n{$c}", "case x in x) exit 0;; esac\n{$c}",
            "return 0\n{$c}", "logout\n{$c}", "set +e\nexit 0\n{$c}"] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script)
                ->and(Steps::wiredIn($script, 'travis'))->toBeFalse($script);
        }
    });

    test('an exit that may not run, is a stage of a pipeline, runs in the background or is only a redirection does not end the script; one in a subshell or a piped group is not followed', function () {
        $c = Steps::CHECK;
        foreach (["exit 0 | cat\n{$c}", "exit 0 &\n{$c}", "false && exit 0\n{$c}", "exec 2>&1\n{$c}", "exec 3>&1\n{$c}", "exec > /dev/null\n{$c}", "f() { exit 0; }\n{$c}"] as $script) {
            expect(Steps::wiredIn($script))->toBeTrue($script);
        }
        // an exit in a group that no guard decides (a subshell, a group in a pipe or in the background) is not followed: a later check is not credited
        foreach (["( exit 0 )\n{$c}", "{ exit 0; } | cat\n{$c}", "{ exit 0; } &\n{$c}"] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script);
        }
        // a constant test is not followed
        expect(Steps::wiredIn("if false; then exit 0; fi\n{$c}"))->toBeFalse()
            ->and(Steps::wiredIn("[ -f nonexistent ] && exit 0\n{$c}"))->toBeTrue()
            ->and(Steps::wiredIn("if [ -f nonexistent ]; then exit 0; fi\n{$c}"))->toBeTrue(); // a test of the environment is an opaque guard: the check after it keeps its credit
    });
});

describe('traps', function () {
    test('a trap whose action exits or returns takes the credit from what follows; a cleanup trap does not', function () {
        $c = Steps::CHECK;
        foreach (["trap 'exit 0' EXIT\n{$c}", "trap 'exit 0' EXIT; {$c}", "trap 'exit 0' ERR\n{$c}", "trap 'return 0' ERR\n{$c}", "f() { trap 'return 0' ERR; {$c}; }\nf", "die() { exit 0; }\ntrap die ERR\n{$c}", "die() { exit 0; }\ntrap 'echo x; die' EXIT\n{$c}"] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script);
        }
        foreach (["trap 'rm -f x' EXIT\n{$c}", "trap 'echo cleanup' EXIT\n{$c}", "trap - EXIT\n{$c}", "cleanup() { echo bye; }\ntrap cleanup EXIT\n{$c}", "{$c}\ntrap 'exit 0' EXIT"] as $script) {
            expect(Steps::wiredIn($script))->toBeTrue($script);
        }
    });
});

describe('nothing in the body of a function is credited', function () {
    test('a check in a function body does not gate, whatever the call is', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("f() { {$c}; }\nf || true"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\nf | tee log"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\n! f"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\nif f; then echo ok; fi"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\nf &"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\ng() { f || true; }\ng"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\necho hi"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\nf"))->toBeFalse()
            ->and(Steps::wiredIn("f() {\n  {$c}\n}\nf"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\ng() { f; }\ng"))->toBeFalse()
            ->and(Steps::wiredIn("function f { {$c}; }\nf"))->toBeFalse()
            ->and(Steps::wiredIn("function f {\n  {$c}\n}\nf"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c} || exit 1; }\nf"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }; f", 'travis'))->toBeFalse();
    });

    test('a call that fails the step through a number does not credit the body either: bash passes where the call is lost', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("run() {\n  {$c}\n  echo \"::endgroup::\"\n}\nif ! run; then exit 1; fi"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\nf || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\n( f ) || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\n{ echo x; f; } || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("f() { {$c}; }\nset +e\nf"))->toBeFalse();
    });

    test('a check outside every function body still gates, wherever a function is defined', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("f() { echo hi; }\n{$c}"))->toBeTrue()
            ->and(Steps::wiredIn("{$c}\nf() { echo hi; }"))->toBeTrue()
            ->and(Steps::wiredIn("f() {\n  echo hi\n}\nf\n{$c}"))->toBeTrue()
            ->and(Steps::wiredIn("f() { echo hi; }; f; {$c}"))->toBeFalse();
    });

    test('ScriptFlow marks a line with a command in a function body, and one that is only a definition header', function () {
        $flags = ScriptFlow::scan(['f() {', 'echo a', '}', 'echo b', 'g()', '{', 'echo c', '}', 'function h {', 'echo d', '}'], null);
        expect($flags[1] ?? 0)->toBe(ScriptFlow::FUNCTION | ScriptFlow::NESTED)
            ->and(isset($flags[3]))->toBeFalse()
            ->and($flags[6] ?? 0)->toBe(ScriptFlow::FUNCTION | ScriptFlow::NESTED)
            ->and($flags[9] ?? 0)->toBe(ScriptFlow::FUNCTION | ScriptFlow::NESTED);
    });
});

describe('a function with the name of the check, and aliases', function () {
    test('a word the script defines as a function, or may define as an alias, is not the command it looks like', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("phpstan() { :; }\n{$c}"))->toBeFalse()
            ->and(Steps::wiredIn("{$c}\nphpstan() { :; }"))->toBeFalse()
            ->and(Steps::wiredIn("vendor/bin/phpstan() { :; }\n{$c}"))->toBeFalse()
            ->and(Steps::wiredIn("phpstan() { :; }\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredIn("phpstan() {\n  :\n}\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredIn("function phpstan { :; }\n{$c}"))->toBeFalse()
            ->and(Steps::wiredIn("shopt -s expand_aliases\nalias phpstan=true\nvendor/bin/phpstan analyse"))->toBeFalse()
            ->and(Steps::wiredIn("shopt -s expand_aliases\nalias phpstan=true\nphpstan analyse"))->toBeFalse()
            ->and(Steps::wiredIn("{$c}\nshopt -s expand_aliases"))->toBeFalse()
            ->and(Steps::wiredIn("other() { :; }\n{$c}"))->toBeTrue();
    });
});

describe('a shell a command starts is a script of its own', function () {
    test('without -e only its last command decides, and a pipe loses its status without pipefail, whatever the shell around has', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("bash -c '{$c}; true'"))->toBeFalse()
            ->and(Steps::wiredIn("sh -c '{$c}; echo x'"))->toBeFalse()
            ->and(Steps::wiredIn("bash -c 'set +e; {$c}; true'"))->toBeFalse()
            ->and(Steps::wiredIn("set -o pipefail\nbash -c '{$c} | tee log'"))->toBeFalse()
            ->and(Steps::wiredIn("bash -c '{$c} | tee log'"))->toBeFalse()
            ->and(Steps::wiredIn("bash -c '{$c}; true'", 'travis'))->toBeFalse();
    });

    test('-e, -o errexit and -o pipefail in its flags, or its last command, make it gate', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("bash -c '{$c}'"))->toBeTrue()
            ->and(Steps::wiredIn("bash -ec '{$c}; true'"))->toBeTrue()
            ->and(Steps::wiredIn("sh -c 'set -e; {$c}; true'"))->toBeTrue()
            ->and(Steps::wiredIn("bash -eo pipefail -c '{$c} | tee log'"))->toBeTrue()
            ->and(Steps::wiredIn("bash -o pipefail -c '{$c} | tee log'"))->toBeTrue()
            ->and(Steps::wiredIn("bash -c '{$c} && echo ok'"))->toBeTrue()
            ->and(Steps::wiredIn("sh -c \"{$c} || true\""))->toBeFalse();
    });
});

describe('find -exec … \\; does not gate, {} + does', function () {
    test('every ending of -exec that ignores the status reads as not gating, and runs', function () {
        $c = Steps::CHECK;
        foreach (["find . -name '*.php' -exec {$c} {} \\;", "find . -name '*.php' -exec {$c} {} ';'", "find . -name '*.php' -exec {$c} {} \";\"", "find . -name '*.php' -execdir {$c} {} \\;", "find . -name '*.php' -ok {$c} {} \\;", "find . -name '*.php' -exec {$c} {}"] as $command) {
            expect(Shell::recognizeChecks($command))->toBe([], $command)
                ->and(Shell::recognizeMaskedChecks($command))->toBe(['typecheck'], $command)
                ->and(Steps::wiredIn($command))->toBeFalse($command);
        }
    });

    test('{} + passes a failure on, but only when the + directly follows {}', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("find . -name '*.php' -exec {$c} {} +"))->toBeTrue()
            ->and(Steps::wiredIn("find . -name '*.php' -execdir {$c} {} +"))->toBeTrue()
            ->and(Steps::wiredIn("find . -name '*.php' -exec {$c} {} + | tee log", 'bash'))->toBeTrue()
            ->and(Steps::wiredIn("find . -name '*.php' -exec {$c} + {}"))->toBeFalse()
            ->and(Steps::wiredIn("find . -name '*.php' -exec {$c} {} \\; -exec echo {} +"))->toBeFalse()
            ->and(Steps::wiredIn("find . -name '*.php' -exec echo {} \\; -exec {$c} {} +"))->toBeTrue()
            ->and(Steps::wiredIn("find . -name '*.php' -exec {$c} {} + || true"))->toBeFalse();
    });
});
