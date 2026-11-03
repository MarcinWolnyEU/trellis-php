<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Whether a GitHub `if:` expression can be true on a green run (no upstream file; round 20, an exact allow-list in round 22). A step with `if: failure()`,
 * `if: ${{ !success() }}`, `if: cancelled() && x` or `if: always() && failure()` runs only after something went wrong; the failure it reports is no gate on the
 * run that was green. The expression is read as what it **can** be on a green run: every part is a pair (it can be true, it can be false), `&&`, `||` and `!`
 * combine the pairs, and a part nothing is known about can be neither. A recursive descent over a token list bounded by the length of the value: linear.
 *
 * - {@see self::isFalse()} (round 20) reads the status functions as they are on a green run (`success()` and `always()` true, `failure()` and `cancelled()`
 *   false) and everything else as something that can be either: only an expression that **cannot be true whatever the rest is** counts.
 * - {@see self::gates()} is the allow-list the credit of a step and of a job goes by: the same reading, but an atom can be true only when {@see GreenAtoms} says
 *   so, in one of the runs the workflow can have (a trigger, a cell of the matrix, the `env:`, the runner) or because the policy of the repository decides it (a
 *   branch, an input, a variable against a literal). Round 21 took any comparison of a context with anything for such a test, and constants went through:
 *   `contains('abc', 'zz')`, `github.ref != github.ref`, `github.run_number < 0`, `matrix.php == '9.9'` with no such value in the matrix.
 */
final class GreenCondition
{
    /** The longest expression read. */
    private const MAX_BYTES = 2048;
    private const CAN_BE_TRUE = 1;
    private const CAN_BE_FALSE = 2;

    /** @var list<string> */
    private array $tokens = [];
    private int $p = 0;

    private function __construct() {}

    /** Whether the value is an expression that is false on a green run, whatever the unknowns in it are. */
    public static function isFalse(mixed $value): bool
    {
        $tree = self::parsed($value);

        return $tree !== null && (self::value($tree[0], null) & self::CAN_BE_TRUE) === 0;
    }

