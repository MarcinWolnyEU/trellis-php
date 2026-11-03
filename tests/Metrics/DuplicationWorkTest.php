<?php

declare(strict_types=1);

use Trellis\Metrics\DuplicationLimitError;
use Trellis\Metrics\DuplicationWork;

describe('DuplicationWork', function () {
    test('rejects invalid and above-ceiling limits instead of disabling guards', function () {
        foreach (DuplicationWork::DUPLICATION_LIMITS as $key => $ceiling) {
            foreach ([-1, 0.5, NAN, INF, $ceiling + 1, '5', null] as $value) {
                expect(fn() => new DuplicationWork([$key => $value]))->toThrow(RangeException::class);
            }
        }
        expect(fn() => new DuplicationWork(['maxMatchWork' => 2, 'phaseLimits' => ['index' => 3]]))
            ->toThrow(RangeException::class);
        // An integral float is an integer, as in JavaScript.
        expect((new DuplicationWork(['maxTokens' => 5.0]))->limits['maxTokens'])->toBe(5);
    });

    test('charges shared work before operations and keeps separate phase counters', function () {
        $work = new DuplicationWork(['maxMatchWork' => 3]);
        $work->charge(2);
        $work->enter('extraction');
        $work->charge();
        expect($work->total)->toBe(3)
            ->and($work->counts['input'])->toBe(2)
            ->and($work->counts['extraction'])->toBe(1);
        expect(fn() => $work->charge())->toThrow(DuplicationLimitError::class);
        expect($work->total)->toBe(3);
    });

    test('reserves and releases live numeric cells before allocating', function () {
        $work = new DuplicationWork(['maxWorkingCells' => 3]);
        expect($work->array(3))->toBe([0, 0, 0]);
        $work->release(2);
        expect($work->array(2))->toHaveCount(2)
            ->and($work->peakCells)->toBe(3)
            ->and($work->liveCells)->toBe(3);
        expect(fn() => $work->array(1))->toThrow(DuplicationLimitError::class);
    });

    test('bounds cumulative retained groups and member occurrences', function () {
        $work = new DuplicationWork(['maxGroups' => 1, 'maxOccurrences' => 2]);
        $work->enter('materialization');
        $work->retainGroup();
        $work->retainOccurrence();
        $work->retainOccurrence();
        expect(fn() => $work->retainGroup())->toThrow(DuplicationLimitError::class);
        expect(fn() => $work->retainOccurrence())->toThrow(DuplicationLimitError::class);
        expect($work->groups)->toBe(1)
            ->and($work->occurrences)->toBe(2);
    });

    test('checks cancellation before phase entry and within 1024 charged units', function () {
        $cancelled = new DuplicationWork(['isCancelled' => fn() => true]);
        expect(fn() => $cancelled->enter('input'))->toThrow(DuplicationLimitError::class);
        expect($cancelled->total)->toBe(0);
        $isCancelled = false;
        $work = new DuplicationWork(['isCancelled' => function () use (&$isCancelled) {
            return $isCancelled;
        }]);
        $work->enter('index');
        $work->charge();
        $isCancelled = true;
        for ($i = 0; $i < 1022; $i++) {
            $work->charge();
        }
        expect(fn() => $work->charge())->toThrow(DuplicationLimitError::class);
        expect($work->total)->toBe(1023);
    });

    test('pays slot blocks up front and settles owed units with the next block (PHP block charging)', function () {
        $work = new DuplicationWork();
        expect($work->prepay(0, 5000, 2))->toBe(512)
            ->and($work->total)->toBe(1024)
            ->and($work->prepay(512, 600, 2, 7))->toBe(600)
            ->and($work->total)->toBe(1024 + 176 + 7)
            ->and($work->prepayDown(999, 0, 5))->toBe(999 - 204)
            ->and($work->total)->toBe(1024 + 183 + 1020)
            ->and($work->prepayDown(3, 0, 5))->toBe(-1)
            ->and($work->total)->toBe(1024 + 183 + 1020 + 20)
            ->and($work->prepay(0, 10, 4096))->toBe(1);
        $bounded = new DuplicationWork(['maxMatchWork' => 100]);
        expect(fn() => $bounded->prepay(0, 1000, 1))->toThrow(DuplicationLimitError::class);
        expect($bounded->total)->toBe(0);
    });

    test('batches the collection token ceiling with first-excess observed counts', function () {
        $work = new DuplicationWork(['maxTokens' => 5]);
        $work->tokens(3);
        expect($work->inputTokens)->toBe(3)
            ->and($work->liveCells)->toBe(9);
        try {
            $work->tokens(10);
            throw new LogicException('expected a token stop');
        } catch (DuplicationLimitError $error) {
            expect($error->exhaustion)->toBe(['phase' => 'input', 'kind' => 'maxTokens', 'limit' => 5]);
        }
        expect($work->inputTokens)->toBe(6);
        $single = new DuplicationWork(['maxTokens' => 1]);
        $single->token();
        expect(fn() => $single->token())->toThrow(DuplicationLimitError::class);
        expect($single->inputTokens)->toBe(2);
    });

    test('settles shared syntax charges exactly through the block adapter', function () {
        $work = new DuplicationWork();
        $syntax = $work->syntaxWork();
        for ($i = 0; $i < 1500; $i++) {
            $syntax->charge();
        }
        expect($work->total)->toBe(1024);
        $syntax->reserve(4);
        expect($work->total)->toBe(1504)
            ->and($work->liveCells)->toBe(4);
        $syntax->charge(3);
        $syntax->settle();
        $syntax->release(4);
        expect($work->total)->toBe(1507)
            ->and($work->liveCells)->toBe(0);
    });
});
