<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Inspect;
use Trellis\Safeguards\ShellMemo;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: ShellMemo has no upstream file. Pins what the memo of the command analysis
// keeps, its bound in bytes, and that an inspection starts from an empty memo and clears nothing.

describe('the memo', function () {
    test('one analysis serves the gating and the masked view, and is computed once', function () {
        $memo = new ReflectionProperty(ShellMemo::class, 'entries');
        $memo->setValue(null, []);
        $command = 'vendor/bin/phpunit --once && vendor/bin/phpcs --once || true';
        ShellSegments::candidates($command);
        ShellSegments::maskedCandidates($command);
        expect(count($memo->getValue()))->toBe(1)
            ->and(ShellSegments::analyse($command))->toBe(['gating' => [], 'masked' => ['vendor/bin/phpunit --once', 'vendor/bin/phpcs --once']]);
        $memo->setValue(null, []);
    });

    test('a command with no tool word stores no candidate', function () {
        ShellMemo::reset();
        ShellSegments::candidates('echo hello && git status');
        $memo = (new ReflectionProperty(ShellMemo::class, 'entries'))->getValue();
        expect($memo['echo hello && git status'])->toBe(['gating' => [], 'masked' => []]);
    });

    test('reset forgets the memo, which an inspection starts from', function () {
        ShellSegments::candidates('vendor/bin/phpunit --reset');
        ShellMemo::reset();
        $memo = new ReflectionProperty(ShellMemo::class, 'entries');
        expect($memo->getValue())->toBe([]);
    });

    test('the analysis memo is bounded in bytes and resets when it would exceed them', function () {
        $memo = new ReflectionProperty(ShellMemo::class, 'entries');
        $bytes = new ReflectionProperty(ShellMemo::class, 'bytes');
        $limit = 33_554_432;
        $memo->setValue(null, ['fill' => ['gating' => [], 'masked' => []]]);
        $bytes->setValue(null, $limit - 400);
        ShellSegments::candidates('vendor/bin/phpunit --memo-one');
        expect(count($memo->getValue()))->toBe(2);
        ShellSegments::candidates('vendor/bin/phpunit --memo-two' . str_repeat(' ', 300));
        expect(count($memo->getValue()))->toBe(1)
            ->and($bytes->getValue())->toBeLessThan(1000);
        $memo->setValue(null, []);
        $bytes->setValue(null, 0);
    });
});

describe('the memo of an inspection', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
        ConfigText::resetBudget();
    });

    afterEach(function () {
        TempDir::remove($this->repo);
        ConfigText::resetBudget();
    });

    test('an inspection starts from an empty memo', function () {
        $memo = new ReflectionProperty(ShellMemo::class, 'entries');
        $memo->setValue(null, ['stale-command-xyz' => ['gating' => ['vendor/bin/phpunit'], 'masked' => []]]);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpunit']));
        Inspect::inspectSafeguards($this->repo);
        expect($memo->getValue())->not->toHaveKey('stale-command-xyz')
            ->and($memo->getValue())->toHaveKey('vendor/bin/phpunit');
    });

    test('nothing is cleared during an inspection, so each command is analysed once', function () {
        $commands = array_map(static fn(int $i): string => sprintf('vendor/bin/phpunit --filter T%045d', $i), range(1, 3000));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow($commands));
        Inspect::inspectSafeguards($this->repo);
        $memo = (new ReflectionProperty(ShellMemo::class, 'entries'))->getValue();
        expect(count($memo))->toBeGreaterThanOrEqual(3000)
            ->and($memo[$commands[0]]['gating'])->toBe([$commands[0]]);
    });

    // 128M is the memory limit the inspector is held to: the safety net clears the memo before it takes half of it
    test('the memo safety net is under half of the 128M limit', function () {
        expect(ShellMemo::MAX_BYTES)->toBeLessThan(128 * 1024 * 1024 / 2);
    });
});
