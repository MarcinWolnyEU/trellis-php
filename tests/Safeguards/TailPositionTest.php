<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ShellLexer;
use Trellis\Safeguards\TailPosition;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the tail position (`TailPosition`): the statement whose status is the status of its line, of its group or of a
// script that ends in an `if`, and what follows the `)` of `check || ( … exit N )`.
// Every test reads the status model alone, with the credit gate lifted.

beforeEach(function () {
    CreditGrammar::lift(true);
    ConfigText::resetBudget();
});
afterEach(fn() => CreditGrammar::lift(false));

describe('the tail position of a line, and of a script that ends in an if', function () {
    test('TailPosition: a statement followed by another one in its group, and everything in a loop, is lost', function () {
        $lost = static function (string $line): array {
            $found = array_keys(TailPosition::lost(ShellLexer::segments($line)));
            sort($found);

            return $found;
        };
        expect($lost('a; b'))->toBe([0])
            ->and($lost('{ a; b; }'))->toBe([1])
            ->and($lost('{ a; }; b'))->toBe([1])
            ->and($lost('( a ); b'))->toBe([1])
            ->and($lost('for i in 1 2; do a; b; done'))->toBe([0, 1, 2])
            ->and($lost('a && b'))->toBe([])
            ->and($lost("f() { a; b; }\nf"))->toBe([1]);
    });

    test('TailPosition: what follows a statement, and what only a loop loses', function () {
        $scan = TailPosition::scan(ShellLexer::segments('for i in 1; do a && b; done'));
        expect(isset($scan['followed'][1]))->toBeFalse()
            ->and(isset($scan['lost'][1]))->toBeTrue()
            ->and(array_keys(TailPosition::scan(ShellLexer::segments('{ a && b; echo x; }'))['followed']))->toBe([2, 1]);
    });

    test('the last command of a branch of a script that ends in an if is the status of the script; a command something follows, a loop and PowerShell are not', function () {
        $travis = CiCommands::NO_PIPEFAIL | CiCommands::NO_ERREXIT;
        expect(Steps::gates("if [[ \$X == true ]]; then\n  composer require x\n  vendor/bin/phpstan analyse\nfi", $travis, 'phpstan'))->toBeTrue()
            ->and(Steps::gates("if [[ \$X == true ]]; then\n  vendor/bin/phpstan analyse\n  echo done\nfi", $travis, 'phpstan'))->toBeFalse()
            ->and(Steps::gates("if [[ \$X == true ]]; then\n  vendor/bin/phpstan analyse\nfi\necho done", $travis, 'phpstan'))->toBeFalse()
            ->and(Steps::gates("for f in a b; do\n  vendor/bin/phpstan analyse\ndone", $travis, 'phpstan'))->toBeFalse()
            ->and(Steps::gates("if [[ \$X == true ]]; then\n  if [[ \$Y == true ]]; then\n    vendor/bin/phpstan analyse\n  fi\nfi", $travis, 'phpstan'))->toBeTrue()
            ->and(Steps::gates("if [[ \$X == true ]]; then\n  echo a\nelse\n  vendor/bin/phpstan analyse\nfi", $travis, 'phpstan'))->toBeTrue()
            ->and(Steps::gates("if (\$x) {\n  php vendor/bin/phpunit\n}", CiCommands::LAST_ONLY | CiCommands::POWERSHELL, 'vendor/bin/phpunit'))->toBeFalse();
    });
});

describe('what follows the `)` of `check || ( … exit N )`', function () {
    test('a subshell on the right of || that always ends with a number makes the list fail with the check: the commands of the value judge it as one command', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{$check} || ( echo bad && exit 1 )\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || ( echo bad; exit 1 )\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{$check} || ( echo bad ) \necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || ( echo bad; exit 0 )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || ( echo bad; exit )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || ( cleanup || exit 1 )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || ( echo bad & exit 1 )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{$check} || ( ( exit 1 ); echo ok )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{$check} || ( echo bad && exit 1 )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\necho start\n{$check} || ( echo bad && exit 1 )"))->toBeTrue()
            ->and(Steps::gatesCheck("! {$check} || ( echo bad && exit 1 )\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("if {$check} || ( echo bad && exit 1 ); then echo ok; fi\necho done"))->toBeFalse();
    });

    test('a step whose subshell exits after the check gates when nothing follows the subshell in its list', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || ( echo bad && exit 1 )\necho done"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || ( echo bad; exit 1 )\necho done"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || ( exit 1; echo after )\necho done"))->toBeTrue()
            // a shell without -e goes on after the failed list: only the last line of the script decides
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 )", 'travis'))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 )\necho done", 'travis'))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 )"))->toBeTrue();
    });

    test('an `&&`, a `|`, an `||` or a `&` after the subshell decides instead: the check does not gate', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) && echo ok\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) | tee log"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) | tee log\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) || true"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) &\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) && echo ok\necho done", 'travis'))->toBeFalse();
    });

    test('a subshell that does not always end with a number, or a group that is not the last of its list, is not the status of the list', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || ( echo bad )\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( exit 0 )\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( exit 0; exit 1 )\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || ( echo bad && exit 1 ) && ( echo ok )\necho done"))->toBeFalse();
    });
});
