<?php

declare(strict_types=1);

use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ErrexitContexts;
use Trellis\Safeguards\ListOutcomes;
use Trellis\Safeguards\ShellLexer;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the outcome of a list (`ListOutcomes`, `ErrexitContexts`): the segments a constant or an exit keeps from running, a
// right side of `||` that always fails, a group an `|| exit` follows, and a one-line compound whose list something follows.
// Every test reads the status model alone, with the credit gate lifted.

/** @return list<int> the segments of the line that never run */
function neverRunSegments(string $line): array
{
    return array_keys(ListOutcomes::skipped(ShellLexer::segments($line)));
}

beforeEach(fn() => CreditGrammar::lift(true));
afterEach(fn() => CreditGrammar::lift(false));

describe('the segments that never run', function () {
    test('ListOutcomes: only true, `:` and false have a status, and what they skip is what bash skips', function () {
        expect(neverRunSegments('true || a'))->toBe([1])
            ->and(neverRunSegments('false && a'))->toBe([1])
            ->and(neverRunSegments('true || a && b'))->toBe([1])
            ->and(neverRunSegments('false || a'))->toBe([])
            ->and(neverRunSegments('x || a'))->toBe([])
            ->and(neverRunSegments('if false; then a; fi'))->toBe([1])
            ->and(neverRunSegments('if true; then a; else b; fi'))->toBe([2])
            ->and(neverRunSegments('! false || a'))->toBe([1]);
    });

    test('ListOutcomes carries the blocks and the end of the script from line to line', function () {
        $scan = ListOutcomes::script();
        $scan->feed(ShellLexer::segments('if false; then'));
        expect($scan->isDead())->toBeTrue()
            ->and($scan->hasOpenBlock())->toBeTrue()
            ->and(array_keys($scan->feed(ShellLexer::segments('echo x'))))->toBe([0]);
        $scan->feed(ShellLexer::segments('fi'));
        expect($scan->isDead())->toBeFalse();
        $scan->feed(ShellLexer::segments('exit 0'));
        expect($scan->isDead())->toBeTrue()
            ->and(neverRunSegments('exit 0; echo a'))->toBe([1])
            ->and(neverRunSegments('( exit 0; echo a ); echo b'))->toBe([2])
            ->and(neverRunSegments('{ exit 0; }; echo b'))->toBe([3])
            ->and(neverRunSegments('a && exit 0; echo b'))->toBe([]);
    });
});

describe('a right side of `||` that always fails', function () {
    test('`check || false` fails with the check, as the check alone does; anything after it that can succeed decides instead', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("{$c} || false"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} || /bin/false\necho done"))->toBeTrue()
            // a negated command never triggers errexit: `! true` has a status of 1 and the script goes on
            ->and(Steps::wiredIn("{$c} || ! true\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || false || echo x"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || false || true"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || false &"))->toBeFalse()
            ->and(Steps::wiredIn("{$c} || false | tee log"))->toBeFalse();
    });
});

describe('a group an `|| exit` follows returns the status of its last command', function () {
    test('a command followed by another one in the group, or in a loop, is lost', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("( {$c}; true ) || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("{ {$c}; true; } || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("{ {$c}; echo x; } || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("( {$c}; echo x ) || ( exit 1 )"))->toBeFalse()
            ->and(Steps::wiredIn("for i in 1 2; do {$c}; done || exit 1"))->toBeFalse()
            ->and(Steps::wiredIn("{ {$c} || true; echo x; } || exit 1"))->toBeFalse();
    });

    test('the last command of the group, alone or in a list that fails with it, gates', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("( {$c} ) || exit 1"))->toBeTrue()
            ->and(Steps::wiredIn("{ true; {$c}; } || exit 1"))->toBeTrue()
            ->and(Steps::wiredIn("{ {$c} && echo ok; } || exit 1"))->toBeTrue()
            ->and(Steps::wiredIn("( {$c} ) || ( exit 1 )"))->toBeTrue()
            ->and(Steps::wiredIn("{ echo x; {$c}; } || exit 1"))->toBeTrue();
    });

    test('ErrexitContexts: a group an `|| exit` follows has its last command decided by the exit, the others lost', function () {
        $reasons = static fn(string $line): array => ErrexitContexts::reasons(ShellLexer::segments($line), true, 0);
        expect($reasons('( a; b ) || exit 1'))->toBe([1 => 'andor'])
            ->and($reasons('( a ) || exit 1'))->toBe([]);
    });
});

describe('a one-line compound whose check is a member of a list that something follows', function () {
    test('a member of an && list followed by a statement in its group, or in a group around it, is lost', function () {
        $c = Steps::CHECK;
        foreach ([
            "if [ ! -f x ]; then {$c} && echo \"PHPStan OK\"; echo \"---\"; fi", "for d in a b; do {$c} \$d && echo ok; echo ---; done", "{ {$c} && echo ok; echo finished; }",
            "( {$c} && :; echo x )", "{ { {$c} && echo ok; }; echo x; }", "( ( {$c} && echo ok ); echo x )", "{ if true; then {$c} && echo ok; fi; echo x; }",
            "if true; then {$c} && echo ok; fi; echo done", "{$c} && echo ok; echo x", "if true; then\n  {$c} && echo ok\n  echo more\nfi",
        ] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script)
                ->and(Steps::wiredIn($script, 'bash'))->toBeFalse($script);
        }
    });

    test('the same list as the last statement of a group, at any depth, gates; under a constant test or in a loop it does not', function () {
        $c = Steps::CHECK;
        foreach ([
            "{ {$c} && echo ok; }", "( {$c} && echo ok )", "( ( {$c} && echo ok ) )",
            "{ {$c} && echo ok; } || exit 1", "{ { {$c} && echo ok; }; }",
        ] as $script) {
            expect(Steps::wiredIn($script))->toBeTrue($script);
        }
        // a constant test, and a loop, are not followed
        expect(Steps::wiredIn("if true; then {$c} && echo ok; fi"))->toBeFalse()
            ->and(Steps::wiredIn("for i in 1 2; do {$c} && break; done"))->toBeFalse();
    });
});