    /**
     * Whether a step or a job with this `if:` can run on a green run, by the allow-list: no `if:`, or one built of `success()`, `always()` and the atoms of
     * {@see GreenAtoms}. A value that is not a string, is too long, does not parse, or cannot be true, does not gate.
     *
     * Round 23: a `continue-on-error` (`$unless`) is an expression of the same kind, and round 22 read it as a literal `true` only (`${{ !false }}` and
     * `${{ matrix.experimental }}` with `experimental: [true]` read wired). The step or the job gates only in a world where its `if:` can be true **and** its
     * `continue-on-error` can be false; both are read in the same world, and a policy context of the one is read already for the other. A `continue-on-error`
     * that is not a boolean or a string, that does not parse, or that is not shown to be false, does not gate.
     *
     * Round 28: each expression is parsed once, and its tree is read in each world (round 27 tokenized and parsed it again in every world: one step of
     * 64 cells and 29 events with an `if:` of 2 KB took 1.95 s), the atoms in the same order. Each world is charged to the work meter before it is read
     * ({@see CiRegex::work()}): one unit for the world and one for each token of the two expressions.
     *
     * @param iterable<array{event?: string|null, os?: string|null, late?: string|null, matrix?: array<array-key, mixed>|null, env?: array<string, string>, exprs?: array<string, string>, job?: bool, open?: list<string>|null}> $worlds the runs
     *        the workflow can have, as far as it says them: one for each trigger and each cell of the matrix ({@see GreenAtoms}); the step or the job gates when
     *        its `if:` can be true in one of them
     */
    public static function gates(mixed $value, iterable $worlds = [[]], mixed $unless = null): bool
    {
        $bare = $unless === null || $unless === false;
        if ($bare ? $value === null : !is_string($unless)) {
            return $bare;
        }
        $if = $value === null ? [null, 0] : self::parsed($value);
        $else = $bare ? [null, 0] : self::parsed($unless);
        // (an expression that is not read is read in no world)
        if ($if === null || $else === null) {
            return false;
        }
        foreach ($worlds as $world) {
            CiRegex::work(1 + $if[1] + $else[1]);
            if (self::gatesIn($if[0], $else[0], new GreenAtoms($world))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the `if:` can be true (`null`: none) and the `continue-on-error` (`null`: none) can be false in the world of the atoms.
     *
     * @param array<int, mixed>|null $if
     * @param array<int, mixed>|null $unless
     */
    private static function gatesIn(?array $if, ?array $unless, GreenAtoms $atoms): bool
    {
        if ($if !== null && (self::value($if, $atoms) & self::CAN_BE_TRUE) === 0) {
            return false;
        }
        if ($unless === null) {
            return true;
        }
        $atoms->unless(true);

        return (self::value($unless, $atoms) & self::CAN_BE_FALSE) !== 0;
    }

    /**
     * The tree of an expression and the number of its tokens; `null` for a value that cannot be read (not a string, too long, empty, or it does not parse).
     *
     * @return array{0: array<int, mixed>, 1: int}|null
     */
    private static function parsed(mixed $value): ?array
    {
        if (!is_string($value) || strlen($value) > self::MAX_BYTES) {
            return null;
        }

        // (round 29: once for the inspection, CiRegex::remembered(): the same if: of many steps, and one that does not parse, was read for each)
        return CiRegex::remembered("g\0" . $value, static fn(): ?array => self::tree($value));
    }

    /**
     * {@see self::parsed()}, worked out.
     *
     * @return array{0: array<int, mixed>, 1: int}|null
     */
    private static function tree(string $value): ?array
    {
        $text = trim((string) preg_replace('~^\s*\$\{\{(.*)\}\}\s*$~s', '$1', $value));
        $reader = new self();
        $reader->tokens = GreenTokens::of($text);
        $tree = $reader->tokens === [] ? null : $reader->or();

        return $tree !== null && $reader->p === count($reader->tokens) ? [$tree, count($reader->tokens)] : null;
    }

    /**
     * What a tree can be on a green run (bits of {@see self::CAN_BE_TRUE} and {@see self::CAN_BE_FALSE}), every atom read, from left to right. `$atoms`
     * are the atoms of the allow-list ({@see self::gates()}), or `null`: every atom can be true and can be false ({@see self::isFalse()}).
     *
     * @param array<int, mixed> $node
     */
    private static function value(array $node, ?GreenAtoms $atoms): int
    {
        if ($node[0] === 'atom') {
            return $atoms === null ? self::CAN_BE_TRUE | self::CAN_BE_FALSE : $atoms->canForm($node[1]);
        }
        if ($node[0] === 'const') {
            return $node[1];
        }
        $value = self::value($node[1], $atoms);
        if ($node[0] === '!') {
            // `!a` can be true when `a` can be false; an atom that nothing is shown about can be neither, and so can its negation
            return (($value & self::CAN_BE_TRUE) << 1) | (($value & self::CAN_BE_FALSE) >> 1);
        }
        $right = self::value($node[2], $atoms);

        // `a || b` can be true when either can, and false only when both can; `a && b` can be true only when both can, and false when either can
        return $node[0] === '||'
            ? (($value | $right) & self::CAN_BE_TRUE) | ($value & $right & self::CAN_BE_FALSE)
            : ($value & $right & self::CAN_BE_TRUE) | (($value | $right) & self::CAN_BE_FALSE);
    }

    /** @return array<int, mixed> `a || b` */
    private function or(): array
    {
        $node = $this->and();
        while (($this->tokens[$this->p] ?? '') === '||') {
            $this->p++;
            $node = ['||', $node, $this->and()];
        }

        return $node;
    }

    /** @return array<int, mixed> `a && b` */
    private function and(): array
    {
        $node = $this->not();
        while (($this->tokens[$this->p] ?? '') === '&&') {
            $this->p++;
            $node = ['&&', $node, $this->not()];
        }

        return $node;
    }

    /** @return array<int, mixed> `!a` */
    private function not(): array
    {
        if (($this->tokens[$this->p] ?? '') !== '!') {
            return $this->primary();
        }
        $this->p++;

        return ['!', $this->not()];
    }

    /** @return array<int, mixed> */
    private function primary(): array
    {
        $token = $this->tokens[$this->p++] ?? '';
        if ($token === '(') {
            $node = $this->or();
            ($this->tokens[$this->p] ?? '') === ')' ? $this->p++ : $this->p = PHP_INT_MAX;

            return $node;
        }

        return match ($token) {
            'success()', 'always()' => ['const', self::CAN_BE_TRUE],
            'failure()', 'cancelled()' => ['const', self::CAN_BE_FALSE],
            default => ['atom', GreenAtoms::form(substr($token, 5))],
        };
    }
}
