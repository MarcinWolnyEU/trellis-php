<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use Trellis\Tests\Support\ArchRules;

// No upstream test: the canaries of tests/ArchTest.php. tests/Fixtures/Arch/ holds a planted violation
// (Core\Planted uses Surface\Entry, a Symfony Console class and PDO) and a clean class (Clean\Pure). The
// rule form of ArchTest.php must flag the violation; the spellings it avoids are pinned as they behave with
// pestphp/pest 4.7.8 and pest-plugin-arch 4.0.2, so a release that changes them shows up here
// (docs/parity/tooling.md, "Gate tools").

const ARCH_FIXTURES = 'Trellis\Tests\Fixtures\Arch';
const ARCH_CORE = ARCH_FIXTURES . '\Core';
const ARCH_CLEAN = ARCH_FIXTURES . '\Clean';
const ARCH_SURFACE = ARCH_FIXTURES . '\Surface';

/** Runs one arch expectation to its end (Pest evaluates it when it is destroyed). */
function archRule(Closure $build): void
{
    $rule = $build();
    unset($rule);
}

describe('ArchRules::forbid', function () {
    test('flags a planted use of a namespace of the repository', function () {
        expect(fn() => ArchRules::forbid(ARCH_CORE, [ARCH_SURFACE]))
            ->toThrow(ExpectationFailedException::class, ARCH_SURFACE);
    });

    test('flags a planted use of a vendor namespace', function () {
        expect(fn() => ArchRules::forbid(ARCH_CORE, ['Symfony\Component\Console']))
            ->toThrow(ExpectationFailedException::class, 'Symfony\Component\Console');
    });

    test('flags the planted use when the used target is not the first one', function () {
        expect(fn() => ArchRules::forbid(ARCH_CORE, [ARCH_CLEAN, 'PhpParser', ARCH_SURFACE]))
            ->toThrow(ExpectationFailedException::class, ARCH_SURFACE);
    });

    test('passes a subject that uses none of the targets', function () {
        ArchRules::forbid(ARCH_CLEAN, [ARCH_SURFACE, 'Symfony\Component\Console']);
        expect(ArchRules::files(ARCH_CLEAN))->toHaveCount(1);
    });

    test('fails a rule that names a namespace with no class, before the arch check', function () {
        expect(fn() => ArchRules::forbid(ARCH_CORE, [ARCH_FIXTURES . '\Missing']))
            ->toThrow(AssertionFailedError::class, 'has no PHP file')
            ->and(fn() => ArchRules::forbid(ARCH_FIXTURES . '\Missing', [ARCH_SURFACE]))
            ->toThrow(AssertionFailedError::class, 'has no PHP file');
    });

    test('reads the modules of src/ from the tree, root classes included', function () {
        expect(ArchRules::modules())->toContain('Trellis\Cli', 'Trellis\Client', 'Trellis\Support', 'Trellis\Version')
            ->and(ArchRules::core())->not->toContain('Trellis\Cli')->not->toContain('Trellis\Client')
            ->and(count(ArchRules::core()))->toBe(count(ArchRules::modules()) - 2)
            ->and(ArchRules::files('Trellis\Version'))->toHaveCount(1);
    });
});

describe('the spellings tests/ArchTest.php avoids', function () {
    test('an array of subjects passes with the violation in one of them', function () {
        // pestphp/pest#1751 (fixed in Pest 5.3.7, not in 4.x): the negation covers "every subject uses the
        // target", not "some subject uses it"
        expect(fn() => archRule(fn() => expect([ARCH_CORE, ARCH_CLEAN])->not->toUse(ARCH_SURFACE)))->not->toThrow(Throwable::class)
            ->and(fn() => archRule(fn() => expect([ARCH_CLEAN, ARCH_CORE])->not->toUse(ARCH_SURFACE)))->not->toThrow(Throwable::class)
            ->and(fn() => archRule(fn() => expect([ARCH_CORE, ARCH_CORE])->not->toUse(ARCH_SURFACE)))->toThrow(ExpectationFailedException::class);
    });

    test('->ignoring() of the forbidden target passes with the violation', function () {
        // documented semantics: ignoring() takes "targets or dependencies" and drops the target from what
        // every class uses
        expect(fn() => archRule(fn() => expect(ARCH_FIXTURES)->not->toUse(ARCH_SURFACE)))->toThrow(ExpectationFailedException::class)
            ->and(fn() => archRule(fn() => expect(ARCH_FIXTURES)->not->toUse(ARCH_SURFACE)->ignoring(ARCH_SURFACE)))->not->toThrow(Throwable::class);
    });

    test('a target with no autoload directory is never seen, used or not', function () {
        // Planted uses PDO, but the plugin builds a target from Composer PSR-4 directories, and PDO has none
        expect(fn() => archRule(fn() => expect(ARCH_CORE)->not->toUse('PDO')))->not->toThrow(Throwable::class)
            ->and(fn() => archRule(fn() => expect(ARCH_CORE)->toUse('PDO')))->toThrow(ExpectationFailedException::class);
    });
});
