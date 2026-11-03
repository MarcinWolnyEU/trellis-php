<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The tests of a status that {@see StatusEvents} reads (no upstream file): `[ $rc -ne 0 ]`, `[ "$rc" -gt 0 ]`, `[ -n "$rc" ]`, `test $? -eq 0`, with
 * whether the test passes at zero, at a non-zero value, or neither.
 */
final class StatusTests
{
    private const TEST_RE = '~^(?:\[\[?|test)\s+"?\$\{?(\?|[A-Za-z_]\w*)\}?"?\s+(-eq|-ne|-gt|-ge|-le|-lt|==?|!=)\s+"?(\d+)"?\s*(?:\]\]?)?$~';
    /** An assignment anywhere in a statement (`rc=0`, `a[1]+=2`, `(( rc = 0 ))`, `for rc in`): not after `$`, a word character, `-` or `/`. */
    private const WRITE_RE = '~(?<![\w$\{.\-/])[A-Za-z_]\w*(?:\[[^\]]*\])?\s*(?:[-+*/%&|^]|<<|>>)?=(?!=)|^(?:for|select)\s+\w+\s~';
    /** `++rc`, `rc--` inside an arithmetic expression. */
    private const INCREMENT_RE = '~(?:\+\+|--)\s*[A-Za-z_]|[A-Za-z_]\w*\s*(?:\+\+|--)~';
    /** A builtin that assigns variables (or runs code that may): `read rc`, `let rc=0`, `declare rc=0`, `local rc`, `unset rc`, `printf -v rc`, `eval`, `source`. */
    private const ASSIGNING_RE = '~^(?:(?:if|elif|while|until|then|do|else)\s+)*(?:!\s+)?(?:(?:local|declare|typeset|readonly|export|unset|read|let|mapfile|readarray|getopts|shift|eval|source|\.)(?:\s|$)|printf\s+-v\b)~';

    /**
     * Whether a statement may assign a variable in a way the status analysis does not read (`rc=$(echo 0)`, `[ -f x ] || rc=0` as its
     * second member, `for rc in 0`, `rc = 0`, `rc *= 0`, `rc++` inside `(( … ))` or `$(( … ))`, `let`, `read rc`, `printf -v rc`, `declare rc=0`,
     * `unset rc`): a status captured earlier is not trusted past it. Tests, `echo` and `printf` only read, unless they hold an arithmetic
     * expression (`echo $((rc=0))`).
     */
    public static function writes(string $text): bool
    {
        if (preg_match(self::ASSIGNING_RE, $text) === 1) {
            return true;
        }
        $arithmetic = str_contains($text, '((') || str_contains($text, '$[');
        if (preg_match('~^(?:\[\[?|test|echo|printf)\s~', $text) === 1 && !$arithmetic) {
            return false;
        }

        return preg_match(self::WRITE_RE, $text) === 1 || ($arithmetic && preg_match(self::INCREMENT_RE, $text) === 1);
    }

    /** `'?'` or the variable name when `$condition` is a test that passes at a non-zero value, else `null`. */
    public static function failureGuard(string $condition): ?string
    {
        $test = self::read(trim($condition));

        return $test !== null && $test['success'] === false ? $test['var'] : null;
    }

    /** @return array{var: string, success: bool|null}|null `success`: passes at 0 (true), at non-zero (false), or neither (null) */
    public static function read(string $text): ?array
    {
        // `[ -n "$rc" ]`: set, so (when it holds a status) possibly non-zero: it passes at a non-zero value, as far as an exit on it goes
        if (preg_match('~^(?:\[\[?|test)\s+-n\s+"?\$\{?([A-Za-z_]\w*)\}?"?\s*(?:\]\]?)?$~', $text, $n) === 1) {
            return ['var' => $n[1], 'success' => false];
        }
        if (preg_match(self::TEST_RE, $text, $m) !== 1) {
            return null;
        }

        return ['var' => $m[1], 'success' => self::passesAt($m[2], (int) $m[3])];
    }

    /** Whether `[ $V op N ]` passes at zero (true), at a non-zero value (false) or neither (null). */
    private static function passesAt(string $op, int $n): ?bool
    {
        return match (true) {
            $n === 0 && in_array($op, ['-eq', '=', '==', '-le'], true) => true,
            $n === 0 && in_array($op, ['-ne', '!=', '-gt'], true), $n === 1 && $op === '-ge' => false,
            default => null,
        };
    }

    /** The variable a PowerShell `if ($x -ne 0)` tests (`?` for `$LASTEXITCODE`), or `null`. */
    public static function pwshGuard(string $condition): ?string
    {
        if (preg_match('~^\s*\$(\w+)\s+-(?:ne|gt)\s+0\s*$|^\s*\$(\w+)\s+-ge\s+1\s*$~i', $condition, $m) !== 1) {
            return null;
        }
        $name = $m[1] !== '' ? $m[1] : $m[2];

        return strcasecmp($name, 'LASTEXITCODE') === 0 ? '?' : $name;
    }

    /**
     * The kind of compound a PowerShell line opens: a function or a script block assigned to a variable runs only when called (`fn`), `& { … }`
     * and `. { … }` run in place (`group`), anything else (`foreach`, `try`, `switch`) may run zero times or more (`loop`).
     */
    public static function pwshKind(string $line): string
    {
        return match (true) {
            preg_match('~^function\s~i', $line) === 1, preg_match('~^\$\w+\s*=\s*\{~', $line) === 1 => 'fn',
            preg_match('~^[&.]\s*\{~', $line) === 1 => 'group',
            default => 'loop',
        };
    }
}
