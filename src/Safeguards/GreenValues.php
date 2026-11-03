<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The value of a GitHub expression in one run of the workflow, where the workflow says it (no upstream file; round 23). Round 22 took an `env:` value that
 * holds an expression for a value nothing is known about, so an `if:` over it could be either: `env: MODE: ${{ matrix.php }}` in a job without a matrix (the
 * value is empty in every run) with `if: env.MODE`, and `env: RUN: ${{ 'no' }}` with `if: env.RUN == 'yes'`, read wired while the step never ran.
 *
 * {@see self::text()} gives the text of such a value in a world of {@see GithubWorlds}: every `${{ … }}` of it replaced by what it evaluates to, or `null`
 * when a part of it is not known. An expression is evaluated the way the syntax does: a literal is itself, `matrix.x`, `github.event_name` and `runner.os`
 * are what the world says (a key the cell does not have is empty), a comparison or a call that {@see GreenAtoms} reads as true or as false in the world
 * is that boolean, `!` negates, and `a && b` and `a || b` give one of their operands. Anything the policy of the repository decides, another `env`
 * variable, and every form that is not listed, is not known.
 */
final class GreenValues
{
    /** The longest value read. */
    private const MAX_BYTES = 1024;

    /** @var list<string> */
    private array $tokens = [];
    private int $p = 0;

    /** @param Closure(string): (array{0: mixed}|null) $atom the value of an atom in the world, in a list of one, or `null` ({@see GreenAtoms::value()}) */
    private function __construct(private readonly Closure $atom) {}

    /**
     * The text an `env:` value has in a world, or `null` when the workflow does not say it.
     *
     * @param Closure(string): (array{0: mixed}|null) $atom the value of an atom in the world ({@see GreenAtoms::value()})
     */
    public static function text(string $raw, Closure $atom): ?string
    {
        if (strlen($raw) > self::MAX_BYTES) {
            return null;
        }
        // (round 28: a value is read again in each world, for each atom that reads it: each byte is charged to the work meter)
        CiRegex::work(strlen($raw));
        $out = '';
        $offset = 0;
        while (preg_match('~\$\{\{(.*?)\}\}~s', $raw, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $value = self::of($m[1][0], $atom);
            $text = $value === null ? null : self::string($value[0]);
            if ($text === null) {
                return null;
            }
            $out .= substr($raw, $offset, $m[0][1] - $offset) . $text;
            $offset = $m[0][1] + strlen($m[0][0]);
        }

        $rest = substr($raw, $offset);

        // (an expression that is not closed is no text)
        return str_contains($rest, '${{') ? null : $out . $rest;
    }

    /**
     * The value of an expression, in a list of one; `null` when it is not known.
     *
     * @param Closure(string): (array{0: mixed}|null) $atom
     * @return array{0: mixed}|null
     */
    private static function of(string $expression, Closure $atom): ?array
    {
        $reader = new self($atom);
        $reader->tokens = GreenTokens::of(trim($expression));
        $value = $reader->tokens === [] ? null : $reader->or();

        return $reader->p === count($reader->tokens) ? $value : null;
    }

    /** A value as the text the `env` context holds: a boolean and a number as they are printed; `null` for a value that has no one text. */
    private static function string(mixed $value): ?string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            is_int($value), is_float($value) && is_finite($value) && abs($value) < 1e15 => (string) $value,
            default => null,
        };
    }

    private static function truthy(mixed $value): bool
    {
        return !in_array($value, [null, false, '', 0, 0.0], true);
    }

    /** @return array{0: mixed}|null */
    private function or(): ?array
    {
        $value = $this->and();
        while (($this->tokens[$this->p] ?? '') === '||') {
            $this->p++;
            $right = $this->and();
            $value = $value === null || self::truthy($value[0]) ? $value : $right;
        }

        return $value;
    }

    /** @return array{0: mixed}|null */
    private function and(): ?array
    {
        $value = $this->not();
        while (($this->tokens[$this->p] ?? '') === '&&') {
            $this->p++;
            $right = $this->not();
            $value = $value === null || !self::truthy($value[0]) ? $value : $right;
        }

        return $value;
    }

    /** @return array{0: mixed}|null */
    private function not(): ?array
    {
        if (($this->tokens[$this->p] ?? '') !== '!') {
            return $this->primary();
        }
        $this->p++;
        $value = $this->not();

        return $value === null ? null : [!self::truthy($value[0])];
    }

    /** @return array{0: mixed}|null */
    private function primary(): ?array
    {
        $token = $this->tokens[$this->p++] ?? '';
        if ($token === '(') {
            $value = $this->or();
            ($this->tokens[$this->p] ?? '') === ')' ? $this->p++ : $this->p = PHP_INT_MAX;

            return $value;
        }

        return match (true) {
            $token === 'success()', $token === 'always()' => [true],
            $token === 'failure()', $token === 'cancelled()' => [false],
            str_starts_with($token, 'atom:') => ($this->atom)(substr($token, 5)),
            default => null,
        };
    }
}
