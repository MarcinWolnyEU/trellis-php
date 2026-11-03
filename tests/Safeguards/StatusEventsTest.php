<?php

declare(strict_types=1);

use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\StatusEvents;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the events of the status analysis (`StatusEvents`): a compound inherits the frame of the compounds around it, and
// the work of the analysis is exact and bounded. Every test reads the status model alone, with the credit gate lifted.

beforeEach(fn() => CreditGrammar::lift(true));
afterEach(fn() => CreditGrammar::lift(false));

describe('the frames inherit from their parents', function () {
    test('a group inside a subshell: its exit ends the subshell only', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("set +e\n(\n  {\n    {$check} || exit 1\n  }\n)\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{\n  {\n    {$check} || exit 1\n  }\n}\necho done"))->toBeTrue();
    });

    test('a compound run in the background marks the compounds inside it', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("set +e\n{\n  {\n    {$check}\n    exit \$?\n  }\n} &\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("set +e\n{\n  {\n    {$check}\n    exit \$?\n  }\n}\necho done"))->toBeTrue();
    });

    test('a compound inside a list member is in the context of the member too', function () {
        $check = Steps::CHECK;
        expect(Steps::gatesCheck("{\n  {\n    {$check}\n  }\n} || true\necho done"))->toBeFalse()
            ->and(Steps::gatesCheck("{\n  {\n    {$check}\n  }\n}\necho done"))->toBeTrue()
            ->and(Steps::gatesCheck("{\n  {\n    {$check}\n    exit \$?\n  }\n} || true\necho done"))->toBeFalse(); // nested groups in a list member are not followed
    });
});

describe('the work of the analysis is exact, and the depth and the number of events of a value are bounded', function () {
    $nested = static fn(string $open, string $close, int $depth): array => [...array_fill(0, $depth, $open), 'vendor/bin/phpstan analyse || exit 1', ...array_fill(0, $depth, $close), 'echo done'];

    test('the work of the analysis is one unit per event, per frame opened or closed and per branch change, exactly', function () {
        $check = Steps::CHECK;
        $work = static function (array $commands): array {
            $events = StatusEvents::of($commands, false);

            return [count($events), StatusEvents::$work];
        };
        expect($work([$check, 'echo a', 'exit 1']))->toBe([3, 3])
            ->and($work(['if true; then', $check, 'else', 'echo a', 'fi']))->toBe([6, 10])
            ->and($work(['{', $check, '}']))->toBe([3, 5])
            ->and($work(['(', '(', '(', $check, ')', ')', ')']))->toBe([7, 13]);
    });

    test('past 256 open compounds the value is not read: a CiLimitError', function () use ($nested) {
        expect(count(StatusEvents::of($nested('(', ')', StatusEvents::MAX_DEPTH), false)))->toBeGreaterThan(2 * StatusEvents::MAX_DEPTH);
        expect(fn() => StatusEvents::of($nested('(', ')', StatusEvents::MAX_DEPTH + 1), false))->toThrow(CiLimitError::class, 'deeper than 256 levels');
        expect(fn() => StatusEvents::of(array_fill(0, 1, str_repeat('( ', 300)), false))->toThrow(CiLimitError::class);
        expect(fn() => CiCommands::logical(implode("\n", ['set +e', ...$nested('{', '}', 300)]), null, CiCommands::NO_PIPEFAIL))->toThrow(CiLimitError::class);
        // in PowerShell too
        expect(fn() => StatusEvents::of(array_fill(0, 300, 'foreach ($x in 1) {'), true))->toThrow(CiLimitError::class);
    });

    test('the events are charged to the budget, and capped per value', function () {
        $budget = new CiBudget();
        $events = StatusEvents::of(array_fill(0, 100, 'vendor/bin/phpstan analyse || exit 1'), false, $budget);
        expect($budget->spent()['nodes'])->toBe(count($events));
        $many = array_fill(0, StatusEvents::MAX_EVENTS + 1, 'echo x');
        expect(fn() => StatusEvents::of($many, false))->toThrow(CiLimitError::class, 'more than 20000 statements');
        expect(count(StatusEvents::of(array_slice($many, 0, StatusEvents::MAX_EVENTS), false)))->toBe(StatusEvents::MAX_EVENTS);
    });
});
